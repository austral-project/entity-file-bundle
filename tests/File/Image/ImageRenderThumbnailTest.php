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
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Real thumbnails of a picture of 800 x 400 pixels: "o" fills the area asked, "i" stays inside it, with or without
 * the suffix added by Generator.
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
