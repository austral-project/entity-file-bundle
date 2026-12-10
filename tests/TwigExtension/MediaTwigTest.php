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

namespace Austral\EntityFileBundle\Tests\TwigExtension;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Link\Generator;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Austral\EntityFileBundle\TwigExtension\MediaTwig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The templates never get the disk path of a private file; the informations computed from it stay available.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(MediaTwig::class)]
final class MediaTwigTest extends TestCase
{
  private const string VALUE = 'contract__UNIQID__abc.pdf';

  private const string CONTENT = "%PDF-1.4\n%Austral test\n";

  /**
   * @var string
   */
  private string $root;

  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-twig-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document_entity/document", 0o777, true);
    file_put_contents("{$this->root}/uploads/document_entity/document/".self::VALUE, self::CONTENT);
  }

  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  public function testThePathOfAPublicFile(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PUBLIC);
    $object = $this->object();

    self::assertSame($this->filePath(), $twig->filePath($object, 'document'));
    self::assertSame($this->filePath(), $twig->parameters($object, 'document')['file']['path']['absolute']);
  }

  public function testThePathOfAPrivateFileIsNeverGiven(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PRIVATE);
    $object = $this->object();

    self::assertNull($twig->filePath($object, 'document'));
    $parameters = $twig->parameters($object, 'document');
    self::assertNull($parameters['file']['path']['absolute']);
    self::assertStringNotContainsString($this->root, (string) json_encode($parameters));
  }

  public function testTheInformationsOfAPrivateFileStayAvailable(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PRIVATE);
    $object = $this->object();

    self::assertTrue($twig->fileExist($object, 'document'));
    self::assertSame(\strlen(self::CONTENT), $twig->fileSize($object, 'document'));
    self::assertSame('application/pdf', $twig->fileMimeType($object, 'document'));
    self::assertFalse($twig->isImage($object, 'document'));

    $parameters = $twig->parameters($object, 'document');
    self::assertSame('contract.pdf', $parameters['file']['reelFilename']);
    self::assertSame(\strlen(self::CONTENT), $parameters['infos']['size']);
  }

  public function testAMissingPrivateFile(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PRIVATE);
    $object = $this->object();
    $object->setDocument('missing.pdf');

    self::assertNull($twig->filePath($object, 'document'));
    self::assertFalse($twig->fileExist($object, 'document'));
    self::assertSame(0, $twig->fileSize($object, 'document'));
  }

  private function filePath(): string
  {
    return "{$this->root}/uploads/document_entity/document/".self::VALUE;
  }

  private function object(): DocumentEntity
  {
    $object = new DocumentEntity();
    $object->setId('42');
    $object->setDocument(self::VALUE);

    return $object;
  }

  /**
   * @return MediaTwig<object>
   */
  private function mediaTwig(string $visibility): MediaTwig
  {
    $uploadParameters = new UploadParameters('default_file', visibility: $visibility);
    $uploadParameters->keyname = 'document';
    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/document_entity", "{$this->root}/thumbnail/document_entity"));
    $entityMapping = new EntityMapping(DocumentEntity::class, 'document_entity');
    $entityMapping->addFieldMapping('document', $fieldFileMapping);

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn($fieldFileMapping);

    return new MediaTwig($this->createStub(Generator::class), $mapping);
  }
}
