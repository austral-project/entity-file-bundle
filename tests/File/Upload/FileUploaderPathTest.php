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

namespace Austral\EntityFileBundle\Tests\File\Upload;

use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Cropper as CropperAttribute;
use Austral\EntityFileBundle\Attribute\Croppers;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\CroppedPictureEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormInterface;

/**
 * No value of a form or of the database copies or deletes a file outside of the folders of the field, with real files.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FileUploader::class)]
final class FileUploaderPathTest extends TestCase
{
  /**
   * Files that no test of a refused path may delete.
   */
  private const array KEPT_FILES = [
    'config/secret.yaml',
    'uploads/image/photo__UNIQID__1.png',
    'uploads/other/document.pdf',
    'uploads/other/document.webp',
    'thumbnail/42/image/original/photo.webp',
    'thumbnail/42/other/original/document.webp',
    'thumbnail/43/image/desktop/photo.webp',
  ];

  /**
   * @var string
   */
  private string $root;

  /**
   * @var FieldFileMapping<object>
   */
  private FieldFileMapping $fieldFileMapping;

  /**
   * @var CroppedPictureEntity
   */
  private CroppedPictureEntity $object;

  /**
   * @var FileUploader<object>
   */
  private FileUploader $uploader;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-path-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    foreach ([...self::KEPT_FILES, 'thumbnail/42/image/desktop/photo.webp'] as $file)
    {
      $filesystem->dumpFile("{$this->root}/{$file}", 'content');
    }

    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $croppers = new Croppers();
    $croppers->croppers = ['desktop' => new CropperAttribute('desktop')];
    /** @var FieldFileMapping<object> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail"), null, $croppers);
    $this->fieldFileMapping = $fieldFileMapping;
    $this->fieldFileMapping->setFieldname('image');

    $this->object = new CroppedPictureEntity();
    $this->object->setId('42');
    $this->object->setImage('photo__UNIQID__1.png');

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByClass')->willReturn([$this->fieldFileMapping]);
    $this->uploader = new FileUploader($mapping, $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), $this->createStub(Image::class));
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
   * @return iterable<string, array{array-key}>
   */
  public static function unknownCropperKeys(): iterable
  {
    yield 'the thumbnails of another field' => ['../other'];
    yield 'the thumbnails of every object' => ['../../'];
    yield 'the uploads' => ['../../../uploads'];
    yield 'a folder of the project' => ['../../../config'];
    yield 'the folder of the field' => ['.'];
    yield 'a cropper of the field, then its parents' => ['desktop/../../../../config'];
    yield 'a folder of the field that is not a cropper' => ['original'];
    yield 'an integer' => [0];
  }

  /**
   * @param int|string $cropperKey
   *
   * @return void
   */
  #[DataProvider('unknownCropperKeys')]
  public function testAnUnknownCropperKeyOfTheFormDeletesNothing(int|string $cropperKey): void
  {
    $this->object->setGenerateCropperByKey(['image' => [$cropperKey => true]]);

    $this->uploader->uploadFiles($this->createStub(FormInterface::class), $this->object);

    $this->assertFilesKept();
    self::assertFileExists("{$this->root}/thumbnail/42/image/desktop/photo.webp");
  }

  /**
   * @return void
   */
  public function testACropperOfTheFieldDeletesItsThumbnails(): void
  {
    $this->object->setGenerateCropperByKey(['image' => ['desktop' => true]]);

    $this->uploader->uploadFiles($this->createStub(FormInterface::class), $this->object);

    self::assertDirectoryDoesNotExist("{$this->root}/thumbnail/42/image/desktop");
    $this->assertFilesKept();
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function outsideSubDirectories(): iterable
  {
    yield 'the folder of the field' => ['.'];
    yield 'another field' => ['../other'];
    yield 'the uploads' => ['../../../uploads'];
    yield 'a folder of the project' => ['../../../config'];
  }

  /**
   * @param string $subDir
   *
   * @return void
   */
  #[DataProvider('outsideSubDirectories')]
  public function testDeleteThumbnailsStaysInTheFolderOfTheField(string $subDir): void
  {
    $this->uploader->deleteThumbnails($this->fieldFileMapping, $this->object, $subDir);

    $this->assertFilesKept();
  }

  /**
   * @return iterable<string, array{string, string|null}>
   */
  public static function outsideIdentifiers(): iterable
  {
    yield 'the parent folder' => ['..', null];
    yield 'another folder' => ['../../uploads', null];
    yield 'the parent folder, with a sub-folder' => ['..', 'desktop'];
    yield 'another folder, with a sub-folder' => ['../../uploads', 'desktop'];
  }

  /**
   * An identifier that leaves the folder of the thumbnails gives no path, with or without sub-folder.
   *
   * @param string      $id
   * @param string|null $subDir
   *
   * @return void
   */
  #[DataProvider('outsideIdentifiers')]
  public function testThumbnailPathsStayInTheFolderOfTheThumbnails(string $id, ?string $subDir): void
  {
    $this->object->setId($id);

    self::assertSame([], $this->uploader->thumbnailPaths($this->fieldFileMapping, $this->object, $subDir));
    $this->uploader->deleteThumbnails($this->fieldFileMapping, $this->object, $subDir);
    $this->assertFilesKept();
  }

  /**
   * The value is emptied, the file that it points to is kept.
   *
   * @return void
   */
  public function testDeleteFileKeepsAFileOutsideOfTheFolderOfTheField(): void
  {
    $this->object->setImage('../other/document.pdf');

    $this->uploader->deleteFileByFieldname($this->fieldFileMapping, $this->object);

    self::assertNull($this->object->getImage());
    $this->assertFilesKept();
  }

  /**
   * The keys of the cropping data are sent by the form too.
   *
   * @return void
   */
  public function testDeleteFileIgnoresACroppingOutsideOfTheFolderOfTheField(): void
  {
    // the folder "photo__UNIQID__1__CROP__" makes the path of the cropping exist
    mkdir("{$this->root}/uploads/image/photo__UNIQID__1__CROP__");
    $this->object->setCropperData(['image' => ['/../../other/document' => []]]);

    $this->uploader->deleteFileByFieldname($this->fieldFileMapping, $this->object);

    self::assertFileDoesNotExist("{$this->root}/uploads/image/photo__UNIQID__1.png");
    self::assertFileExists("{$this->root}/uploads/other/document.webp");
  }

  /**
   * @return void
   */
  public function testDeleteFileRemovesTheFileItsWebpAndItsCroppings(): void
  {
    $files = ['photo__UNIQID__1.png', 'photo__UNIQID__1.webp', 'photo__UNIQID__1__CROP__desktop.png', 'photo__UNIQID__1__CROP__desktop.webp'];
    foreach ($files as $file)
    {
      touch("{$this->root}/uploads/image/{$file}");
    }

    $this->uploader->deleteFileByFieldname($this->fieldFileMapping, $this->object);

    self::assertNull($this->object->getImage());
    foreach ($files as $file)
    {
      self::assertFileDoesNotExist("{$this->root}/uploads/image/{$file}");
    }
  }

  /**
   * @return iterable<string, array{string, string, string}> value of the source, value of the copy, file not created
   */
  public static function outsideCopies(): iterable
  {
    yield 'source outside' => ['../other/document.pdf', 'copy.pdf', 'uploads/image/copy.pdf'];
    yield 'copy outside' => ['photo__UNIQID__1.png', '../../config/copy.png', 'config/copy.png'];
  }

  /**
   * @param string $source
   * @param string $destination
   * @param string $notCreated
   *
   * @return void
   */
  #[DataProvider('outsideCopies')]
  public function testCopyFileStaysInTheFolderOfTheField(string $source, string $destination, string $notCreated): void
  {
    $this->object->setImage($source);
    $copy = new CroppedPictureEntity();
    $copy->setImage($destination);

    $this->uploader->copyFile($this->fieldFileMapping, $this->object, $copy);

    self::assertFileDoesNotExist("{$this->root}/{$notCreated}");
    $this->assertFilesKept();
  }

  /**
   * assertFilesKept
   *
   * @return void
   */
  private function assertFilesKept(): void
  {
    foreach (self::KEPT_FILES as $file)
    {
      self::assertFileExists("{$this->root}/{$file}");
    }
  }
}
