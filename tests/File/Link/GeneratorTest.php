<?php

/*
 * This file is part of the Austral EntityFile Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\EntityFileBundle\Tests\File\Link;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Cropper;
use Austral\EntityFileBundle\Attribute\Croppers;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Link\Generator;
use Austral\EntityFileBundle\File\Link\ThumbnailSigner;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\CroppedPictureEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * URLs of the pictures, with the routes of the bundle: the parameter "v" changes with the file and with its cropping,
 * so that the browsers can keep the pictures for a long time, and the parameter "sig" signs the path.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(Generator::class)]
final class GeneratorTest extends TestCase
{
  private const array CROPPING = ['cropBoxData' => ['left' => 10.5, 'top' => 5, 'width' => 100, 'height' => 50]];

  /**
   * @var string
   */
  private string $root;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-link-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/image", 0o777, true);
    foreach (['a', 'b'] as $id)
    {
      touch("{$this->root}/uploads/image/photo__UNIQID__{$id}.png");
    }
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  /**
   * @return void
   */
  public function testTheVersionIsAddedAfterTheUnchangedPath(): void
  {
    $url = (string) $this->generator()->image($this->object(), 'image', 'original', 'resize', 300, 200);

    self::assertMatchesRegularExpression('#^/thumbnail/picture/42/image/original/resize-ratio/300x200/photo\.png\?v=[0-9a-f]{8}$#', $url);
    self::assertSame($url, $this->generator()->image($this->object(), 'image', 'original', 'resize', 300, 200), 'Stable.');
  }

  /**
   * @return void
   */
  public function testTheVersionIsTheSameForEveryThumbnailOfThePicture(): void
  {
    $object = $this->object(cropperData: ['image' => ['desktop' => self::CROPPING]]);
    $version = $this->version($object);

    foreach (['desktop', 'mobile', '__TYPE__'] as $type)
    {
      self::assertSame($version, $this->version($object, $type), $type);
    }
    self::assertSame($version, $this->version($object, 'original', 'o', 100, 100));
  }

  /**
   * The path does not change, the name shown to the visitor is the same.
   *
   * @return void
   */
  public function testTheVersionChangesWhenTheFileIsReplaced(): void
  {
    $before = $this->object('photo__UNIQID__a.png');
    $after = $this->object('photo__UNIQID__b.png');

    self::assertSame(strtok((string) $this->generator()->image($before, 'image'), '?'), strtok((string) $this->generator()->image($after, 'image'), '?'));
    self::assertNotSame($this->version($before), $this->version($after));
  }

  /**
   * @return void
   */
  public function testTheVersionChangesWithTheCroppingOfTheField(): void
  {
    $moved = self::CROPPING;
    $moved['cropBoxData']['left'] = 10.6;
    $versions = [
      $this->version($this->object()),
      $this->version($this->object(cropperData: ['image' => ['desktop' => self::CROPPING]])),
      $this->version($this->object(cropperData: ['image' => ['desktop' => $moved]])),
      $this->version($this->object(cropperData: ['image' => ['desktop' => self::CROPPING, 'mobile' => self::CROPPING]])),
    ];

    self::assertSame($versions, array_unique($versions));
  }

  /**
   * @return void
   */
  public function testTheCroppingOfAnotherFieldDoesNotChangeTheVersion(): void
  {
    $cropperData = ['image' => ['desktop' => self::CROPPING]];

    self::assertSame(
      $this->version($this->object(cropperData: $cropperData)),
      $this->version($this->object(cropperData: $cropperData + ['logo' => ['desktop' => self::CROPPING]]))
    );
  }

  /**
   * @return void
   */
  public function testAFieldWithoutCropperHasAVersion(): void
  {
    $url = (string) $this->generator(withCroppers: false)->image($this->object(), 'image');

    self::assertMatchesRegularExpression('/\?v=[0-9a-f]{8}$/', $url);
  }

  /**
   * @return void
   */
  public function testARouteOfTheProjectKeepsItsOwnVariable(): void
  {
    self::assertStringStartsWith('/v2/photo/42?', (string) $this->generator()->image($this->object(), 'image', params: ['urlPath' => 'project_image']));
  }

  /**
   * @return void
   */
  public function testTheDownloadUrlHasNoVersion(): void
  {
    self::assertSame('/download/picture/42/image/photo.png', $this->generator()->download($this->object(), 'image'));
  }

  /**
   * @return void
   */
  public function testAMissingFileHasNoUrl(): void
  {
    self::assertNull($this->generator()->image($this->object('missing.png'), 'image'));
  }

  /**
   * Type of the URL, then the same address as the browser asks it from the page /site/page/article.
   *
   * @return iterable<string, array{int, string}>
   */
  public static function urlTypes(): iterable
  {
    yield 'absolute path' => [UrlGeneratorInterface::ABSOLUTE_PATH, 'https://www.austral.test'];
    yield 'absolute URL' => [UrlGeneratorInterface::ABSOLUTE_URL, ''];
    yield 'network path' => [UrlGeneratorInterface::NETWORK_PATH, 'https:'];
    yield 'relative path' => [UrlGeneratorInterface::RELATIVE_PATH, 'https://www.austral.test/site/page/'];
  }

  /**
   * @param int    $urlType
   * @param string $prefix
   *
   * @return void
   */
  #[DataProvider('urlTypes')]
  public function testTheAddressOfEachTypeOfUrlIsSigned(int $urlType, string $prefix): void
  {
    $context = new RequestContext('/site', 'GET', 'www.austral.test', 'https', 80, 443, '/page/article');
    $name = "\u{e9}t\u{e9} \u{e0} 100% (1)+b";
    touch("{$this->root}/uploads/image/{$name}__UNIQID__a.png");

    foreach (['photo__UNIQID__a.png', "{$name}__UNIQID__a.png"] as $image)
    {
      foreach ([[], ['webp' => true], ['urlPath' => 'project_image']] as $params)
      {
        $url = (string) $this->generator(signed: true, context: $context)->image($this->object($image), 'image', 'original', 'resize', 300, 200, $params + ['urlType' => $urlType]);
        $address = str_replace('/site/page/../', '/site/', $prefix.$url);

        self::assertTrue($this->isSigned($address), $address);
        self::assertFalse($this->isSigned(str_replace('/42', '/43', $address)), 'Another path.');
        self::assertFalse($this->isSigned((string) strtok($address, '?')), 'Without signature.');
      }
    }
  }

  /**
   * @return void
   */
  public function testTheSignatureIsAddedAfterTheUnchangedAddress(): void
  {
    $url = (string) $this->generator()->image($this->object(), 'image', 'original', 'resize', 300, 200);
    $signedUrl = (string) $this->generator(signed: true)->image($this->object(), 'image', 'original', 'resize', 300, 200);

    self::assertStringStartsWith("{$url}&sig=", $signedUrl);
    self::assertMatchesRegularExpression('/&sig=[0-9a-f]{32}$/', $signedUrl);
    self::assertFalse($this->isSigned(str_replace('/300x200/', '/301x200/', $signedUrl)), 'Another size.');
    self::assertFalse($this->isSigned(str_replace('/original/', '/desktop/', $signedUrl)), 'Another type.');
    self::assertFalse($this->isSigned(str_replace('/resize-ratio/', '/o-ratio/', $signedUrl)), 'Another mode.');
  }

  /**
   * A download renders nothing.
   *
   * @return void
   */
  public function testTheDownloadUrlIsNotSigned(): void
  {
    self::assertSame('/download/picture/42/image/photo.png', $this->generator(signed: true)->download($this->object(), 'image'));
  }

  /**
   * @return void
   */
  public function testAMissingFileHasNoUrlWithASigner(): void
  {
    self::assertNull($this->generator(signed: true)->image($this->object('missing.png'), 'image'));
  }

  /**
   * Whether the request of an address, on a site in the folder /site or at the root, has a valid signature.
   *
   * @param string $url
   *
   * @return bool
   */
  private function isSigned(string $url): bool
  {
    $server = str_contains($url, '/site/') ? ['SCRIPT_NAME' => '/site/index.php', 'SCRIPT_FILENAME' => '/var/www/site/index.php', 'PHP_SELF' => '/site/index.php'] : [];
    $request = Request::create($url, server: $server);
    self::assertSame($server ? '/site' : '', $request->getBaseUrl());

    return new ThumbnailSigner('test-secret')->verify($request->getBaseUrl().$request->getPathInfo(), $request->query->getString(ThumbnailSigner::PARAMETER) ?: null);
  }

  /**
   * Value of the parameter "v" of the URL of a thumbnail.
   *
   * @param CroppedPictureEntity $object
   * @param string               $type
   * @param string               $mode
   * @param int|null             $width
   * @param int|null             $height
   *
   * @return string
   */
  private function version(CroppedPictureEntity $object, string $type = 'original', string $mode = 'resize', ?int $width = null, ?int $height = null): string
  {
    parse_str((string) parse_url((string) $this->generator()->image($object, 'image', $type, $mode, $width, $height), PHP_URL_QUERY), $query);
    self::assertIsString($query['v'] ?? null);

    return $query['v'];
  }

  /**
   * @param string               $image
   * @param array<string, mixed> $cropperData
   *
   * @return CroppedPictureEntity
   */
  private function object(string $image = 'photo__UNIQID__a.png', array $cropperData = []): CroppedPictureEntity
  {
    $object = new CroppedPictureEntity();
    $object->setId('42');
    $object->setImage($image);
    $object->setCropperData($cropperData);

    return $object;
  }

  /**
   * @param bool           $withCroppers
   * @param bool           $signed
   * @param RequestContext $context
   *
   * @return Generator<object>
   */
  private function generator(bool $withCroppers = true, bool $signed = false, RequestContext $context = new RequestContext()): Generator
  {
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $croppers = null;
    if ($withCroppers)
    {
      $croppers = new Croppers();
      $croppers->croppers = ['desktop' => new Cropper('desktop'), 'mobile' => new Cropper('mobile')];
    }
    /** @var FieldFileMapping<CroppedPictureEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail"), null, $croppers);
    new EntityMapping(CroppedPictureEntity::class, 'picture')->addFieldMapping('image', $fieldFileMapping);
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn($fieldFileMapping);

    $routes = new YamlFileLoader(new FileLocator(\dirname(__DIR__, 3).'/config'))->load('routes.yaml');
    $routes->add('project_image', new Route('/{v}/{value}/{id}', ['v' => 'v2']));
    $urlGenerator = new UrlGenerator($routes, $context);
    $router = $this->createStub(RouterInterface::class);
    $router->method('getRouteCollection')->willReturn($routes);
    $router->method('generate')->willReturnCallback($urlGenerator->generate(...));

    return $signed ? new Generator($router, $mapping, thumbnailSigner: new ThumbnailSigner('test-secret')) : new Generator($router, $mapping);
  }
}
