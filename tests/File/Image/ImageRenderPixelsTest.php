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
use Austral\EntityFileBundle\Exception\TooManyPixelsException;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Austral\EntityFileBundle\Tests\Fixtures\PngHeader;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A stored picture above max_pixels never gets a thumbnail, with or without dimensions (the compression command decodes
 * the copy too), and a file that is not a picture is refused by Image::open() with an \InvalidArgumentException
 * (FileController answers 404) whose message holds no path.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(ImageRender::class)]
#[CoversClass(Image::class)]
final class ImageRenderPixelsTest extends TestCase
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
    $this->root = sys_get_temp_dir().'/austral-entity-file-render-pixels-'.bin2hex(random_bytes(6));
    PngHeader::write("{$this->root}/uploads/document/flood.png", 30000, 30000);
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->root);
  }

  /**
   * @return iterable<string, array{int|null, int|null}>
   */
  public static function dimensions(): iterable
  {
    yield 'without dimensions (copy and compression)' => [null, null];
    yield 'with dimensions (resize)' => [300, 200];
  }

  #[DataProvider('dimensions')]
  public function testNoThumbnailForAPictureAboveTheMaximumNumberOfPixels(?int $width, ?int $height): void
  {
    try
    {
      $this->imageRender()->initRender('document_entity', '42', 'document', 'original', 'resize', $width, $height, 'flood', 'png');
      self::fail('A TooManyPixelsException was expected.');
    }
    catch (TooManyPixelsException $exception)
    {
      self::assertInstanceOf(\InvalidArgumentException::class, $exception, 'FileController answers 404.');
    }
    self::assertFalse(is_dir("{$this->root}/thumbnail") && $this->hasFile("{$this->root}/thumbnail"), 'No thumbnail is written.');
  }

  public function testAFileThatIsNotAPictureIsAnInvalidArgument(): void
  {
    file_put_contents("{$this->root}/notes.txt", 'Not a picture.');

    try
    {
      new Image(Imagine::class, new Compression(new CompressionConfiguration([])))->open("{$this->root}/notes.txt");
      self::fail('An InvalidArgumentException was expected.');
    }
    catch (\InvalidArgumentException $exception)
    {
      self::assertSame('The file "notes.txt" is not a picture.', $exception->getMessage());
    }
  }

  /**
   * Whether a folder holds a file, in any subfolder.
   *
   * @param string $folder
   *
   * @return bool
   */
  private function hasFile(string $folder): bool
  {
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file)
    {
      return true;
    }

    return false;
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
    $object->setDocument('flood.png');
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
