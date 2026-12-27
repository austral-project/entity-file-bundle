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
use Austral\EntityFileBundle\Exception\TooManyPixelsException;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\PictureEntity;
use Austral\EntityFileBundle\Tests\Fixtures\PngHeader;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * Pictures of huge dimensions (pixel flood) are refused from their header, before being moved or decoded (GD does not
 * respect memory_limit), and a picture that cannot be processed leaves no file in the folder of the field.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FileUploader::class)]
#[CoversClass(Image::class)]
#[CoversClass(TooManyPixelsException::class)]
final class FileUploaderPixelsTest extends TestCase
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
    $this->root = sys_get_temp_dir().'/austral-entity-file-pixels-'.bin2hex(random_bytes(6));
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->root);
  }

  /**
   * A PNG of 30000 x 30000 pixels in a few bytes: refused before the move, the field keeps its value.
   */
  public function testAPictureAboveTheMaximumNumberOfPixelsIsNotMoved(): void
  {
    $source = PngHeader::write("{$this->root}/sent/flood.png", 30000, 30000);
    $entity = new PictureEntity();
    $entity->setImage('old__UNIQID__a.png');

    try
    {
      $this->uploader()->uploadFile($this->fieldFileMapping(), $entity, new UploadedFile($source, 'flood.png', test: true));
      self::fail('A TooManyPixelsException was expected.');
    }
    catch (TooManyPixelsException $exception)
    {
      self::assertSame(30000, $exception->getWidth());
      self::assertSame(30000, $exception->getHeight());
      self::assertSame(Image::DEFAULT_MAX_PIXELS, $exception->getMaxPixels());
      self::assertStringNotContainsString($this->root, $exception->getMessage());
    }
    self::assertFileExists($source);
    self::assertFalse(is_dir("{$this->root}/uploads"), 'Nothing is moved into the folder of the field.');
    self::assertSame('old__UNIQID__a.png', $entity->getImage());
  }

  /**
   * The limit is the one given to Image (austral_entity_file.max_pixels).
   */
  public function testTheLimitIsConfigurable(): void
  {
    $source = "{$this->root}/sent/picture.png";
    mkdir(\dirname($source), 0o777, true);
    imagepng(imagecreatetruecolor(20, 10), $source);

    $this->expectException(TooManyPixelsException::class);

    $this->uploader(maxPixels: 199)->uploadFile($this->fieldFileMapping(), new PictureEntity(), new UploadedFile($source, 'picture.png', test: true));
  }

  /**
   * A picture that GD cannot decode: the moved file is deleted, the field keeps its value.
   */
  public function testAPictureThatCannotBeProcessedLeavesNoFile(): void
  {
    $source = PngHeader::write("{$this->root}/sent/broken.png", 10, 10);
    $entity = new PictureEntity();

    try
    {
      $this->uploader()->uploadFile($this->fieldFileMapping(), $entity, new UploadedFile($source, 'broken.png', test: true));
      self::fail('An exception was expected.');
    }
    catch (TooManyPixelsException $exception)
    {
      self::fail('The picture is small: '.$exception->getMessage());
    }
    catch (\Throwable)
    {
    }
    self::assertFileDoesNotExist($source, 'The file was moved, then deleted.');
    self::assertTrue(is_dir("{$this->root}/uploads/picture/image"));
    self::assertSame([], $this->files('uploads'));
    self::assertNull($entity->getImage());
  }

  /**
   * @return iterable<string, array{string|null, string}>
   */
  public static function tooManyPixelsMessages(): iterable
  {
    yield 'without translator' => [null, 'The picture is too large (30000 x 20000 pixels). The maximum is 40000000 pixels.'];
    yield 'en' => ['en', 'The picture is too large (30000 x 20000 pixels). The maximum is 40000000 pixels.'];
    yield 'fr' => ['fr', "L'image est trop grande (30000 x 20000 pixels). Le maximum est de 40000000 pixels."];
  }

  /**
   * In an Austral form, the error is shown on the field, translated (domain validators), before any upload.
   */
  #[DataProvider('tooManyPixelsMessages')]
  public function testTheFormShowsTheErrorOnTheField(?string $language, string $message): void
  {
    $entity = new PictureEntity();
    $entity->setUploadFileByFieldname('image', new UploadedFile(PngHeader::write("{$this->root}/sent/flood.png", 30000, 20000), 'flood.png', test: true));
    $form = $this->form();

    self::assertFalse($this->uploader($language)->validateImageSizes($form, $entity));
    self::assertCount(1, $form->get('image')->getErrors());
    self::assertSame($message, $form->get('image')->getErrors()[0]->getMessage());
  }

  /**
   * A picture within the limit, a file that is not a picture or a field that is not in the form: no error.
   */
  public function testTheFormAcceptsTheOtherFiles(): void
  {
    mkdir("{$this->root}/sent", 0o777, true);
    imagepng(imagecreatetruecolor(20, 10), "{$this->root}/sent/small.png");
    file_put_contents("{$this->root}/sent/notes.txt", 'Not a picture.');
    $entity = new PictureEntity();
    $entity->setUploadFiles([
      'image' => new UploadedFile("{$this->root}/sent/small.png", 'small.png', test: true),
      'document' => new UploadedFile(PngHeader::write("{$this->root}/sent/flood.png", 30000, 30000), 'flood.png', test: true),
    ]);
    $form = $this->form();

    self::assertTrue($this->uploader()->validateImageSizes($form, $entity));
    $entity->setUploadFiles(['image' => new UploadedFile("{$this->root}/sent/notes.txt", 'notes.txt', test: true)]);
    self::assertTrue($this->uploader()->validateImageSizes($form, $entity));
    self::assertCount(0, $form->get('image')->getErrors());
  }

  /**
   * Thumbnails and croppings open the stored file with Image::open(): a huge picture is never decoded, and its
   * dimensions are still described from the header.
   */
  public function testImageNeverDecodesAHugePicture(): void
  {
    $path = PngHeader::write("{$this->root}/stored/flood.png", 30000, 30000);
    $image = $this->image();

    self::assertSame(['width' => 30000, 'height' => 30000], $image->infosForReelImage($path));
    self::assertNull($image->checkPixels(__FILE__), 'Not a picture: nothing to check.');
    $this->expectException(TooManyPixelsException::class);
    $image->open($path);
  }

  /**
   * @param string|null $language  Null without translator
   * @param int         $maxPixels
   *
   * @return FileUploader<object>
   */
  private function uploader(?string $language = null, int $maxPixels = Image::DEFAULT_MAX_PIXELS): FileUploader
  {
    $translator = null;
    if ($language)
    {
      $translator = new Translator($language);
      $translator->addLoader('yaml', new YamlFileLoader());
      $translator->addResource('yaml', \dirname(__DIR__, 3)."/translations/validators.{$language}.yaml", $language, 'validators');
    }

    return new FileUploader($this->createStub(Mapping::class), $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), $this->image($maxPixels), $translator);
  }

  /**
   * @param int $maxPixels
   *
   * @return Image<object>
   */
  private function image(int $maxPixels = Image::DEFAULT_MAX_PIXELS): Image
  {
    return new Image(Imagine::class, new Compression(new CompressionConfiguration([])), $maxPixels);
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

  /**
   * @return FormInterface<mixed>
   */
  private function form(): FormInterface
  {
    return Forms::createFormFactory()->createNamedBuilder('form_austral', FormType::class, null, ['data_class' => null])
      ->add('image', FileType::class, ['mapped' => false])
      ->getForm();
  }

  /**
   * Relative paths of the files under a folder of the root, sorted.
   *
   * @param string $folder
   *
   * @return list<string>
   */
  private function files(string $folder): array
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
}
