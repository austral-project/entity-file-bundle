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

namespace Austral\EntityFileBundle\Tests\File;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Cropper as CropperAttribute;
use Austral\EntityFileBundle\Attribute\Croppers;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\Page;
use Austral\EntityFileBundle\Tests\Fixtures\PageFileTranslate;
use Austral\EntityFileBundle\Tests\Fixtures\PageTranslate;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Page "42" with real files in a temporary folder: a banner, and an image by language (French, the reference, and
 * English). The width of a picture tells which one it is.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
abstract class TranslatedFilesTestCase extends TestCase
{
  protected const int BANNER_WIDTH = 30;

  protected const int FR_WIDTH = 40;

  protected const int EN_WIDTH = 50;

  /**
   * @var string
   */
  protected string $root;

  /**
   * @var Page
   */
  protected Page $page;

  /**
   * @var Mapping<object>
   */
  protected Mapping $mapping;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-translated-'.bin2hex(random_bytes(6));
    $this->mapFields(UploadParameters::VISIBILITY_PUBLIC);
    $this->page = $this->createPage(PageTranslate::class);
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
   * @return iterable<string, array{class-string<PageTranslate>}>
   */
  public static function translateClasses(): iterable
  {
    yield 'without FileInterface' => [PageTranslate::class];
    yield 'with FileInterface' => [PageFileTranslate::class];
  }

  /**
   * Maps "banner" and "image" (with the cropper "desktop") on the entity Page.
   *
   * @param string $visibility
   *
   * @return void
   */
  protected function mapFields(string $visibility): void
  {
    $entityMapping = new EntityMapping(Page::class, 'page');
    foreach (['banner', 'image'] as $fieldname)
    {
      $uploadParameters = new UploadParameters('default_image', visibility: $visibility);
      $uploadParameters->keyname = $fieldname;
      $croppers = new Croppers();
      $croppers->croppers = ['desktop' => new CropperAttribute('desktop')];
      /** @var FieldFileMapping<Page> $fieldFileMapping */
      $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/page", "{$this->root}/thumbnail/page"), null, $croppers);
      $entityMapping->addFieldMapping($fieldname, $fieldFileMapping);
    }
    $this->mapping = $this->createStub(Mapping::class);
    $this->mapping->method('getFieldsMappingByClass')->willReturnCallback(static fn (string $class, string $mappingClass): array => \in_array($class, [Page::class, 'page'], true) ? $entityMapping->getFieldsMappingByClass($mappingClass) : []);
    $this->mapping->method('getFieldsMappingByFieldname')->willReturnCallback(static fn (string $class, string $mappingClass, string $fieldname): mixed => \in_array($class, [Page::class, 'page'], true) ? $entityMapping->getFieldsMappingByFieldname($mappingClass, $fieldname) : null);
    $this->mapping->method('getObject')->willReturnCallback(fn (string $class, string $id): ?Page => $id === $this->page->getId() ? $this->page : null);
  }

  /**
   * @param class-string<PageTranslate> $translateClass
   *
   * @return Page
   */
  protected function createPage(string $translateClass): Page
  {
    $page = new Page();
    $page->setId('42');
    $page->setBanner('banner__UNIQID__a.png');
    $this->createPicture('banner', 'banner__UNIQID__a.png', self::BANNER_WIDTH);
    foreach (['fr' => self::FR_WIDTH, 'en' => self::EN_WIDTH] as $language => $width)
    {
      $translate = new $translateClass();
      $translate->setId("translate-{$language}");
      $translate->setLanguage($language);
      $translate->setIsReferent('fr' === $language);
      $translate->setImage("photo__UNIQID__{$language}.png");
      $page->addTranslateByLanguage($translate);
      $this->createPicture('image', "photo__UNIQID__{$language}.png", $width);
    }

    return $page;
  }

  /**
   * @param string $fieldname
   * @param string $filename
   * @param int    $width
   *
   * @return void
   */
  protected function createPicture(string $fieldname, string $filename, int $width): void
  {
    $folder = "{$this->root}/uploads/page/{$fieldname}";
    if (!is_dir($folder))
    {
      mkdir($folder, 0o777, true);
    }
    imagepng(imagecreatetruecolor(max(1, $width), 10), "{$folder}/{$filename}");
  }

  /**
   * @param string $language
   *
   * @return PageTranslate
   */
  protected function translate(string $language): PageTranslate
  {
    $translate = $this->page->getTranslateByLanguage($language);
    self::assertInstanceOf(PageTranslate::class, $translate);

    return $translate;
  }

  /**
   * Relative paths of the files under a folder, sorted.
   *
   * @param string $folder
   *
   * @return list<string>
   */
  protected function files(string $folder): array
  {
    $files = [];
    $path = "{$this->root}/{$folder}";
    if (is_dir($path))
    {
      foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file)
      {
        $files[] = substr((string) $file, \strlen($path) + 1);
      }
    }
    sort($files);

    return $files;
  }

  /**
   * @param string $fieldname
   *
   * @return FieldFileMapping<object>
   */
  protected function fieldFileMapping(string $fieldname): FieldFileMapping
  {
    $fieldFileMapping = $this->mapping->getFieldsMappingByFieldname(Page::class, FieldFileMapping::class, $fieldname);
    self::assertInstanceOf(FieldFileMapping::class, $fieldFileMapping);

    return $fieldFileMapping;
  }

  /**
   * @return FileUploader<object>
   */
  protected function uploader(): FileUploader
  {
    return new FileUploader($this->mapping, $this->cropper(), $this->createStub(CropperConfiguration::class), $this->image());
  }

  /**
   * @return Cropper<object>
   */
  protected function cropper(): Cropper
  {
    return new Cropper($this->image(), $this->mapping);
  }

  /**
   * Images without compression command.
   *
   * @return Image<object>
   */
  protected function image(): Image
  {
    return new Image(Imagine::class, $this->compression());
  }

  /**
   * @return Compression
   */
  protected function compression(): Compression
  {
    return new Compression(new CompressionConfiguration([]));
  }
}
