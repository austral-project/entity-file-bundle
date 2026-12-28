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

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Cropper as CropperAttribute;
use Austral\EntityFileBundle\Attribute\Croppers;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Import\RemoteFileImporter;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\File\Upload\PendingFileRegistry;
use Austral\EntityFileBundle\Listener\DoctrineListener;
use Austral\EntityFileBundle\Tests\Fixtures\Doctrine\JoinedChildPicture;
use Austral\EntityFileBundle\Tests\Fixtures\Doctrine\PictureId;
use Austral\EntityFileBundle\Tests\Fixtures\Doctrine\PictureIdType;
use Austral\EntityFileBundle\Tests\Fixtures\Doctrine\StoredPicture;
use Austral\EntityFileBundle\Tests\Fixtures\Doctrine\TypedIdPicture;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The files replaced, deleted by the form or of a removed entity are deleted after the flush that saves the change; a
 * new file never saved is removed by the reset of the registry (kernel.terminate, console.terminate, kernel.reset).
 * Real entity manager on SQLite in memory, real files in a temporary folder.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(PendingFileRegistry::class)]
#[CoversClass(FileUploader::class)]
#[CoversClass(DoctrineListener::class)]
final class DeferredFileDeletionTest extends TestCase
{
  private const string OLD = 'old__UNIQID__a.png';

  /**
   * @var string
   */
  private string $root;

  /**
   * @var EntityManager
   */
  private EntityManager $entityManager;

  /**
   * @var PendingFileRegistry
   */
  private PendingFileRegistry $pendingFiles;

  /**
   * @var FileUploader<object>
   */
  private FileUploader $uploader;

  /**
   * @var FieldFileMapping<object>
   */
  private FieldFileMapping $fieldFileMapping;

  /**
   * @var Mapping<object>
   */
  private Mapping $mapping;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-deferred-'.bin2hex(random_bytes(6));
    $uploadParameters = new UploadParameters('default_image');
    $uploadParameters->keyname = 'image';
    $croppers = new Croppers();
    $croppers->croppers = ['desktop' => new CropperAttribute('desktop')];
    $this->fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/picture", "{$this->root}/thumbnail/picture"), null, $croppers);
    /** @var EntityMapping<object> $entityMapping */
    $entityMapping = new EntityMapping(StoredPicture::class, 'picture');
    $entityMapping->addFieldMapping('image', $this->fieldFileMapping);
    $this->mapping = $this->createStub(Mapping::class);
    $this->mapping->method('getFieldsMappingByClass')->willReturnCallback(
      static fn (string $class, string $mappingClass): array => class_exists($mappingClass) ? $entityMapping->getFieldsMappingByClass($mappingClass) : []
    );
    $this->mapping->method('getFieldsMappingByFieldname')->willReturnCallback(
      static fn (string $class, string $mappingClass, string $fieldname): mixed => class_exists($mappingClass) ? $entityMapping->getFieldsMappingByFieldname($mappingClass, $fieldname) : null
    );

    $this->pendingFiles = new PendingFileRegistry();
    $image = new Image(Imagine::class, new Compression(new CompressionConfiguration([])));
    $this->uploader = new FileUploader($this->mapping, $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), $image, null, $this->pendingFiles);

    if (!Type::hasType(PictureIdType::NAME))
    {
      Type::addType(PictureIdType::NAME, PictureIdType::class);
    }
    $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2).'/Fixtures/Doctrine'], true);
    $config->enableNativeLazyObjects(true);
    $eventManager = new EventManager();
    $this->entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $eventManager);
    $eventManager->addEventListener([Events::preRemove, Events::onFlush, Events::postFlush], new DoctrineListener($this->mapping, $this->uploader, $this->pendingFiles));
    new SchemaTool($this->entityManager)->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->root);
  }

  /**
   * The former file, its WebP copy, its cropping and its thumbnails stay until the flush, then are deleted; the new
   * file is kept.
   */
  public function testTheFormerFileIsDeletedAfterTheFlush(): void
  {
    $picture = $this->savedPicture();

    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());

    self::assertNotSame(self::OLD, $picture->getImage());
    self::assertFileExists($newFile);
    $this->assertFormerFilesExist();
    self::assertTrue($this->pendingFiles->hasPending());

    $this->entityManager->flush();

    $this->assertFormerFilesAreDeleted();
    self::assertFileExists($newFile);
    self::assertFalse($this->pendingFiles->hasPending());

    // the end of the request removes nothing more
    $this->pendingFiles->reset();
    self::assertFileExists($newFile);
  }

  /**
   * A failed flush (the database refuses a duplicated slug): the former file is kept, the new file is removed by the
   * reset of the registry (end of the request).
   */
  public function testAFailedFlushKeepsTheFormerFileAndRemovesTheNewOne(): void
  {
    $picture = $this->savedPicture();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());
    $newWebp = $this->path(pathinfo($newFile, \PATHINFO_FILENAME).'.webp');
    $newCrop = $this->path(pathinfo($newFile, \PATHINFO_FILENAME).'__CROP__desktop.png');
    file_put_contents($newWebp, 'webp');
    file_put_contents($newCrop, 'crop');
    $this->entityManager->persist(new StoredPicture('2', 'saved'));

    try
    {
      $this->entityManager->flush();
      self::fail('The flush must fail.');
    }
    catch (UniqueConstraintViolationException)
    {
    }

    $this->assertFormerFilesExist();
    self::assertFileExists($newFile);

    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
    self::assertFileDoesNotExist($newFile);
    self::assertFileDoesNotExist($newWebp);
    self::assertFileDoesNotExist($newCrop);
    self::assertFalse($this->pendingFiles->hasPending());
  }

  /**
   * An entity never persisted: its new file is removed by the reset of the registry.
   */
  public function testTheNewFileOfAnEntityNeverSavedIsRemovedByTheReset(): void
  {
    $picture = new StoredPicture('3', 'never-saved');

    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());
    // a flush of other entities does not save it
    $this->entityManager->persist(new StoredPicture('4', 'other'));
    $this->entityManager->flush();
    self::assertFileExists($newFile);

    $this->pendingFiles->reset();

    self::assertFileDoesNotExist($newFile);
  }

  /**
   * A new entity persisted and flushed keeps its new file.
   */
  public function testTheNewFileOfANewEntityIsKeptAfterTheFlush(): void
  {
    $picture = new StoredPicture('5', 'new');
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());

    $this->entityManager->persist($picture);
    $this->entityManager->flush();
    $this->pendingFiles->reset();

    self::assertFileExists($newFile);
  }

  /**
   * A file sent twice before the flush: the first one, never saved, is removed at once; the former file waits for the
   * flush.
   */
  public function testAFileReplacedTwiceBeforeTheFlush(): void
  {
    $picture = $this->savedPicture();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $firstFile = $this->path((string) $picture->getImage());

    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $secondFile = $this->path((string) $picture->getImage());

    self::assertNotSame($firstFile, $secondFile);
    self::assertFileDoesNotExist($firstFile);
    $this->assertFormerFilesExist();

    $this->entityManager->flush();
    $this->pendingFiles->reset();

    $this->assertFormerFilesAreDeleted();
    self::assertFileExists($secondFile);
  }

  /**
   * The deletion asked by the form empties the field at once, and deletes the files after the flush.
   */
  public function testTheDeletionAskedByTheFormWaitsForTheFlush(): void
  {
    $picture = $this->savedPicture();
    $picture->setDeleteFileByFieldname('image', true);

    $this->uploader->uploadFiles($this->createStub(FormInterface::class), $picture);

    self::assertNull($picture->getImage());
    $this->assertFormerFilesExist();

    $this->entityManager->flush();

    $this->assertFormerFilesAreDeleted();
  }

  /**
   * The deletion asked by the form, never saved: the files are kept.
   */
  public function testTheDeletionAskedByTheFormIsForgottenWithoutFlush(): void
  {
    $picture = $this->savedPicture();
    $picture->setDeleteFileByFieldname('image', true);
    $this->uploader->uploadFiles($this->createStub(FormInterface::class), $picture);

    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
  }

  /**
   * The files of a removed entity are deleted after the flush that removes it.
   */
  public function testTheFilesOfARemovedEntityAreDeletedAfterTheFlush(): void
  {
    $picture = $this->savedPicture();

    $this->entityManager->remove($picture);
    $this->assertFormerFilesExist();
    $this->entityManager->flush();

    $this->assertFormerFilesAreDeleted();
    self::assertFalse($this->pendingFiles->hasPending());
  }

  /**
   * A removal that is not flushed keeps the files.
   */
  public function testTheFilesOfAnEntityWhoseRemovalIsNotFlushedAreKept(): void
  {
    $picture = $this->savedPicture();

    $this->entityManager->remove($picture);
    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
  }

  /**
   * A file sent, then the entity removed in the same flush: the former file and the new one are deleted.
   */
  public function testAnEntityRemovedAfterAnUploadLosesBothFiles(): void
  {
    $picture = $this->savedPicture();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());

    $this->entityManager->remove($picture);
    $this->entityManager->flush();

    $this->assertFormerFilesAreDeleted();
    self::assertFileDoesNotExist($newFile);
    self::assertFalse($this->pendingFiles->hasPending());
  }

  /**
   * A file sent, the entity removed, then the flush fails: the removal is not saved, the new file is removed by the
   * reset and the former file is kept.
   */
  public function testAnEntityRemovedAfterAnUploadKeepsItsFormerFileWhenTheFlushFails(): void
  {
    $picture = $this->savedPicture();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());
    $this->entityManager->remove($picture);
    $this->entityManager->persist(new StoredPicture('2', 'saved'));

    try
    {
      $this->entityManager->flush();
      self::fail('The flush must fail.');
    }
    catch (UniqueConstraintViolationException)
    {
    }
    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
    self::assertFileDoesNotExist($newFile);
  }

  /**
   * A flush inside wrapInTransaction() then rolled back: nothing is deleted at the flush; at the reset, the database
   * still points to the former file, which is kept, and not to the new one, which is removed.
   */
  public function testARolledBackTransactionKeepsTheFormerFileAndRemovesTheNewOne(): void
  {
    $picture = $this->savedPicture();
    $newFile = null;
    $message = null;

    try
    {
      $this->entityManager->wrapInTransaction(function () use ($picture, &$newFile): void {
        $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
        $newFile = $this->path((string) $picture->getImage());
        $this->entityManager->flush();
        $this->assertFormerFilesExist();

        throw new \RuntimeException('Rolled back.');
      });
    }
    catch (\RuntimeException $exception)
    {
      $message = $exception->getMessage();
    }
    self::assertSame('Rolled back.', $message, 'The transaction must be rolled back.');
    self::assertIsString($newFile);
    $this->assertFormerFilesExist();

    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
    self::assertFileDoesNotExist($newFile);
    self::assertSame(self::OLD, $this->storedImage('1'));
  }

  /**
   * A flush inside a committed transaction: the former file is deleted at the reset, once the database is read again.
   */
  public function testACommittedTransactionDeletesTheFormerFileAtTheReset(): void
  {
    $picture = $this->savedPicture();

    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
      $this->entityManager->flush();
    });
    $newFile = $this->path((string) $picture->getImage());
    $this->assertFormerFilesExist();

    $this->pendingFiles->reset();

    $this->assertFormerFilesAreDeleted();
    self::assertFileExists($newFile);
    self::assertSame($picture->getImage(), $this->storedImage('1'));
  }

  /**
   * beginTransaction(), flush, rollBack(): the former file is kept, the new one removed.
   */
  public function testBeginTransactionAndRollBack(): void
  {
    $picture = $this->savedPicture();
    $connection = $this->entityManager->getConnection();

    $connection->beginTransaction();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());
    $this->entityManager->flush();
    $this->assertFormerFilesExist();
    $connection->rollBack();
    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
    self::assertFileDoesNotExist($newFile);
  }

  /**
   * A reset while the transaction is still open cannot read the saved value: nothing is deleted.
   */
  public function testNothingIsDeletedWhileTheTransactionIsOpen(): void
  {
    $picture = $this->savedPicture();
    $connection = $this->entityManager->getConnection();

    $connection->beginTransaction();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $newFile = $this->path((string) $picture->getImage());
    $this->entityManager->flush();
    $this->pendingFiles->reset();
    $connection->rollBack();

    $this->assertFormerFilesExist();
    self::assertFileExists($newFile);
  }

  /**
   * An entity removed in a transaction that is rolled back keeps its files; removed in a committed transaction, it
   * loses them at the reset.
   */
  public function testAnEntityRemovedInATransactionKeepsItsFilesWhenItIsRolledBack(): void
  {
    $picture = $this->savedPicture();
    $connection = $this->entityManager->getConnection();

    $connection->beginTransaction();
    $this->entityManager->remove($picture);
    $this->entityManager->flush();
    $this->assertFormerFilesExist();
    $connection->rollBack();
    $this->pendingFiles->reset();

    $this->assertFormerFilesExist();
    self::assertSame(self::OLD, $this->storedImage('1'));
  }

  public function testAnEntityRemovedInACommittedTransactionLosesItsFilesAtTheReset(): void
  {
    $picture = $this->savedPicture();

    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->entityManager->remove($picture);
      $this->entityManager->flush();
    });
    $this->assertFormerFilesExist();

    $this->pendingFiles->reset();

    $this->assertFormerFilesAreDeleted();
    self::assertFalse($this->storedImage('1'));
  }

  /**
   * A value saved in a committed transaction, then replaced and saved again outside of a transaction: the file saved by
   * the transaction is never deleted while the database points to it; old and new1 are deleted, new2 is kept.
   */
  public function testAFileSavedInATransactionThenReplacedAndSavedAgain(): void
  {
    $picture = $this->savedPicture();
    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
      $this->entityManager->flush();
    });
    $first = (string) $picture->getImage();

    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $second = (string) $picture->getImage();
    self::assertSame($first, $this->storedImage('1'));
    self::assertFileExists($this->path($first), 'The database points to it.');

    $this->entityManager->flush();
    self::assertSame($second, $this->storedImage('1'));
    self::assertFileExists($this->path($second));

    $this->pendingFiles->reset();

    $this->assertFormerFilesAreDeleted();
    self::assertFileDoesNotExist($this->path($first));
    self::assertFileExists($this->path($second));
    self::assertFalse($this->pendingFiles->hasPending());
  }

  /**
   * A value saved in a committed transaction, then replaced but never saved: the database still points to new1, which
   * is kept; old is deleted, new2 is removed.
   */
  public function testAFileSavedInATransactionThenReplacedWithoutSave(): void
  {
    $picture = $this->savedPicture();
    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
      $this->entityManager->flush();
    });
    $first = (string) $picture->getImage();

    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $second = (string) $picture->getImage();
    self::assertFileExists($this->path($first));

    $this->pendingFiles->reset();

    self::assertSame($first, $this->storedImage('1'));
    self::assertFileExists($this->path($first));
    self::assertFileDoesNotExist($this->path($second));
    self::assertFileDoesNotExist($this->path(self::OLD));
  }

  /**
   * A value saved in a transaction, then replaced inside a second transaction that is rolled back: new1 is kept, new2
   * removed.
   */
  public function testAFileSavedInATransactionThenReplacedInARolledBackTransaction(): void
  {
    $picture = $this->savedPicture();
    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
      $this->entityManager->flush();
    });
    $first = (string) $picture->getImage();
    $connection = $this->entityManager->getConnection();

    $connection->beginTransaction();
    $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
    $second = (string) $picture->getImage();
    $this->entityManager->flush();
    $connection->rollBack();
    $this->pendingFiles->reset();

    self::assertSame($first, $this->storedImage('1'));
    self::assertFileExists($this->path($first));
    self::assertFileDoesNotExist($this->path($second));
    self::assertFileDoesNotExist($this->path(self::OLD));
  }

  /**
   * An identifier object converted by its Doctrine type (as an Uuid with the type "uuid"): the row is read again with
   * this type.
   */
  public function testAnIdentifierObjectIsReadAgainWithItsType(): void
  {
    $picture = new TypedIdPicture(new PictureId('1'));
    $this->save($picture);

    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->uploader->uploadFile($this->fieldFileMapping, $picture, $this->uploadedFile());
      $this->entityManager->flush();
    });
    $newFile = $this->path((string) $picture->getImage());
    $this->pendingFiles->reset();

    $this->assertFormerFilesAreDeleted();
    self::assertFileExists($newFile);
    self::assertSame($picture->getImage(), $this->entityManager->getConnection()->fetchOne('SELECT image FROM typed_id_picture WHERE picture_id = ?', ['id-1']));
  }

  /**
   * JOINED inheritance: the row of a removed entity is looked for in the root table.
   */
  public function testAJoinedEntityRemovedInATransaction(): void
  {
    $picture = new JoinedChildPicture('1');
    $this->save($picture);
    $connection = $this->entityManager->getConnection();

    $connection->beginTransaction();
    $this->entityManager->remove($picture);
    $this->entityManager->flush();
    $connection->rollBack();
    $this->pendingFiles->reset();
    $this->assertFormerFilesExist();

    $picture = $this->entityManager->find(JoinedChildPicture::class, '1');
    self::assertInstanceOf(JoinedChildPicture::class, $picture);
    $this->entityManager->wrapInTransaction(function () use ($picture): void {
      $this->entityManager->remove($picture);
      $this->entityManager->flush();
    });
    $this->pendingFiles->reset();

    $this->assertFormerFilesAreDeleted();
    self::assertFalse($connection->fetchOne("SELECT id FROM joined_picture WHERE id = '1'"));
  }

  /**
   * RemoteFileImporter goes through FileUploader::uploadFile(): the former file is deleted after the flush.
   */
  public function testTheRemoteImportDeletesTheFormerFileAfterTheFlush(): void
  {
    $picture = $this->savedPicture();
    $client = new MockHttpClient([new MockResponse(self::png(), ['response_headers' => ['content-type' => 'image/png']])]);
    $importer = new RemoteFileImporter($this->mapping, $this->uploader, '10M', 10.0, $client);

    $value = $importer->import($picture, 'image', 'https://93.184.215.14/photo.png');

    self::assertSame($value, $picture->getImage());
    $this->assertFormerFilesExist();

    $this->entityManager->flush();

    $this->assertFormerFilesAreDeleted();
    self::assertFileExists($this->path($value));
  }

  /**
   * A saved entity with its file, WebP copy, cropping and thumbnails.
   *
   * @return StoredPicture
   */
  private function savedPicture(): StoredPicture
  {
    $picture = new StoredPicture('1', 'saved');
    $this->save($picture);

    return $picture;
  }

  /**
   * Saves an entity of id "1" with its file, WebP copy, cropping and thumbnails.
   *
   * @param FileInterface<object> $picture
   *
   * @return void
   */
  private function save(FileInterface $picture): void
  {
    $this->fieldFileMapping->setObjectValue($picture, null, self::OLD);
    $this->entityManager->persist($picture);
    $this->entityManager->flush();
    $directory = "{$this->root}/uploads/picture/image";
    if (!is_dir($directory))
    {
      mkdir($directory, 0o777, true);
    }
    file_put_contents($this->path(self::OLD), self::png());
    file_put_contents($this->path('old__UNIQID__a.webp'), 'webp');
    file_put_contents($this->path('old__UNIQID__a__CROP__desktop.png'), 'crop');
    mkdir("{$this->root}/thumbnail/picture/1/image/small", 0o777, true);
    file_put_contents("{$this->root}/thumbnail/picture/1/image/small/thumbnail.png", 'thumbnail');
  }

  /**
   * Value of the column "image" read in the database, false without row.
   *
   * @param string $id
   *
   * @return mixed
   */
  private function storedImage(string $id): mixed
  {
    return $this->entityManager->getConnection()->fetchOne('SELECT image FROM stored_picture WHERE id = ?', [$id]);
  }

  private function assertFormerFilesExist(): void
  {
    self::assertFileExists($this->path(self::OLD));
    self::assertFileExists($this->path('old__UNIQID__a.webp'));
    self::assertFileExists($this->path('old__UNIQID__a__CROP__desktop.png'));
    self::assertFileExists("{$this->root}/thumbnail/picture/1/image/small/thumbnail.png");
  }

  private function assertFormerFilesAreDeleted(): void
  {
    self::assertFileDoesNotExist($this->path(self::OLD));
    self::assertFileDoesNotExist($this->path('old__UNIQID__a.webp'));
    self::assertFileDoesNotExist($this->path('old__UNIQID__a__CROP__desktop.png'));
    self::assertDirectoryDoesNotExist("{$this->root}/thumbnail/picture/1/image");
  }

  /**
   * @param string $filename
   *
   * @return string
   */
  private function path(string $filename): string
  {
    return "{$this->root}/uploads/picture/image/{$filename}";
  }

  /**
   * @return UploadedFile
   */
  private function uploadedFile(): UploadedFile
  {
    if (!is_dir($this->root))
    {
      mkdir($this->root, 0o777, true);
    }
    $source = tempnam($this->root, 'source-');
    self::assertIsString($source);
    file_put_contents($source, self::png());

    return new UploadedFile($source, 'photo.png', 'image/png', \UPLOAD_ERR_OK, true);
  }

  /**
   * @return string
   */
  private static function png(): string
  {
    ob_start();
    imagepng(imagecreatetruecolor(12, 10));

    return (string) ob_get_clean();
  }
}
