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
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\FileEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FileUploaderTest extends TestCase
{
  /**
   * @return iterable<string, array{string|null, string}>
   */
  public static function requiredMessages(): iterable
  {
    yield 'without translator' => [null, 'This file is required.'];
    yield 'en' => ['en', 'This file is required.'];
    yield 'fr' => ['fr', 'Ce fichier est obligatoire.'];
  }

  /**
   * The error is shown as it is: a sentence in the language of the visitor, in English without translator.
   *
   * @param string|null $language Null without translator
   * @param string      $message
   *
   * @return void
   */
  #[DataProvider('requiredMessages')]
  public function testRequiredFileMissing(?string $language, string $message): void
  {
    $form = $this->form(withImage: true);

    self::assertFalse($this->uploader($language ? $this->translator($language) : null)->validateRequiredFiles($form, new FileEntity()));
    self::assertCount(1, $form->get('image')->getErrors());
    self::assertSame($message, $form->get('image')->getErrors()[0]->getMessage());
  }

  /**
   * A required file whose field is not in the form (not visible for the user) is not checked by this form.
   */
  public function testRequiredFileNotInTheForm(): void
  {
    self::assertTrue($this->uploader()->validateRequiredFiles($this->form(withImage: false), new FileEntity()));
  }

  /**
   * A translator with the messages of the bundle.
   *
   * @param string $language
   *
   * @return TranslatorInterface
   */
  private function translator(string $language): TranslatorInterface
  {
    $translator = new Translator($language);
    $translator->addLoader('yaml', new YamlFileLoader());
    $translator->addResource('yaml', \dirname(__DIR__, 3)."/translations/validators.{$language}.yaml", $language, 'validators');

    return $translator;
  }

  /**
   * @param TranslatorInterface|null $translator
   *
   * @return FileUploader<object>
   */
  private function uploader(?TranslatorInterface $translator = null): FileUploader
  {
    $fieldMapping = new FieldFileMapping(new UploadParameters('image', true), new Path());
    $fieldMapping->setFieldname('image');
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByClass')->willReturn([$fieldMapping]);

    return new FileUploader($mapping, $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), $this->createStub(Image::class), $translator);
  }

  /**
   * @param bool $withImage
   *
   * @return FormInterface<mixed>
   */
  private function form(bool $withImage): FormInterface
  {
    $builder = Forms::createFormFactory()->createNamedBuilder('form_austral', FormType::class, null, ['data_class' => null]);
    if ($withImage)
    {
      $builder->add('image', FileType::class, ['mapped' => false]);
    }

    return $builder->getForm();
  }
}
