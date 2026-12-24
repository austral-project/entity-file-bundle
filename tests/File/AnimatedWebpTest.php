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
use Austral\EntityFileBundle\Command\CompressCommand;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\AnimatedWebp;
use Austral\EntityFileBundle\Tests\Fixtures\CroppedPictureEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * An animated WebP is kept as it is from the upload to the thumbnails, with the real services and real files: only the
 * compression tool is replaced, it writes at the end of the files that it receives.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FileUploader::class)]
#[CoversClass(Cropper::class)]
#[CoversClass(Image::class)]
#[CoversClass(ImageRender::class)]
#[CoversClass(Compression::class)]
#[RequiresPhpExtension('gd')]
#[RequiresFunction('imagewebp')]
final class AnimatedWebpTest extends TestCase
{
  /**
   * Usable measures of cropper.js: a quarter of a picture of 800 x 400 pixels.
   */
  private const array CROPPING = [
    'cropBoxData' => ['left' => 0, 'top' => 0, 'width' => 200, 'height' => 100],
    'cropCanvas' => ['left' => 0, 'top' => 0],
    'imageData' => ['naturalWidth' => 800, 'naturalHeight' => 400, 'width' => 400, 'height' => 200],
  ];

  /**
   * @var string
   */
  private string $root;

  /**
   * Files received by the compression tool.
   *
   * @var list<string>
   */
  private array $compressed = [];

  /**
   * @var Mapping<object>
   */
  private Mapping $mapping;

  /**
   * @var FieldFileMapping<CroppedPictureEntity>
   */
  private FieldFileMapping $fieldFileMapping;

  /**
   * @var Compression
   */
  private Compression $compression;

  /**
   * @var CroppedPictureEntity
   */
  private CroppedPictureEntity $object;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-animated-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/image", 0o777, true);
    $this->object = new CroppedPictureEntity();
    $this->object->setId('42');

    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $croppers = new Croppers();
    $croppers->croppers = ['desktop' => new CropperAttribute('desktop')];
    /** @var FieldFileMapping<CroppedPictureEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail"), null, $croppers);
    $this->fieldFileMapping = $fieldFileMapping;
    $entityMapping = new EntityMapping(CroppedPictureEntity::class, 'picture');
    $entityMapping->addFieldMapping('image', $this->fieldFileMapping);
    $this->mapping = $this->createStub(Mapping::class);
    $this->mapping->method('getFieldsMappingByFieldname')->willReturn($this->fieldFileMapping);
    $this->mapping->method('getFieldsMappingByClass')->willReturn([$this->fieldFileMapping]);
    $this->mapping->method('getEntitiesMapping')->willReturn([CroppedPictureEntity::class => $entityMapping]);
    $this->mapping->method('getObject')->willReturn($this->object);

    $this->compression = $this->getMockBuilder(Compression::class)
      ->setConstructorArgs([new CompressionConfiguration(['command' => 'squoosh-cli'])])
      ->onlyMethods(['executeCli'])
      ->getMock();
    $this->compression->method('executeCli')->willReturnCallback(function (string $command, string $path): void {
      $this->compressed[] = $path;
      file_put_contents($path, 'compressed', FILE_APPEND);
    });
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
   * @return iterable<string, array{string, bool}>
   */
  public static function headers(): iterable
  {
    yield 'animated' => ["RIFF\x20\0\0\0WEBPVP8X\x0A\0\0\0\x02", true];
    yield 'animated with transparency' => ["RIFF\x20\0\0\0WEBPVP8X\x0A\0\0\0\x12", true];
    yield 'transparency only' => ["RIFF\x20\0\0\0WEBPVP8X\x0A\0\0\0\x10", false];
    yield 'simple WebP' => ["RIFF\x20\0\0\0WEBPVP8L\x0A\0\0\0\x02", false];
    yield 'cut before the flags' => ["RIFF\x20\0\0\0WEBPVP8X\x0A\0\0\0", false];
    yield 'other format' => ["\x89PNG\r\n\x1A\n".str_repeat("\x02", 20), false];
    yield 'empty' => ['', false];
  }

  /**
   * @param string $header
   * @param bool   $animated
   *
   * @return void
   */
  #[DataProvider('headers')]
  public function testTheAnimationIsReadInTheHeader(string $header, bool $animated): void
  {
    file_put_contents("{$this->root}/file", $header);

    self::assertSame($animated, Image::isAnimatedWebp("{$this->root}/file"));
  }

  /**
   * @return void
   */
  public function testAMissingFileIsNotAnimated(): void
  {
    self::assertFalse(Image::isAnimatedWebp("{$this->root}/missing.webp"));
  }

  /**
   * @return void
   */
  public function testAnUploadedAnimationIsKept(): void
  {
    $content = $this->upload('animated');

    self::assertMatchesRegularExpression('/^photo__UNIQID__\w+\.webp$/', (string) $this->object->getImage());
    self::assertStringEqualsFile($this->originalPath(), $content);
    self::assertSame([], $this->compressed);
  }

  /**
   * @return void
   */
  public function testAnAnimationReplacesAPictureThenIsReplaced(): void
  {
    $this->upload('jpg');
    $jpeg = $this->originalPath();
    mkdir("{$this->root}/thumbnail/42/image", 0o777, true);
    touch("{$this->root}/thumbnail/42/image/photo.jpg");
    $this->compressed = [];

    $content = $this->upload('animated');

    $animation = $this->originalPath();
    self::assertStringEqualsFile($animation, $content);
    self::assertFileDoesNotExist($jpeg);
    self::assertDirectoryDoesNotExist("{$this->root}/thumbnail/42/image");
    self::assertSame([], $this->compressed);

    $this->upload('png');

    self::assertFileDoesNotExist($animation);
    self::assertFileExists($this->originalPath());
  }

  /**
   * @return void
   */
  public function testACopiedAnimationIsKept(): void
  {
    $this->object->setImage('photo__UNIQID__a.webp');
    $content = AnimatedWebp::create($this->originalPath());

    $copy = $this->copy();

    self::assertNotSame('photo__UNIQID__a.webp', $copy->getImage());
    self::assertStringEqualsFile("{$this->root}/uploads/image/{$copy->getImage()}", $content);
    self::assertStringEqualsFile($this->originalPath(), $content);
    self::assertSame([], $this->compressed);
  }

  /**
   * The cropping is asked by the form, then by the display of its thumbnail.
   *
   * @return void
   */
  public function testAnAnimationIsNeverCropped(): void
  {
    $this->object->setImage('photo__UNIQID__a.webp');
    $content = AnimatedWebp::create($this->originalPath());
    $this->object->setCropperData(['image' => ['desktop' => self::CROPPING]]);
    $this->object->setGenerateCropperByKey(['image' => ['desktop' => true]]);

    $this->uploader()->uploadFiles($this->createStub(FormInterface::class), $this->object);
    $thumbnail = $this->render('desktop');

    self::assertStringEqualsFile($thumbnail, $content);
    self::assertSame([$this->originalPath()], glob("{$this->root}/uploads/image/*"), 'No cropped file.');
    self::assertSame([], $this->compressed);
  }

  /**
   * The second display reads the thumbnail written by the first one.
   *
   * @return void
   */
  public function testTheThumbnailIsTheAnimationAtEveryDisplay(): void
  {
    $this->object->setImage('photo__UNIQID__a.webp');
    $content = AnimatedWebp::create($this->originalPath());

    self::assertStringEqualsFile($this->render(), $content, 'First display.');
    $second = $this->render();
    self::assertSame("{$this->root}/thumbnail/42/image/original/resize-ratio/200x200/photo.webp", $second);
    self::assertStringEqualsFile($second, $content, 'Second display.');
    self::assertSame([], $this->compressed);
  }

  /**
   * @return void
   */
  public function testTheCommandDoesNotCompressAnAnimation(): void
  {
    $content = AnimatedWebp::create("{$this->root}/uploads/image/animated.webp");
    imagepng(imagecreatetruecolor(10, 10), "{$this->root}/uploads/image/photo.png");

    $status = new CommandTester(new CompressCommand($this->compression, $this->mapping, 'austral:file:compress'))->execute([]);

    self::assertSame(Command::SUCCESS, $status);
    self::assertStringEqualsFile("{$this->root}/uploads/image/animated.webp", $content);
    self::assertSame(["{$this->root}/uploads/image/photo.png"], $this->compressed);
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function stillPictures(): iterable
  {
    yield 'WebP' => ['webp', 'image/webp'];
    yield 'JPEG' => ['jpg', 'image/jpeg'];
  }

  /**
   * @param string $extension
   * @param string $mimeType
   *
   * @return void
   */
  #[DataProvider('stillPictures')]
  public function testAStillPictureIsCompressedCroppedAndResized(string $extension, string $mimeType): void
  {
    $this->object->setCropperData(['image' => ['desktop' => self::CROPPING]]);
    $this->object->setGenerateCropperByKey(['image' => ['desktop' => true]]);

    $this->upload($extension);
    $cropped = str_replace(".{$extension}", "__CROP__desktop.{$extension}", $this->originalPath());
    $thumbnail = $this->render();
    $copy = $this->copy();

    $expected = [
      $this->originalPath() => [800, 400],
      $cropped => [400, 200],
      $thumbnail => [400, 200],
      "{$this->root}/uploads/image/{$copy->getImage()}" => [800, 400],
    ];
    foreach ($expected as $path => $dimensions)
    {
      $size = getimagesize($path);
      self::assertIsArray($size);
      self::assertSame([...$dimensions, $mimeType], [$size[0], $size[1], $size['mime']]);
    }
    self::assertSame(array_keys($expected), $this->compressed);
  }

  /**
   * Uploads a file of 800 x 400 pixels in the field "image" of the entity.
   *
   * @param string $format "animated" (WebP) or the extension of a still picture
   *
   * @return string Content of the file sent
   */
  private function upload(string $format): string
  {
    $extension = 'animated' === $format ? 'webp' : $format;
    $path = "{$this->root}/sent.{$extension}";
    $picture = imagecreatetruecolor(800, 400);
    match ($format)
    {
      'animated' => AnimatedWebp::create($path),
      'webp' => imagewebp($picture, $path),
      'png' => imagepng($picture, $path),
      default => imagejpeg($picture, $path),
    };
    $content = (string) file_get_contents($path);
    $this->object->setUploadFileByFieldname('image', new UploadedFile($path, "Photo.{$extension}", test: true));

    $this->uploader()->uploadFiles($this->createStub(FormInterface::class), $this->object);

    return $content;
  }

  /**
   * Duplicates the file of the entity, as the duplication of the entity does.
   *
   * @return CroppedPictureEntity
   */
  private function copy(): CroppedPictureEntity
  {
    $copy = new CroppedPictureEntity();
    /** @var FieldFileMapping<object> $fieldFileMapping */
    $fieldFileMapping = $this->fieldFileMapping;
    $this->uploader()
      ->copyFilename($fieldFileMapping, $this->object, $copy)
      ->copyFile($fieldFileMapping, $this->object, $copy);

    return $copy;
  }

  /**
   * Thumbnail that covers 200 x 200 pixels.
   *
   * @param string $type
   *
   * @return string
   */
  private function render(string $type = 'original'): string
  {
    return new ImageRender($this->mapping, $this->image(), $this->createStub(UploadsConfiguration::class), $this->cropper(), $this->compression)
      ->initRender('picture', '42', 'image', $type, 'resize-ratio', 200, 200);
  }

  /**
   * @return string
   */
  private function originalPath(): string
  {
    return "{$this->root}/uploads/image/{$this->object->getImage()}";
  }

  /**
   * @return FileUploader<object>
   */
  private function uploader(): FileUploader
  {
    return new FileUploader($this->mapping, $this->cropper(), $this->createStub(CropperConfiguration::class), $this->image());
  }

  /**
   * @return Cropper<object>
   */
  private function cropper(): Cropper
  {
    return new Cropper($this->image(), $this->mapping);
  }

  /**
   * @return Image<object>
   */
  private function image(): Image
  {
    return new Image(Imagine::class, $this->compression);
  }
}
