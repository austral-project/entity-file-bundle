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

namespace Austral\EntityFileBundle\Tests\File\Cropper;

use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Real pictures are cropped with the measures of cropper.js, decimal numbers in the pixels of the screen.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(Cropper::class)]
#[RequiresPhpExtension('gd')]
final class CropperTest extends TestCase
{
  private const int NATURAL_WIDTH = 1600;

  private const int NATURAL_HEIGHT = 900;

  private const int WHITE = 0xFFFFFF;

  private const int RED = 0xFF0000;

  /**
   * @var string
   */
  private string $root;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-cropper-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document", 0o777, true);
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
   * Measures of cropper.js, then the area expected in the original picture (left, top, width, height).
   *
   * @return iterable<string, array{array<string, mixed>, array{int, int, int, int}}>
   */
  public static function measures(): iterable
  {
    $display = ['naturalWidth' => 1600, 'naturalHeight' => 900, 'width' => 700, 'height' => 393.75];

    yield 'decimal measures, picture shown at 700 px' => [
      ['cropBoxData' => ['left' => 100.4, 'top' => 50.2, 'width' => 350.3, 'height' => 196.9], 'cropCanvas' => ['left' => 0, 'top' => 0], 'imageData' => $display],
      [229, 115, 801, 450],
    ];
    yield 'integer measures, picture shown at 700 px' => [
      ['cropBoxData' => ['left' => 70, 'top' => 35, 'width' => 350, 'height' => 175], 'cropCanvas' => ['left' => 0, 'top' => 0], 'imageData' => $display],
      [160, 80, 800, 400],
    ];
    yield 'decimals kept until the zoom' => [
      ['cropBoxData' => ['left' => 10.75, 'top' => 5.75, 'width' => 100.75, 'height' => 50.75], 'cropCanvas' => ['left' => 0, 'top' => 0], 'imageData' => ['naturalWidth' => 1600, 'naturalHeight' => 900, 'width' => 400, 'height' => 225]],
      [43, 23, 403, 203],
    ];
    yield 'shifted canvas' => [
      ['cropBoxData' => ['left' => 150.5, 'top' => 60.5, 'width' => 350, 'height' => 175], 'cropCanvas' => ['left' => 80.5, 'top' => 25.5], 'imageData' => $display],
      [160, 80, 800, 400],
    ];
    yield 'canvas on the left of the container' => [
      ['cropBoxData' => ['left' => 20, 'top' => 10, 'width' => 350, 'height' => 175], 'cropCanvas' => ['left' => -50, 'top' => -25], 'imageData' => $display],
      [160, 80, 800, 400],
    ];
    yield 'frame beyond the right and the bottom' => [
      ['cropBoxData' => ['left' => 600, 'top' => 300, 'width' => 400, 'height' => 300], 'cropCanvas' => ['left' => 0, 'top' => 0], 'imageData' => ['naturalWidth' => 1600, 'naturalHeight' => 900, 'width' => 800, 'height' => 450]],
      [1200, 600, 400, 300],
    ];
    yield 'frame before the left and the top' => [
      ['cropBoxData' => ['left' => -10, 'top' => -10, 'width' => 200, 'height' => 100], 'cropCanvas' => ['left' => 0, 'top' => 0], 'imageData' => ['naturalWidth' => 1600, 'naturalHeight' => 900, 'width' => 800, 'height' => 450]],
      [0, 0, 400, 200],
    ];
    yield 'frame smaller than a pixel' => [
      ['cropBoxData' => ['left' => 100, 'top' => 100, 'width' => 0.1, 'height' => 0.1], 'cropCanvas' => ['left' => 0, 'top' => 0], 'imageData' => ['naturalWidth' => 1600, 'naturalHeight' => 900, 'width' => 800, 'height' => 450]],
      [200, 200, 1, 1],
    ];
  }

  /**
   * The area expected is red in a white picture: a cropping shifted by one pixel has a white corner.
   *
   * @param array<string, mixed>      $cropperData
   * @param array{int, int, int, int} $area
   *
   * @return void
   */
  #[DataProvider('measures')]
  public function testThePictureIsCroppedToTheFrame(array $cropperData, array $area): void
  {
    [$left, $top, $width, $height] = $area;
    $this->createPicture($left, $top, $width, $height);

    $this->cropper()->crop($this->object(), 'document', 'desktop', $cropperData);

    self::assertFileExists($this->croppedPath());
    $picture = imagecreatefrompng($this->croppedPath());
    self::assertInstanceOf(\GdImage::class, $picture);
    self::assertSame([$width, $height], [imagesx($picture), imagesy($picture)]);
    foreach ([[0, 0], [$width - 1, 0], [0, $height - 1], [$width - 1, $height - 1]] as [$x, $y])
    {
      self::assertSame(self::RED, imagecolorat($picture, $x, $y) & self::WHITE, "Pixel {$x} x {$y} of the cropping.");
    }
  }

  /**
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function unusableMeasures(): iterable
  {
    $frame = ['left' => 10, 'top' => 10, 'width' => 100, 'height' => 100];
    $canvas = ['left' => 0, 'top' => 0];
    $display = ['naturalWidth' => 1600, 'naturalHeight' => 900, 'width' => 800, 'height' => 450];

    yield 'no picture' => [['cropBoxData' => $frame, 'cropCanvas' => $canvas]];
    yield 'no natural width' => [['cropBoxData' => $frame, 'cropCanvas' => $canvas, 'imageData' => ['naturalWidth' => 0] + $display]];
    yield 'no natural height' => [['cropBoxData' => $frame, 'cropCanvas' => $canvas, 'imageData' => ['naturalHeight' => 0] + $display]];
    yield 'picture not displayed' => [['cropBoxData' => $frame, 'cropCanvas' => $canvas, 'imageData' => ['width' => 0] + $display]];
    yield 'negative display' => [['cropBoxData' => $frame, 'cropCanvas' => $canvas, 'imageData' => ['width' => -800] + $display]];
    yield 'no frame' => [['cropCanvas' => $canvas, 'imageData' => $display]];
    yield 'empty frame' => [['cropBoxData' => ['width' => 0, 'height' => 0] + $frame, 'cropCanvas' => $canvas, 'imageData' => $display]];
    yield 'not numbers' => [['cropBoxData' => ['width' => 'wide'] + $frame, 'cropCanvas' => $canvas, 'imageData' => $display]];
  }

  /**
   * @param array<string, mixed> $cropperData
   *
   * @return void
   */
  #[DataProvider('unusableMeasures')]
  public function testNothingIsCroppedWithoutUsableMeasures(array $cropperData): void
  {
    $this->createPicture(0, 0, 100, 100);

    $this->cropper()->crop($this->object(), 'document', 'desktop', $cropperData);

    self::assertFileDoesNotExist($this->croppedPath());
  }

  /**
   * @return string
   */
  private function croppedPath(): string
  {
    return "{$this->root}/uploads/document/photo__CROP__desktop.png";
  }

  /**
   * White original picture with a red area.
   *
   * @param int $left
   * @param int $top
   * @param int $width
   * @param int $height
   *
   * @return void
   */
  private function createPicture(int $left, int $top, int $width, int $height): void
  {
    $picture = imagecreatetruecolor(self::NATURAL_WIDTH, self::NATURAL_HEIGHT);
    imagefill($picture, 0, 0, self::WHITE);
    imagefilledrectangle($picture, $left, $top, $left + $width - 1, $top + $height - 1, self::RED);
    imagepng($picture, "{$this->root}/uploads/document/photo.png");
  }

  /**
   * @return DocumentEntity
   */
  private function object(): DocumentEntity
  {
    $object = new DocumentEntity();
    $object->setDocument('photo.png');

    return $object;
  }

  /**
   * Cropper without compression command.
   *
   * @return Cropper<object>
   */
  private function cropper(): Cropper
  {
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'document';
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn(new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail")));

    return new Cropper(new Image(Imagine::class, new Compression(new CompressionConfiguration([]))), $mapping);
  }
}
