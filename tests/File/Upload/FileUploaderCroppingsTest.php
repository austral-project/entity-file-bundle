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
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\CroppedPictureEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A new picture sent to a field: the croppings made on its former picture are removed, those made on the new one in
 * the form (to generate) are kept; the croppings of the other fields do not change.
 */
#[CoversClass(FileUploader::class)]
final class FileUploaderCroppingsTest extends TestCase
{
  private const array CROPPING = ['cropBoxData' => ['left' => 10, 'top' => 10, 'width' => 100, 'height' => 50]];

  /**
   * @var string
   */
  private string $root;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-croppings-'.bin2hex(random_bytes(6));
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->root);
  }

  public function testANewPictureRemovesTheCroppingsOfTheFormerOne(): void
  {
    $entity = $this->entity();

    $this->uploader()->uploadFile($this->fieldFileMapping(), $entity, $this->uploadedFile());

    self::assertSame(['logo' => ['wide' => self::CROPPING]], $entity->getCropperData(), 'The field has no cropping, the other field keeps its own.');
  }

  public function testTheCroppingsMadeOnTheNewPictureAreKept(): void
  {
    $entity = $this->entity();
    $entity->setGenerateCropperByKey(['image' => ['square' => 1], 'logo' => ['wide' => 1]]);

    $this->uploader()->uploadFile($this->fieldFileMapping(), $entity, $this->uploadedFile());

    self::assertSame(['image' => ['square' => self::CROPPING], 'logo' => ['wide' => self::CROPPING]], $entity->getCropperData());
  }

  public function testAFieldWithoutCroppingIsUnchanged(): void
  {
    $entity = new CroppedPictureEntity();
    $entity->setId('picture-1');
    $entity->setCropperData(['logo' => ['wide' => self::CROPPING]]);

    $this->uploader()->uploadFile($this->fieldFileMapping(), $entity, $this->uploadedFile());

    self::assertSame(['logo' => ['wide' => self::CROPPING]], $entity->getCropperData());
  }

  /**
   * An entity with a former picture cropped twice, and another field cropped.
   *
   * @return CroppedPictureEntity
   */
  private function entity(): CroppedPictureEntity
  {
    $entity = new CroppedPictureEntity();
    $entity->setId('picture-1');
    $entity->setCropperData([
      'image' => ['wide' => self::CROPPING, 'square' => self::CROPPING],
      'logo' => ['wide' => self::CROPPING],
    ]);

    return $entity;
  }

  /**
   * @return FileUploader<object>
   */
  private function uploader(): FileUploader
  {
    $image = new Image(Imagine::class, new Compression(new CompressionConfiguration([])));

    return new FileUploader($this->createStub(Mapping::class), $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), $image);
  }

  /**
   * @return UploadedFile
   */
  private function uploadedFile(): UploadedFile
  {
    $source = "{$this->root}/sent/picture.png";
    mkdir(\dirname($source), 0o777, true);
    imagepng(imagecreatetruecolor(20, 10), $source);

    return new UploadedFile($source, 'picture.png', test: true);
  }

  /**
   * @return FieldFileMapping<object>
   */
  private function fieldFileMapping(): FieldFileMapping
  {
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/picture", "{$this->root}/thumbnail/picture"));
    $fieldFileMapping->setFieldname('image');

    return $fieldFileMapping;
  }
}
