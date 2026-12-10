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

namespace Austral\EntityFileBundle\Tests\File\Mapping;

use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Visibility of a field and paths kept under the storage of the field (path traversal).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FieldFileMapping::class)]
final class FieldFileMappingTest extends TestCase
{
  /**
   * @var string
   */
  private string $root;

  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-mapping-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document_entity/document", 0o777, true);
  }

  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  /**
   * @return iterable<string, array{string, string, bool}>
   */
  public static function paths(): iterable
  {
    yield 'file of the folder' => ['/srv/storage/uploads/file.pdf', '/srv/storage/uploads', true];
    yield 'file of a sub folder' => ['/srv/storage/uploads/a/b/file.pdf', '/srv/storage/uploads', true];
    yield 'folder with a slash' => ['/srv/storage/uploads/file.pdf', '/srv/storage/uploads/', true];
    yield 'dots inside the folder' => ['/srv/storage/uploads/a/./../file.pdf', '/srv/storage/uploads', true];
    yield 'the folder itself' => ['/srv/storage/uploads', '/srv/storage/uploads', false];
    yield 'the folder itself with a slash' => ['/srv/storage/uploads/', '/srv/storage/uploads', false];
    yield 'the folder itself with a dot' => ['/srv/storage/uploads/.', '/srv/storage/uploads', false];
    yield 'parent folder' => ['/srv/storage', '/srv/storage/uploads', false];
    yield 'traversal' => ['/srv/storage/uploads/../../etc/passwd', '/srv/storage/uploads', false];
    yield 'traversal to a sibling' => ['/srv/storage/uploads/../private/file.pdf', '/srv/storage/uploads', false];
    yield 'folder name as prefix' => ['/srv/storage/uploads-other/file.pdf', '/srv/storage/uploads', false];
    yield 'relative path' => ['storage/uploads/file.pdf', '/srv/storage/uploads', false];
    yield 'relative folder' => ['/srv/storage/uploads/file.pdf', 'storage/uploads', false];
    yield 'empty path' => ['', '/srv/storage/uploads', false];
    yield 'empty folder' => ['/srv/storage/uploads/file.pdf', '', false];
    yield 'null byte' => ["/srv/storage/uploads/file.pdf\0.png", '/srv/storage/uploads', false];
  }

  #[DataProvider('paths')]
  public function testIsPathInside(string $path, string $directory, bool $inside): void
  {
    self::assertSame($inside, FieldFileMapping::isPathInside($path, $directory));
  }

  public function testASymbolicLinkLeavingTheFolderIsOutside(): void
  {
    $folder = "{$this->root}/uploads/document_entity/document";
    file_put_contents("{$this->root}/secret.txt", 'secret');
    file_put_contents("{$folder}/file.pdf", 'file');
    if (!@symlink("{$this->root}/secret.txt", "{$folder}/link.pdf"))
    {
      self::markTestSkipped('Symbolic links are not supported.');
    }

    self::assertTrue(FieldFileMapping::isPathInside("{$folder}/file.pdf", $folder));
    self::assertFalse(FieldFileMapping::isPathInside("{$folder}/link.pdf", $folder));
  }

  public function testTheVisibilityOfTheField(): void
  {
    self::assertFalse($this->fieldFileMapping(null)->isPrivate(), 'Public until the mapping applies the configuration.');
    self::assertFalse($this->fieldFileMapping(UploadParameters::VISIBILITY_PUBLIC)->isPrivate());
    self::assertTrue($this->fieldFileMapping(UploadParameters::VISIBILITY_PRIVATE)->isPrivate());
  }

  public function testTheFileOfTheField(): void
  {
    $filePath = "{$this->root}/uploads/document_entity/document/contract__UNIQID__abc.pdf";
    file_put_contents($filePath, '%PDF-1.4');
    $object = new DocumentEntity();
    $object->setDocument('contract__UNIQID__abc.pdf');

    self::assertSame($filePath, $this->fieldFileMapping(UploadParameters::VISIBILITY_PRIVATE)->getObjectFilePath($object));
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function valuesWithoutFile(): iterable
  {
    yield 'no value' => [null];
    yield 'empty value' => [''];
    yield 'missing file' => ['missing.pdf'];
    yield 'the folder of the field' => ['.'];
    yield 'a file outside of the folder' => ['../../../secret.txt'];
    yield 'a file of another field' => ['../other/file.pdf'];
  }

  #[DataProvider('valuesWithoutFile')]
  public function testAValueOfTheDatabaseNeverReadsAFileOutsideOfTheFolder(?string $value): void
  {
    file_put_contents("{$this->root}/secret.txt", 'secret');
    mkdir("{$this->root}/uploads/document_entity/other");
    file_put_contents("{$this->root}/uploads/document_entity/other/file.pdf", 'other');
    $object = new DocumentEntity();
    $object->setDocument($value);

    self::assertNull($this->fieldFileMapping(UploadParameters::VISIBILITY_PRIVATE)->getObjectFilePath($object));
  }

  /**
   * @return FieldFileMapping<object>
   */
  private function fieldFileMapping(?string $visibility): FieldFileMapping
  {
    $uploadParameters = new UploadParameters('default_file', false, [], null, null, $visibility);
    $uploadParameters->keyname = 'document';

    return new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/document_entity", "{$this->root}/thumbnail/document_entity"));
  }
}
