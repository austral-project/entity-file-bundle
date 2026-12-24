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
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\CroppedPictureEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * URLs of the pictures, with the routes of the bundle: the parameter "v" changes with the file and with its cropping,
 * so that the browsers can keep the pictures for a long time.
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
   * @param bool $withCroppers
   *
   * @return Generator<object>
   */
  private function generator(bool $withCroppers = true): Generator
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
    $urlGenerator = new UrlGenerator($routes, new RequestContext());
    $router = $this->createStub(RouterInterface::class);
    $router->method('getRouteCollection')->willReturn($routes);
    $router->method('generate')->willReturnCallback($urlGenerator->generate(...));

    return new Generator($router, $mapping);
  }
}
