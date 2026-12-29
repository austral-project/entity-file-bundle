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

namespace Austral\EntityFileBundle\Tests\File\Image;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Cropper as CropperAttribute;
use Austral\EntityFileBundle\Attribute\Croppers;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\CroppedPictureEntity;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Real thumbnails of a picture of 800 x 400 pixels: "o" fills the area asked, "i" stays inside it, with or without
 * the suffix added by Generator. Without $render (address not signed), nothing is written.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(ImageRender::class)]
#[RequiresPhpExtension('gd')]
final class ImageRenderThumbnailTest extends TestCase
{
  /**
   * @var string
   */
  private string $root;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-render-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document", 0o777, true);
    imagepng(imagecreatetruecolor(800, 400), "{$this->root}/uploads/document/photo.png");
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
   * @return iterable<string, array{string, int, int, int, int}>
   */
  public static function modes(): iterable
  {
    yield 'o-ratio, square' => ['o-ratio', 300, 300, 300, 300];
    yield 'o-ratio, portrait' => ['o-ratio', 100, 300, 100, 300];
    yield 'o, square' => ['o', 300, 300, 300, 300];
    yield 'i-ratio, square' => ['i-ratio', 300, 300, 300, 150];
    yield 'i-ratio, limited by the height' => ['i-ratio', 300, 100, 200, 100];
    yield 'i, square' => ['i', 300, 300, 300, 150];
  }

  /**
   * @param string $mode
   * @param int    $width
   * @param int    $height
   * @param int    $expectedWidth
   * @param int    $expectedHeight
   *
   * @return void
   */
  #[DataProvider('modes')]
  public function testTheDimensionsOfTheThumbnail(string $mode, int $width, int $height, int $expectedWidth, int $expectedHeight): void
  {
    $path = $this->imageRender()->initRender('document_entity', '42', 'document', 'original', $mode, $width, $height, 'photo', 'png');

    self::assertSame("{$this->root}/thumbnail/42/document/original/{$mode}/{$width}x{$height}/photo.png", $path, 'The mode of the URL stays in the path.');
    $size = getimagesize($path);
    self::assertIsArray($size);
    self::assertSame([$expectedWidth, $expectedHeight], [$size[0], $size[1]]);
  }

  /**
   * Parameters of the URL: type, mode, width, height, value and extension.
   *
   * @return iterable<string, array{string, string, int|null, int|null, string|null, string|null}>
   */
  public static function thumbnails(): iterable
  {
    yield 'with a size' => ['original', 'resize-ratio', 300, null, 'photo', 'png'];
    yield 'without size' => ['original', 'resize-ratio', null, null, 'photo', 'png'];
    yield 'without the name of the file' => ['original', 'resize-ratio', 300, null, null, null];
    yield 'without extension' => ['original', 'resize-ratio', 300, null, 'photo', null];
    yield 'another extension' => ['original', 'resize-ratio', 300, null, 'photo', 'webp'];
    yield 'another extension, without size' => ['original', 'resize-ratio', null, null, 'photo', 'jpg'];
    yield 'another name' => ['original', 'o-ratio', 300, 300, 'other', 'png'];
    yield 'cropper never cropped' => ['desktop', 'resize-ratio', 300, null, 'photo', 'png'];
  }

  /**
   * $render false: nothing is written, nothing is cropped, even forced; the same thumbnail is written with $render true.
   *
   * @param string      $type
   * @param string      $mode
   * @param int|null    $width
   * @param int|null    $height
   * @param string|null $value
   * @param string|null $extension
   *
   * @return void
   */
  #[DataProvider('thumbnails')]
  public function testNothingIsWrittenWithoutRender(string $type, string $mode, ?int $width, ?int $height, ?string $value, ?string $extension): void
  {
    $imageRender = $this->croppedImageRender();
    foreach ([false, true] as $force)
    {
      try
      {
        $imageRender->initRender('picture', '42', 'image', $type, $mode, $width, $height, $value, $extension, $force, render: false);
        self::fail('The thumbnail is not on the disk.');
      }
      catch (\InvalidArgumentException $exception)
      {
        self::assertStringContainsString('not on the disk', $exception->getMessage());
        self::assertSame(['uploads/image/photo.png'], $this->files());
      }
    }

    $imageRender->initRender('picture', '42', 'image', $type, $mode, $width, $height, $value, $extension);

    self::assertGreaterThan(1, \count($this->files()), 'Written with $render true.');
    self::assertSame('desktop' === $type, is_file("{$this->root}/uploads/image/photo__CROP__desktop.png"));
  }

  /**
   * $render false: the thumbnail on the disk is returned as it is, $force is ignored.
   *
   * @return void
   */
  public function testAThumbnailOnTheDiskIsReturnedWithoutRender(): void
  {
    $folder = "{$this->root}/thumbnail/42/image/original/resize-ratio/300x";
    mkdir($folder, 0o777, true);
    file_put_contents("{$folder}/photo.png", 'stale thumbnail');

    foreach ([false, true] as $force)
    {
      $path = $this->croppedImageRender()->initRender('picture', '42', 'image', 'original', 'resize-ratio', 300, null, 'photo', 'png', $force, render: false);

      self::assertSame("{$folder}/photo.png", $path);
      self::assertStringEqualsFile($path, 'stale thumbnail');
    }
    $this->croppedImageRender()->initRender('picture', '42', 'image', 'original', 'resize-ratio', 300, null, 'photo', 'png', true);
    self::assertStringNotEqualsFile("{$folder}/photo.png", 'stale thumbnail', 'Forced with $render true.');
  }

  /**
   * Relative paths of every file of the test, sorted.
   *
   * @return list<string>
   */
  private function files(): array
  {
    $files = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file)
    {
      $files[] = substr((string) $file, \strlen($this->root) + 1);
    }
    sort($files);

    return $files;
  }

  /**
   * Field "image" with the cropper "desktop", placed on the picture but not cropped yet, and a real Cropper.
   *
   * @return ImageRender<object>
   */
  private function croppedImageRender(): ImageRender
  {
    if (is_dir("{$this->root}/uploads/document"))
    {
      rename("{$this->root}/uploads/document", "{$this->root}/uploads/image");
    }
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $croppers = new Croppers();
    $croppers->croppers = ['desktop' => new CropperAttribute('desktop')];
    /** @var FieldFileMapping<CroppedPictureEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail"), null, $croppers);
    new EntityMapping(CroppedPictureEntity::class, 'picture')->addFieldMapping('image', $fieldFileMapping);
    $object = new CroppedPictureEntity();
    $object->setId('42');
    $object->setImage('photo.png');
    $object->setCropperData(['image' => ['desktop' => [
      'cropBoxData' => ['left' => 0, 'top' => 0, 'width' => 400, 'height' => 200],
      'cropCanvas' => ['left' => 0, 'top' => 0],
      'imageData' => ['naturalWidth' => 800, 'naturalHeight' => 400, 'width' => 800],
    ]]]);
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn($fieldFileMapping);
    $mapping->method('getObject')->willReturn($object);
    $compression = new Compression(new CompressionConfiguration([]));
    $image = new Image(Imagine::class, $compression);

    return new ImageRender($mapping, $image, $this->createStub(UploadsConfiguration::class), new Cropper($image, $mapping), $compression);
  }

  /**
   * @return ImageRender<object>
   */
  private function imageRender(): ImageRender
  {
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'document';
    $object = new DocumentEntity();
    $object->setId('42');
    $object->setDocument('photo.png');
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn(new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail")));
    $mapping->method('getObject')->willReturn($object);
    $compression = new Compression(new CompressionConfiguration([]));

    return new ImageRender(
      $mapping,
      new Image(Imagine::class, $compression),
      $this->createStub(UploadsConfiguration::class),
      $this->createStub(Cropper::class),
      $compression,
    );
  }
}
