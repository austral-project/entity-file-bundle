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

use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\File\Upload\PendingFileRegistry;
use Austral\EntityFileBundle\Tests\File\TranslatedFilesTestCase;
use Austral\EntityFileBundle\Tests\Fixtures\PageTranslate;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Translated field: the value is stored by the current translation, which is the object whose save is awaited; a file
 * used by another translation is never deleted.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(PendingFileRegistry::class)]
#[CoversClass(FileUploader::class)]
#[RequiresPhpExtension('gd')]
final class DeferredTranslatedFilesTest extends TranslatedFilesTestCase
{
  /**
   * The former file of the language is deleted after the flush that saves its translation, not before, and not after a
   * flush that does not save it.
   */
  public function testTheFormerFileOfTheLanguageIsDeletedAfterTheSaveOfItsTranslation(): void
  {
    $pendingFiles = new PendingFileRegistry();
    $this->page->setCurrentLanguage('fr');

    $this->uploaderWithRegistry($pendingFiles)->uploadFile($this->fieldFileMapping('image'), $this->page, $this->uploadedFile());

    self::assertContains('image/photo__UNIQID__fr.png', $this->files('uploads/page'));
    $pendingFiles->flushed($this->entityManager($this->translate('en')));
    self::assertContains('image/photo__UNIQID__fr.png', $this->files('uploads/page'), 'The French translation is not saved by this flush.');

    $pendingFiles->flushed($this->entityManager($this->translate('fr')));

    self::assertNotContains('image/photo__UNIQID__fr.png', $this->files('uploads/page'));
    self::assertContains('image/photo__UNIQID__en.png', $this->files('uploads/page'));
    self::assertContains('image/'.$this->translate('fr')->getImage(), $this->files('uploads/page'));
    self::assertFalse($pendingFiles->hasPending());
  }

  /**
   * Files shared by two languages (data of the 3.1): the file replaced in one language is kept, the other one uses it.
   */
  public function testAFileUsedByAnotherTranslationIsNotDeleted(): void
  {
    $pendingFiles = new PendingFileRegistry();
    $this->translate('en')->setImage('photo__UNIQID__fr.png');
    $this->page->setCurrentLanguage('fr');

    $this->uploaderWithRegistry($pendingFiles)->uploadFile($this->fieldFileMapping('image'), $this->page, $this->uploadedFile());
    $pendingFiles->flushed($this->entityManager($this->translate('fr')));

    self::assertContains('image/photo__UNIQID__fr.png', $this->files('uploads/page'));
    self::assertSame('photo__UNIQID__fr.png', $this->translate('en')->getImage());
    self::assertFalse($pendingFiles->hasPending());
  }

  /**
   * @param PendingFileRegistry $pendingFiles
   *
   * @return FileUploader<object>
   */
  private function uploaderWithRegistry(PendingFileRegistry $pendingFiles): FileUploader
  {
    return new FileUploader($this->mapping, $this->cropper(), $this->createStub(CropperConfiguration::class), $this->image(), null, $pendingFiles);
  }

  /**
   * Entity manager after a flush that saved one translation: the values of the translations are the saved ones.
   *
   * @param PageTranslate $saved
   *
   * @return EntityManagerInterface
   */
  private function entityManager(PageTranslate $saved): EntityManagerInterface
  {
    $unitOfWork = $this->createStub(UnitOfWork::class);
    $unitOfWork->method('isInIdentityMap')->willReturnCallback(static fn (object $object): bool => $object === $saved);
    $unitOfWork->method('getOriginalEntityData')->willReturnCallback(static fn (object $object): array => $object instanceof PageTranslate ? ['image' => $object->getImage()] : []);
    $metadata = $this->createStub(ClassMetadata::class);
    $metadata->method('hasField')->willReturn(true);
    $entityManager = $this->createStub(EntityManagerInterface::class);
    $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
    $entityManager->method('getClassMetadata')->willReturn($metadata);

    return $entityManager;
  }

  /**
   * @return UploadedFile
   */
  private function uploadedFile(): UploadedFile
  {
    imagepng(imagecreatetruecolor(9, 9), "{$this->root}/new.png");

    return new UploadedFile("{$this->root}/new.png", 'new.png', test: true);
  }
}
