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

namespace Austral\EntityFileBundle\Tests\Listener;

use Austral\Contracts\Entity\EntityInterface;
use Austral\EntityBundle\EntityManager\EntityManager;
use Austral\EntityBundle\Event\EntityManagerEvent;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Listener\DoctrineListener;
use Austral\EntityFileBundle\Listener\EntityManagerListener;
use Austral\EntityFileBundle\Tests\File\TranslatedFilesTestCase;
use Austral\EntityFileBundle\Tests\Fixtures\PageTranslate;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Files of a translated entity when a language or the entity is removed, and when they are duplicated.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(DoctrineListener::class)]
#[CoversClass(EntityManagerListener::class)]
#[CoversClass(FileUploader::class)]
#[RequiresPhpExtension('gd')]
final class TranslatedFilesTest extends TranslatedFilesTestCase
{
  /**
   * @param class-string<PageTranslate> $translateClass
   *
   * @return void
   */
  #[DataProvider('translateClasses')]
  public function testARemovedLanguageLosesItsOwnFilesOnly(string $translateClass): void
  {
    $this->page = $this->createPage($translateClass);
    $this->createCroppingsAndThumbnails();
    $this->page->setCurrentLanguage('fr');

    $this->remove($this->translate('en'));

    self::assertSame(['banner/banner__UNIQID__a.png', 'image/photo__UNIQID__fr.png', 'image/photo__UNIQID__fr__CROP__desktop.png'], $this->files('uploads/page'));
    self::assertSame(['42/banner/photo.png', '42@fr/image/photo.png', '43@en/image/photo.png'], $this->files('thumbnail/page'), 'The former folder without language is removed too.');
    self::assertSame('photo__UNIQID__fr.png', $this->translate('fr')->getImage());
    self::assertSame('banner__UNIQID__a.png', $this->page->getBanner());
  }

  /**
   * Files shared by two languages: data of the 3.1.
   *
   * @return void
   */
  public function testAFileUsedByAnotherLanguageIsKeptUntilTheLastOneIsRemoved(): void
  {
    $this->translate('en')->setImage('photo__UNIQID__fr.png');

    $this->remove($this->translate('en'));
    self::assertContains('image/photo__UNIQID__fr.png', $this->files('uploads/page'));

    $this->remove($this->translate('fr'));
    self::assertNotContains('image/photo__UNIQID__fr.png', $this->files('uploads/page'));
  }

  /**
   * Entities removed by Doctrine, in the order of their events.
   *
   * @return iterable<string, array{list<string>, string|null}>
   */
  public static function removals(): iterable
  {
    yield 'entity first' => [['page', 'fr', 'en'], 'fr'];
    yield 'translations first' => [['fr', 'en', 'page'], 'en'];
    yield 'entity only, no current language' => [['page'], null];
    yield 'entity only, language without translation' => [['page'], 'de'];
  }

  /**
   * @param list<string> $removed
   * @param string|null  $language
   *
   * @return void
   */
  #[DataProvider('removals')]
  public function testARemovedEntityLosesTheFilesOfEveryLanguage(array $removed, ?string $language): void
  {
    $this->createCroppingsAndThumbnails();
    $this->page->setCurrentLanguage($language);

    foreach ($removed as $entity)
    {
      $this->remove('page' === $entity ? $this->page : $this->translate($entity));
    }

    self::assertSame([], $this->files('uploads/page'));
    self::assertSame(['43@en/image/photo.png'], $this->files('thumbnail/page'), 'Another entity.');
  }

  /**
   * @return iterable<string, array{class-string<PageTranslate>, string|null}>
   */
  public static function duplications(): iterable
  {
    foreach (self::translateClasses() as $name => [$translateClass])
    {
      foreach (['fr', 'en', 'de', null] as $language)
      {
        yield $name.', current language '.($language ?? 'none') => [$translateClass, $language];
      }
    }
  }

  /**
   * @param class-string<PageTranslate> $translateClass
   * @param string|null                 $language
   *
   * @return void
   */
  #[DataProvider('duplications')]
  public function testADuplicatedEntityHasItsOwnFileInEveryLanguage(string $translateClass, ?string $language): void
  {
    $this->page = $this->createPage($translateClass);
    $this->page->setCurrentLanguage($language);
    $originals = $this->files('uploads/page');
    $contents = $this->contents($originals);

    $events = [];
    $copy = clone $this->page;
    $copy->setId('43');
    $copy->removeAllTranslates();
    foreach ($this->page->getTranslates() as $translate)
    {
      $translateCopy = clone $translate;
      $events[] = $this->duplicate($translate, $translateCopy);
      $copy->addTranslateByLanguage($translateCopy);
    }
    $events[] = $this->duplicate($this->page, $copy);
    $this->copyFiles($events);

    self::assertCount(6, $this->files('uploads/page'), 'Each file is copied once.');
    self::assertSame([$contents, 'banner__UNIQID__a.png', 'photo__UNIQID__fr.png', 'photo__UNIQID__en.png'], [$this->contents($originals), $this->page->getBanner(), $this->translate('fr')->getImage(), $this->translate('en')->getImage()], 'The original does not change.');
    $this->assertCopy('banner', $copy->getBanner(), self::BANNER_WIDTH, $originals);
    foreach (['fr' => self::FR_WIDTH, 'en' => self::EN_WIDTH] as $translateLanguage => $width)
    {
      $translate = $copy->getTranslateByLanguage($translateLanguage);
      self::assertInstanceOf(PageTranslate::class, $translate);
      $this->assertCopy('image', $translate->getImage(), $width, $originals);
    }
  }

  /**
   * The administration adds a language with a copy of the reference translation.
   *
   * @param class-string<PageTranslate> $translateClass
   *
   * @return void
   */
  #[DataProvider('translateClasses')]
  public function testADuplicatedTranslationCopiesItsOwnFilesOnly(string $translateClass): void
  {
    $this->page = $this->createPage($translateClass);
    $this->page->setCurrentLanguage('de');
    $originals = $this->files('uploads/page');
    $contents = $this->contents($originals);

    $copy = clone $this->translate('fr');
    $event = $this->duplicate($this->translate('fr'), $copy);
    $copy->setLanguage('de');
    $copy->setIsReferent(false);
    $this->page->addTranslateByLanguage($copy);
    $this->copyFiles([$event]);

    self::assertCount(4, $this->files('uploads/page'));
    self::assertSame($contents, $this->contents($originals));
    self::assertSame(['banner__UNIQID__a.png', 'photo__UNIQID__fr.png'], [$this->page->getBanner(), $this->translate('fr')->getImage()]);
    $this->assertCopy('image', $copy->getImage(), self::FR_WIDTH, $originals);
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function languagesWithoutTranslation(): iterable
  {
    yield 'language without translation' => ['de'];
    yield 'no language' => [null];
  }

  /**
   * Refused before the file is moved: no file without owner stays in the folder.
   *
   * @param string|null $language
   *
   * @return void
   */
  #[DataProvider('languagesWithoutTranslation')]
  public function testAnUploadInALanguageWithoutTranslationIsRefused(?string $language): void
  {
    $this->page->setCurrentLanguage($language);
    $originals = $this->files('uploads/page');
    $uploadedFile = $this->uploadedFile();

    try
    {
      $this->uploader()->uploadFile($this->fieldFileMapping('image'), $this->page, $uploadedFile);
      self::fail('A LogicException was expected.');
    }
    catch (\LogicException $exception)
    {
      self::assertStringContainsString('The file of the field "image"', $exception->getMessage());
    }
    self::assertSame($originals, $this->files('uploads/page'));
    self::assertFileExists($uploadedFile->getPathname());

    $this->uploader()->uploadFile($this->fieldFileMapping('banner'), $this->page, $uploadedFile);
    self::assertStringStartsWith('new__UNIQID__', (string) $this->page->getBanner(), 'A field of the entity has no language.');
  }

  /**
   * @return void
   */
  public function testTheFirstUploadCreatesTheFirstTranslation(): void
  {
    $this->page->removeAllTranslates();
    $this->page->setCurrentLanguage('fr');

    $this->uploader()->uploadFile($this->fieldFileMapping('image'), $this->page, $this->uploadedFile());

    self::assertFileExists("{$this->root}/uploads/page/image/{$this->translate('fr')->getImage()}");
  }

  /**
   * @return UploadedFile
   */
  private function uploadedFile(): UploadedFile
  {
    imagepng(imagecreatetruecolor(9, 9), "{$this->root}/new.png");

    return new UploadedFile("{$this->root}/new.png", 'new.png', test: true);
  }

  /**
   * @param string       $fieldname
   * @param string|null  $filename
   * @param int          $width
   * @param list<string> $originals
   *
   * @return void
   */
  private function assertCopy(string $fieldname, ?string $filename, int $width, array $originals): void
  {
    self::assertNotNull($filename);
    self::assertNotContains("{$fieldname}/{$filename}", $originals);
    $size = getimagesize("{$this->root}/uploads/page/{$fieldname}/{$filename}");
    self::assertIsArray($size);
    self::assertSame($width, $size[0], 'The copy is the picture of its language.');
  }

  /**
   * @param list<string> $files
   *
   * @return array<string, string|false>
   */
  private function contents(array $files): array
  {
    $contents = [];
    foreach ($files as $file)
    {
      $contents[$file] = md5_file("{$this->root}/uploads/page/{$file}");
    }

    return $contents;
  }

  /**
   * A cropping by translated file, thumbnails with and without language, and those of the entity "43".
   *
   * @return void
   */
  private function createCroppingsAndThumbnails(): void
  {
    foreach (['fr', 'en'] as $language)
    {
      $this->createPicture('image', "photo__UNIQID__{$language}__CROP__desktop.png", 5);
    }
    foreach (['42/banner', '42/image', '42@fr/image', '42@en/image', '43@en/image'] as $folder)
    {
      mkdir("{$this->root}/thumbnail/page/{$folder}", 0o777, true);
      touch("{$this->root}/thumbnail/page/{$folder}/photo.png");
    }
  }

  /**
   * @param EntityInterface<object> $object
   *
   * @return void
   */
  private function remove(EntityInterface $object): void
  {
    new DoctrineListener($this->mapping, $this->uploader())->preRemove(new PreRemoveEventArgs($object, $this->createStub(EntityManagerInterface::class)));
  }

  /**
   * First step of a duplication: the new names.
   *
   * @param EntityInterface<object> $source
   * @param EntityInterface<object> $copy
   *
   * @return EntityManagerEvent<object>
   */
  private function duplicate(EntityInterface $source, EntityInterface $copy): EntityManagerEvent
  {
    $event = new EntityManagerEvent('duplicate', $this->createStub(EntityManager::class), $copy);
    $event->setSourceObject($source);
    new EntityManagerListener($this->mapping, $this->uploader())->duplicate($event);

    return $event;
  }

  /**
   * Second step of a duplication, at the flush: the files.
   *
   * @param list<EntityManagerEvent<object>> $events
   *
   * @return void
   */
  private function copyFiles(array $events): void
  {
    $listener = new EntityManagerListener($this->mapping, $this->uploader());
    foreach ($events as $event)
    {
      $listener->copyFile($event);
    }
  }
}
