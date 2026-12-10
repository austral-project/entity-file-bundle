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

namespace Austral\EntityFileBundle\Tests\File\Download;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Download\FileDownloader;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The file found by init() is forgotten by reset() (kernel.reset, between two requests of a worker) and by the
 * next init().
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FileDownloader::class)]
final class FileDownloaderTest extends TestCase
{
  /**
   * @var string
   */
  private string $root;

  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-downloader-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document_entity/document", 0o777, true);
    file_put_contents("{$this->root}/uploads/document_entity/document/contract__UNIQID__abc.pdf", '%PDF-1.4');
  }

  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  public function testItIsResettable(): void
  {
    self::assertInstanceOf(ResetInterface::class, new FileDownloader($this->mapping()));
  }

  public function testInitFindsTheFileAndResetForgetsIt(): void
  {
    $object = new DocumentEntity();
    $object->setId('42');
    $object->setDocument('contract__UNIQID__abc.pdf');
    $fileDownloader = new FileDownloader($this->mapping($object));

    $fileDownloader->init(DocumentEntity::class, 'document', '42');
    self::assertSame($object, $fileDownloader->getObject());
    self::assertInstanceOf(FieldFileMapping::class, $fileDownloader->getFieldFileMapping());
    self::assertSame("{$this->root}/uploads/document_entity/document/contract__UNIQID__abc.pdf", $fileDownloader->getObjectFilePath());
    self::assertSame('contract.pdf', $fileDownloader->getName());
    self::assertSame(8, $fileDownloader->getSize());

    $fileDownloader->reset();
    self::assertNull($fileDownloader->getObject());
    self::assertNull($fileDownloader->getFieldFileMapping());
    self::assertNull($fileDownloader->getObjectFilePath());
    self::assertNull($fileDownloader->getName());
    self::assertSame('default', $fileDownloader->getName('default'));
    self::assertFalse($fileDownloader->getSize());
  }

  public function testInitForgetsThePreviousFile(): void
  {
    $object = new DocumentEntity();
    $object->setId('42');
    $object->setDocument('contract__UNIQID__abc.pdf');
    $fileDownloader = new FileDownloader($this->mapping($object, null));
    $fileDownloader->init(DocumentEntity::class, 'document', '42');
    self::assertSame($object, $fileDownloader->getObject());

    $fileDownloader->init(DocumentEntity::class, 'document', '43');

    self::assertNull($fileDownloader->getObject(), 'The entity 43 does not exist.');
    self::assertNull($fileDownloader->getFieldFileMapping());
    self::assertNull($fileDownloader->getObjectFilePath());
    self::assertNull($fileDownloader->getName());
  }

  /**
   * Mapping whose getObject() returns the objects given, one by call.
   *
   * @return Mapping<object>
   */
  private function mapping(?DocumentEntity ...$objects): Mapping
  {
    $uploadParameters = new UploadParameters('default_file', visibility: UploadParameters::VISIBILITY_PRIVATE);
    $uploadParameters->keyname = 'document';
    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/document_entity", "{$this->root}/thumbnail/document_entity"));
    $entityMapping = new EntityMapping(DocumentEntity::class, 'document_entity');
    $entityMapping->addFieldMapping('document', $fieldFileMapping);

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getObject')->willReturnOnConsecutiveCalls(...array_values($objects));
    $mapping->method('getFieldsMappingByFieldname')->willReturn($fieldFileMapping);

    return $mapping;
  }
}
