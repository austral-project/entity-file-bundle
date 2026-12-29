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
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\Controller\FileController;
use Austral\EntityFileBundle\File\Download\FileDownloader;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Link\Generator;
use Austral\EntityFileBundle\File\Link\ObjectIdentifier;
use Austral\EntityFileBundle\File\Link\ThumbnailSigner;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Tests\File\TranslatedFilesTestCase;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Austral\EntityFileBundle\Tests\Fixtures\Page;
use Austral\EntityFileBundle\Tests\Fixtures\PageTranslate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Addresses of the files of a translated entity, generated then opened with the routes of the bundle: a translated
 * field has the language after the id ("42@en"), and its own thumbnails.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(ObjectIdentifier::class)]
#[CoversClass(Generator::class)]
#[CoversClass(ImageRender::class)]
#[CoversClass(FileDownloader::class)]
#[CoversClass(FileController::class)]
#[RequiresPhpExtension('gd')]
final class TranslatedAddressTest extends TranslatedFilesTestCase
{
  /**
   * @return void
   */
  public function testTheFieldsOfTheTranslation(): void
  {
    self::assertTrue($this->fieldFileMapping('image')->isTranslated());
    self::assertFalse($this->fieldFileMapping('banner')->isTranslated());
  }

  /**
   * Current language, then the language of the file shown and its width.
   *
   * @return iterable<string, array{string|null, string, int}>
   */
  public static function languages(): iterable
  {
    yield 'reference' => ['fr', 'fr', self::FR_WIDTH];
    yield 'other language' => ['en', 'en', self::EN_WIDTH];
    yield 'language without translation' => ['de', 'fr', self::FR_WIDTH];
    yield 'no current language' => [null, 'fr', self::FR_WIDTH];
  }

  /**
   * The web server sends the thumbnail itself once it exists: the path of the address is the one of the file.
   *
   * @param string|null $current
   * @param string      $shown
   * @param int         $width
   *
   * @return void
   */
  #[DataProvider('languages')]
  public function testTheThumbnailOfEachLanguage(?string $current, string $shown, int $width): void
  {
    $this->page->setCurrentLanguage($current);

    $url = (string) $this->generator()->image($this->page, 'image', 'original', 'resize', 20);

    $path = (string) parse_url($url, PHP_URL_PATH);
    self::assertSame("/thumbnail/page/42@{$shown}/image/original/resize-ratio/20x/photo.png", $path);
    $this->page->setCurrentLanguage('fr' === $shown ? 'en' : 'fr');
    $content = (string) $this->open($url)->getContent();
    self::assertStringEqualsFile($this->root.$path, $content);
    $size = getimagesizefromstring($content);
    self::assertIsArray($size);
    self::assertSame([20, (int) round(200 / $width)], [$size[0], $size[1]], 'Picture of the language.');
  }

  /**
   * @param string|null $current
   * @param string      $shown
   *
   * @return void
   */
  #[DataProvider('languages')]
  public function testTheDownloadOfEachLanguage(?string $current, string $shown): void
  {
    $this->page->setCurrentLanguage($current);

    $url = (string) $this->generator()->download($this->page, 'image');

    self::assertSame("/download/page/42@{$shown}/image/photo.png", $url);
    self::assertStringEqualsFile("{$this->root}/uploads/page/image/photo__UNIQID__{$shown}.png", (string) $this->open($url)->getContent());
  }

  /**
   * @return void
   */
  public function testALanguageCanHaveTheSeparator(): void
  {
    $this->translate('en')->setLanguage('ca_ES@valencia');
    $this->page->setCurrentLanguage('ca_ES@valencia');
    $url = (string) $this->generator()->download($this->page, 'image');
    $this->page->setCurrentLanguage('fr');

    self::assertSame('/download/page/42@ca_ES@valencia/image/photo.png', $url);
    self::assertStringEqualsFile("{$this->root}/uploads/page/image/photo__UNIQID__en.png", (string) $this->open($url)->getContent());
  }

  /**
   * @return void
   */
  public function testTheAddressOfAFieldOfTheEntityHasNoLanguage(): void
  {
    $this->page->setCurrentLanguage('en');

    self::assertStringStartsWith('/thumbnail/page/42/banner/', (string) $this->generator()->image($this->page, 'banner'));
    $url = (string) $this->generator()->download($this->page, 'banner');
    self::assertSame('/download/page/42/banner/banner.png', $url);
    self::assertSame(200, $this->open($url)->getStatusCode());
  }

  /**
   * Addresses generated before the language was added: a thumbnail not rendered yet must be signed again.
   *
   * @return void
   */
  public function testAnAddressWithoutLanguageShowsTheCurrentTranslation(): void
  {
    $this->page->setCurrentLanguage('en');

    self::assertStringEqualsFile("{$this->root}/uploads/page/image/photo__UNIQID__en.png", (string) $this->open('/download/page/42/image/photo.png')->getContent());
    $url = '/thumbnail/page/42/image/original/resize-ratio/20x/photo.png';
    self::assertSame(200, $this->open($this->signed($url))->getStatusCode());
    self::assertSame(['42/image/original/resize-ratio/20x/photo.png'], $this->files('thumbnail/page'));
    self::assertSame(200, $this->open($url)->getStatusCode(), 'Already on the disk.');
  }

  /**
   * An address changed by a visitor (size, cropper, language, format) or without its signature writes nothing.
   *
   * @return void
   */
  public function testAnAddressChangedByHandWritesNothing(): void
  {
    $this->page->setCurrentLanguage('en');
    $url = (string) $this->generator()->image($this->page, 'image', 'original', 'resize', 20);
    $uploads = $this->files('uploads');

    foreach ([strtok($url, '?'), str_replace('/20x/', '/21x/', $url), str_replace('/original/', '/desktop/', $url), str_replace('/42@en/', '/42@fr/', $url), str_replace('/photo.png', '/photo.webp', $url)] as $refused)
    {
      try
      {
        $this->open((string) $refused);
        self::fail("{$refused} must not be found.");
      }
      catch (NotFoundHttpException)
      {
        self::assertSame([], $this->files('thumbnail/page'), 'No thumbnail is written.');
        self::assertSame($uploads, $this->files('uploads'));
      }
    }
    self::assertSame(200, $this->open($url)->getStatusCode());
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function unknownIdentifiers(): iterable
  {
    yield 'language without translation' => ['42@de/image'];
    yield 'empty language' => ['42@/image'];
    yield 'other case' => ['42@EN/image'];
    yield 'two languages' => ['42@fr@en/image'];
    yield 'unknown entity' => ['43@fr/image'];
    yield 'no id' => ['@fr/image'];
    yield 'parent folder' => ['42@../image'];
    yield 'language on a field of the entity' => ['42@fr/banner'];
  }

  /**
   * @param string $identifier
   *
   * @return void
   */
  #[DataProvider('unknownIdentifiers')]
  public function testAnUnknownIdentifierIsNotFound(string $identifier): void
  {
    foreach ([$this->signed("/thumbnail/page/{$identifier}/original/resize-ratio/20x/photo.png"), "/download/page/{$identifier}/photo.png"] as $url)
    {
      try
      {
        $this->open($url);
        self::fail("{$url} must not be found.");
      }
      catch (NotFoundHttpException)
      {
        self::assertSame([], $this->files('thumbnail/page'), 'No thumbnail is written.');
      }
    }
  }

  /**
   * The voters receive the entity in the language asked, whatever the current one.
   *
   * @return void
   */
  public function testAPrivateFileInTheLanguageAsked(): void
  {
    $this->mapFields(UploadParameters::VISIBILITY_PRIVATE);
    $this->page->setCurrentLanguage('en');
    $urls = [$this->generator()->download($this->page, 'image'), $this->generator()->image($this->page, 'image', 'original', 'resize', 20)];
    $languages = [];
    $checker = $this->createStub(AuthorizationCheckerInterface::class);
    $checker->method('isGranted')->willReturnCallback(static function (mixed $attribute, mixed $subject) use (&$languages): bool {
      if ($subject instanceof PrivateFile && $subject->object instanceof Page)
      {
        $languages[] = $subject->object->getLanguageCurrent();
      }

      return true;
    });

    $files = [];
    foreach ($urls as $url)
    {
      $this->page->setCurrentLanguage('fr');
      $response = $this->open((string) $url, $checker);
      self::assertInstanceOf(BinaryFileResponse::class, $response);
      $files[] = $response->getFile()->getPathname();
    }

    self::assertSame(["{$this->root}/uploads/page/image/photo__UNIQID__en.png", "{$this->root}/thumbnail/page/42@en/image/original/resize-ratio/20x/photo.png"], $files);
    self::assertSame(['en', 'en'], $languages);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function privateUrls(): iterable
  {
    yield 'download, refused' => ['/download/page/42@en/image/photo.png'];
    yield 'download, language without translation' => ['/download/page/42@de/image/photo.png'];
    yield 'thumbnail, refused' => ['/thumbnail/page/42@en/image/original/resize-ratio/20x/photo.png'];
    yield 'thumbnail, language without translation' => ['/thumbnail/page/42@de/image/original/resize-ratio/20x/photo.png'];
  }

  /**
   * The same answer whether the translation exists or not.
   *
   * @param string $url
   *
   * @return void
   */
  #[DataProvider('privateUrls')]
  public function testAPrivateFileIsRefused(string $url): void
  {
    $this->mapFields(UploadParameters::VISIBILITY_PRIVATE);
    $checker = $this->createStub(AuthorizationCheckerInterface::class);
    $checker->method('isGranted')->willReturn(false);

    $this->expectException(AccessDeniedException::class);

    $this->open($url, $checker);
  }

  /**
   * @return void
   */
  public function testTheIdOfAnEntityNotTranslatedIsNeverCut(): void
  {
    $uploadParameters = new UploadParameters('default_file');
    $uploadParameters->keyname = 'document';
    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path());
    new EntityMapping(DocumentEntity::class, 'document_entity')->addFieldMapping('document', $fieldFileMapping);
    $object = new DocumentEntity();
    $object->setId('john@fr');
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getObject')->willReturnCallback(static fn (string $class, string $id): ?DocumentEntity => 'john@fr' === $id ? $object : null);

    self::assertSame('john@fr', ObjectIdentifier::build($fieldFileMapping, $object));
    self::assertSame($object, ObjectIdentifier::find($mapping, $fieldFileMapping, 'document_entity', 'john@fr'));
  }

  /**
   * @return void
   */
  public function testTheIdOfATranslatedEntityCanHaveTheSeparator(): void
  {
    $this->page->setId('john@home');
    $this->page->setCurrentLanguage('en');

    $identifier = ObjectIdentifier::build($this->fieldFileMapping('image'), $this->page);

    self::assertSame('john@home@en', $identifier);
    foreach ([$identifier, 'john@home'] as $asked)
    {
      self::assertSame($this->page, ObjectIdentifier::find($this->mapping, $this->fieldFileMapping('image'), 'page', $asked));
    }
  }

  /**
   * @param class-string<PageTranslate> $translateClass
   *
   * @return void
   */
  #[DataProvider('translateClasses')]
  public function testTheIdentifierOfATranslationIsTheOneOfItsEntity(string $translateClass): void
  {
    $this->page = $this->createPage($translateClass);

    self::assertSame('42@en', ObjectIdentifier::build($this->fieldFileMapping('image'), $this->translate('en')));
    self::assertSame('42', ObjectIdentifier::id($this->translate('en')));
  }

  /**
   * @return iterable<string, array{string, string, string|null, list<string>}>
   */
  public static function deletedThumbnails(): iterable
  {
    yield 'translated field' => ['image', 'en', null, ['42/banner/original/a.png', '42@fr/image/desktop/a.png', '42@fr/image/original/a.png']];
    yield 'one type of a translated field' => ['image', 'en', 'desktop', ['42/banner/original/a.png', '42/image/original/a.png', '42@en/image/original/a.png', '42@fr/image/desktop/a.png', '42@fr/image/original/a.png']];
    yield 'field of the entity' => ['banner', 'en', null, ['42/image/desktop/a.png', '42/image/original/a.png', '42@en/image/desktop/a.png', '42@en/image/original/a.png', '42@fr/image/desktop/a.png', '42@fr/image/original/a.png']];
  }

  /**
   * @param string       $fieldname
   * @param string       $language
   * @param string|null  $type
   * @param list<string> $kept
   *
   * @return void
   */
  #[DataProvider('deletedThumbnails')]
  public function testTheThumbnailsOfTheCurrentLanguageAreDeleted(string $fieldname, string $language, ?string $type, array $kept): void
  {
    foreach (['42/banner/original', '42/image/original', '42/image/desktop', '42@en/image/original', '42@en/image/desktop', '42@fr/image/original', '42@fr/image/desktop'] as $folder)
    {
      mkdir("{$this->root}/thumbnail/page/{$folder}", 0o777, true);
      touch("{$this->root}/thumbnail/page/{$folder}/a.png");
    }
    $this->page->setCurrentLanguage($language);

    $this->uploader()->deleteThumbnails($this->fieldFileMapping($fieldname), $this->page, $type);

    self::assertSame($kept, $this->files('thumbnail/page'));
  }

  /**
   * Opens an address with its route and the controller.
   *
   * @param string                             $url
   * @param AuthorizationCheckerInterface|null $checker
   *
   * @return Response
   */
  private function open(string $url, ?AuthorizationCheckerInterface $checker = null): Response
  {
    $request = Request::create($url);
    $route = new UrlMatcher($this->routes(), new RequestContext())->match((string) parse_url($url, PHP_URL_PATH));
    $imageRender = new ImageRender($this->mapping, $this->image(), $this->createStub(UploadsConfiguration::class), $this->cropper(), $this->compression());
    $controller = new FileController($imageRender, new FileDownloader($this->mapping), $checker, privatePath: $this->root, thumbnailSigner: new ThumbnailSigner('test-secret'));
    if ('austral_entity_file_download' === $route['_route'])
    {
      return $controller->download($request, $route['entityKey'], $route['fieldname'], $route['id'], $route['value']);
    }

    return $controller->thumbnail($request, $route['entityKey'], $route['id'], $route['fieldname'], $route['type'], $route['mode'], $route['width'], $route['height'], $route['value'], $route['extension']);
  }

  /**
   * @return Generator<object>
   */
  private function generator(): Generator
  {
    $router = $this->createStub(RouterInterface::class);
    $router->method('getRouteCollection')->willReturn($this->routes());
    $router->method('generate')->willReturnCallback(new UrlGenerator($this->routes(), new RequestContext())->generate(...));

    return new Generator($router, $this->mapping, thumbnailSigner: new ThumbnailSigner('test-secret'));
  }

  /**
   * An address written by hand, signed by the site.
   *
   * @param string $url
   *
   * @return string
   */
  private function signed(string $url): string
  {
    return new ThumbnailSigner('test-secret')->sign($url);
  }

  /**
   * @return RouteCollection
   */
  private function routes(): RouteCollection
  {
    return new YamlFileLoader(new FileLocator(\dirname(__DIR__, 3).'/config'))->load('routes.yaml');
  }
}
