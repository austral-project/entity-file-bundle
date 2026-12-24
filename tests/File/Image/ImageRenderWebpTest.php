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

use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\AnimatedWebp;
use Austral\EntityFileBundle\Tests\Fixtures\PictureEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A WebP picture is resized as a JPEG or a PNG, except an animated one, that GD cannot read.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(ImageRender::class)]
#[RequiresPhpExtension('gd')]
#[RequiresFunction('imagewebp')]
final class ImageRenderWebpTest extends TestCase
{
  /**
   * @var string
   */
  private string $root;

  /**
   * Formats asked to the compression, one list by file compressed.
   *
   * @var list<array<int, string>>
   */
  private array $otherFormats = [];

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-webp-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/image", 0o777, true);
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
   * Extension, mode, width and height asked, then the dimensions, the MIME type and the other formats expected.
   *
   * @return iterable<string, array{string, string, int|null, int|null, array{int, int}, string, list<string>}>
   */
  public static function thumbnails(): iterable
  {
    yield 'WebP, width' => ['webp', 'resize-ratio', 200, null, [200, 100], 'image/webp', []];
    yield 'WebP, height' => ['webp', 'resize-ratio', null, 200, [400, 200], 'image/webp', []];
    yield 'WebP, o-ratio' => ['webp', 'o-ratio', 300, 300, [300, 300], 'image/webp', []];
    yield 'WebP, i-ratio' => ['webp', 'i-ratio', 300, 300, [300, 150], 'image/webp', []];
    yield 'PNG' => ['png', 'resize-ratio', 200, null, [200, 100], 'image/png', ['webp']];
    yield 'JPEG' => ['jpg', 'resize-ratio', 200, null, [200, 100], 'image/jpeg', ['webp']];
  }

  /**
   * @param string          $extension
   * @param string          $mode
   * @param int|null        $width
   * @param int|null        $height
   * @param array{int, int} $dimensions
   * @param string          $mimeType
   * @param list<string>    $otherFormats
   *
   * @return void
   */
  #[DataProvider('thumbnails')]
  public function testThePictureIsResized(string $extension, string $mode, ?int $width, ?int $height, array $dimensions, string $mimeType, array $otherFormats): void
  {
    $this->createPicture($extension);

    $path = $this->render($extension, $mode, $width, $height);

    self::assertSame("{$this->root}/thumbnail/42/image/original/{$mode}/{$width}x{$height}/photo.{$extension}", $path);
    $size = getimagesize($path);
    self::assertIsArray($size);
    self::assertSame($dimensions, [$size[0], $size[1]]);
    self::assertSame($mimeType, $size['mime']);
    self::assertSame([$otherFormats], $this->otherFormats, 'The compression never receives WebP twice.');
  }

  /**
   * @return void
   */
  public function testTheTransparencyIsKept(): void
  {
    $this->createPicture('webp');

    $thumbnail = imagecreatefromwebp($this->render('webp', 'resize-ratio', 200, null));

    self::assertInstanceOf(\GdImage::class, $thumbnail);
    self::assertSame([200, 100], [imagesx($thumbnail), imagesy($thumbnail)]);
    self::assertSame(127, imagecolorat($thumbnail, 20, 50) >> 24, 'The left half is transparent.');
    self::assertSame(0, imagecolorat($thumbnail, 180, 50) >> 24, 'The right half is opaque.');
  }

  /**
   * @return void
   */
  public function testWithoutDimensionTheWebpIsReturnedAsItIs(): void
  {
    $original = $this->createPicture('webp');

    self::assertFileEquals($original, $this->render('webp', 'resize-ratio', null, null));
  }

  /**
   * @param string $mode
   *
   * @return void
   */
  #[DataProvider('modes')]
  public function testAnAnimatedWebpIsReturnedAsItIs(string $mode): void
  {
    $original = "{$this->root}/uploads/image/photo.webp";
    AnimatedWebp::create($original);

    self::assertFileEquals($original, $this->render('webp', $mode, 200, 200));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function modes(): iterable
  {
    yield 'resize' => ['resize-ratio'];
    yield 'outbound' => ['o-ratio'];
  }

  /**
   * Original picture of 800 x 400 pixels, the left half transparent (black in JPEG).
   *
   * @param string $extension
   *
   * @return string
   */
  private function createPicture(string $extension): string
  {
    $path = "{$this->root}/uploads/image/photo.{$extension}";
    $picture = imagecreatetruecolor(800, 400);
    imagealphablending($picture, false);
    imagesavealpha($picture, true);
    imagefilledrectangle($picture, 0, 0, 399, 399, 0x7F000000);
    imagefilledrectangle($picture, 400, 0, 799, 399, 0xFF0000);
    match ($extension)
    {
      'webp' => imagewebp($picture, $path, IMG_WEBP_LOSSLESS),
      'png' => imagepng($picture, $path),
      default => imagejpeg($picture, $path),
    };

    return $path;
  }

  /**
   * @param string   $extension
   * @param string   $mode
   * @param int|null $width
   * @param int|null $height
   *
   * @return string
   */
  private function render(string $extension, string $mode, ?int $width, ?int $height): string
  {
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $object = new PictureEntity();
    $object->setId('42');
    $object->setImage("photo.{$extension}");
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail"));
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn($fieldFileMapping);
    $mapping->method('getObject')->willReturn($object);
    $compression = $this->createStub(Compression::class);
    $compression->method('compress')->willReturnCallback(function (string $path, array $otherFormats = []): void {
      $this->otherFormats[] = $otherFormats;
    });

    return new ImageRender(
      $mapping,
      new Image(Imagine::class, $compression),
      $this->createStub(UploadsConfiguration::class),
      $this->createStub(Cropper::class),
      $compression,
    )->initRender('picture', '42', 'image', 'original', $mode, $width, $height, 'photo', $extension);
  }
}
