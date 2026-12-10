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

namespace Austral\EntityFileBundle\Tests\Command;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Command\VisibilityCommand;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * austral:entity-file:visibility moves the originals, croppings and thumbnails of a field to the storage of its
 * visibility, with real files in a temporary folder.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(VisibilityCommand::class)]
final class VisibilityCommandTest extends TestCase
{
  /**
   * Files of the field "document" of the entity 42, relative to the public or private folder.
   */
  private const array FILES = [
    'uploads/document_entity/document/contract__UNIQID__abc.pdf',
    'uploads/document_entity/document/photo__UNIQID__abc.png',
    'uploads/document_entity/document/photo__UNIQID__abc__CROP__desktop.png',
    'thumbnail/document_entity/42/document/original/resize-ratio/x/photo.png',
    'thumbnail/document_entity/42/document/desktop/resize-ratio/300x200/photo.png',
  ];

  /**
   * Files of another field of the same entity, never moved.
   */
  private const array OTHER_FIELD_FILES = [
    'uploads/document_entity/other/logo.png',
    'thumbnail/document_entity/42/other/original/resize-ratio/x/logo.png',
  ];

  /**
   * @var string
   */
  private string $root;

  /**
   * Width of the terminal before the test.
   *
   * @var string|false
   */
  private string|false $columns = false;

  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-visibility-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/public", 0o777, true);
    mkdir("{$this->root}/storage", 0o777, true);
    // the messages are not wrapped by the console
    $this->columns = getenv('COLUMNS');
    putenv('COLUMNS=200');
  }

  protected function tearDown(): void
  {
    putenv(false === $this->columns ? 'COLUMNS' : "COLUMNS={$this->columns}");
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  public function testThePublicFilesOfAPrivateFieldAreMovedToThePrivateFolder(): void
  {
    $this->createFiles('public', [...self::FILES, ...self::OTHER_FIELD_FILES]);
    $tester = $this->tester('private');

    $status = $tester->execute([]);

    self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
    foreach (self::FILES as $file)
    {
      self::assertFileDoesNotExist("{$this->root}/public/{$file}");
      self::assertFileExists("{$this->root}/storage/{$file}");
      self::assertSame($file, file_get_contents("{$this->root}/storage/{$file}"), 'The content is kept.');
    }
    foreach (self::OTHER_FIELD_FILES as $file)
    {
      self::assertFileExists("{$this->root}/public/{$file}", 'The files of another field are not moved.');
    }
    self::assertStringContainsString('5 file(s) moved.', $tester->getDisplay());
  }

  public function testThePrivateFilesOfAPublicFieldAreMovedToThePublicFolder(): void
  {
    $this->createFiles('storage', self::FILES);
    $tester = $this->tester('public');

    $status = $tester->execute(['entity' => 'document_entity', 'field' => 'document']);

    self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
    foreach (self::FILES as $file)
    {
      self::assertFileDoesNotExist("{$this->root}/storage/{$file}");
      self::assertFileExists("{$this->root}/public/{$file}");
    }
  }

  public function testTheEntityCanBeGivenByItsClass(): void
  {
    $this->createFiles('public', self::FILES);
    $tester = $this->tester('private');

    $status = $tester->execute(['entity' => DocumentEntity::class]);

    self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
    self::assertFileExists("{$this->root}/storage/".self::FILES[0]);
  }

  public function testDryRunMovesNothing(): void
  {
    $this->createFiles('public', self::FILES);
    $tester = $this->tester('private');

    $status = $tester->execute(['--dry-run' => true]);

    self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
    foreach (self::FILES as $file)
    {
      self::assertFileExists("{$this->root}/public/{$file}");
      self::assertFileDoesNotExist("{$this->root}/storage/{$file}");
    }
    self::assertStringContainsString('5 file(s) to move.', $tester->getDisplay());
  }

  public function testNothingToMove(): void
  {
    $this->createFiles('storage', self::FILES);
    $tester = $this->tester('private');

    $status = $tester->execute([]);

    self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
    self::assertStringContainsString('0 file(s) moved.', $tester->getDisplay());
    foreach (self::FILES as $file)
    {
      self::assertFileExists("{$this->root}/storage/{$file}");
    }
  }

  public function testAFileAlreadyInTheTargetIsKeptAndTheCommandFails(): void
  {
    $this->createFiles('public', self::FILES);
    $conflict = self::FILES[0];
    mkdir(\dirname("{$this->root}/storage/{$conflict}"), 0o777, true);
    file_put_contents("{$this->root}/storage/{$conflict}", 'already in the private folder');
    $tester = $this->tester('private');

    $status = $tester->execute([]);

    self::assertSame(Command::FAILURE, $status);
    self::assertSame('already in the private folder', file_get_contents("{$this->root}/storage/{$conflict}"), 'The file of the target is not replaced.');
    self::assertFileExists("{$this->root}/public/{$conflict}", 'The source is kept to be compared.');
    foreach (\array_slice(self::FILES, 1) as $file)
    {
      self::assertFileExists("{$this->root}/storage/{$file}", 'The other files are moved.');
      self::assertFileDoesNotExist("{$this->root}/public/{$file}");
    }
    $display = self::display($tester);
    self::assertStringContainsString(self::compact('already present in the target storage'), $display);
    self::assertStringContainsString(self::compact('the source file stays publicly exposed'), $display);
    self::assertStringContainsString(self::compact('Files kept in the opposite storage:'), $display);
    self::assertStringContainsString(self::compact("- {$this->root}/public/{$conflict}"), $display, 'The final list of the files kept.');
  }

  public function testAConflictFromThePrivateStorageIsNotPubliclyExposed(): void
  {
    $this->createFiles('storage', [self::FILES[0]]);
    $this->createFiles('public', [self::FILES[0]]);
    $tester = $this->tester('public');

    $status = $tester->execute([]);

    self::assertSame(Command::FAILURE, $status);
    $display = self::display($tester);
    self::assertStringContainsString(self::compact('Files kept in the opposite storage:'), $display);
    self::assertStringContainsString(self::compact("- {$this->root}/storage/".self::FILES[0]), $display);
    self::assertStringNotContainsString(self::compact('the source file stays publicly exposed'), $display);
  }

  public function testAConflictFailsInDryRunToo(): void
  {
    $this->createFiles('public', self::FILES);
    $this->createFiles('storage', [self::FILES[0]]);
    $tester = $this->tester('private');

    $status = $tester->execute(['--dry-run' => true]);

    self::assertSame(Command::FAILURE, $status);
    self::assertFileExists("{$this->root}/public/".self::FILES[1], 'Nothing is moved.');
    self::assertFileDoesNotExist("{$this->root}/storage/".self::FILES[1]);
  }

  public function testAFieldWithAPathAttributeIsNotMoved(): void
  {
    $this->createFiles('public', self::FILES);
    $tester = $this->tester('private', '/srv/invoices/document_entity');

    $status = $tester->execute([]);

    self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
    self::assertStringContainsString(self::compact('#[Path] attribute, not moved'), self::display($tester));
    foreach (self::FILES as $file)
    {
      self::assertFileExists("{$this->root}/public/{$file}");
    }
  }

  public function testAnUnknownEntityFails(): void
  {
    $tester = $this->tester('private');

    self::assertSame(Command::FAILURE, $tester->execute(['entity' => 'unknown']));
    self::assertStringContainsString(self::compact('The entity "unknown" is not mapped.'), self::display($tester));
  }

  public function testAnUnknownFieldFails(): void
  {
    $this->createFiles('public', self::FILES);
    $tester = $this->tester('private');

    self::assertSame(Command::FAILURE, $tester->execute(['entity' => 'document_entity', 'field' => 'unknown']));
    self::assertStringContainsString(self::compact('The field "unknown" is not a file field of the entity "document_entity".'), self::display($tester));
    self::assertFileExists("{$this->root}/public/".self::FILES[0], 'Nothing is moved.');
  }

  /**
   * Output of the command without spaces, line breaks and block prefixes: the long messages are wrapped.
   */
  private static function display(CommandTester $tester): string
  {
    return self::compact($tester->getDisplay());
  }

  /**
   * A text without spaces, line breaks and "!" (prefix of the caution blocks).
   */
  private static function compact(string $text): string
  {
    return (string) preg_replace('/[\s!]+/', '', $text);
  }

  /**
   * Creates files whose content is their relative path.
   *
   * @param string       $storage public or storage
   * @param list<string> $files
   */
  private function createFiles(string $storage, array $files): void
  {
    foreach ($files as $file)
    {
      $path = "{$this->root}/{$storage}/{$file}";
      if (!is_dir(\dirname($path)))
      {
        mkdir(\dirname($path), 0o777, true);
      }
      file_put_contents($path, $file);
    }
  }

  /**
   * Command on the entity DocumentEntity (document_entity) with the file field "document" and a public field "other".
   *
   * @param string      $visibility Visibility of the field "document"
   * @param string|null $uploadPath Upload folder of a #[Path] attribute of the field "document"
   */
  private function tester(string $visibility, ?string $uploadPath = null): CommandTester
  {
    $storage = 'private' === $visibility ? "{$this->root}/storage" : "{$this->root}/public";
    $entityMapping = new EntityMapping(DocumentEntity::class, 'document_entity');
    $entityMapping->addFieldMapping('document', self::fieldFileMapping('document', $visibility, $uploadPath ?? "{$storage}/uploads/document_entity", "{$storage}/thumbnail/document_entity"));
    $entityMapping->addFieldMapping('other', self::fieldFileMapping('other', 'public', "{$this->root}/public/uploads/document_entity", "{$this->root}/public/thumbnail/document_entity"));

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntitiesMapping')->willReturn([DocumentEntity::class => $entityMapping]);
    $mapping->method('getEntityMapping')->willReturnCallback(static fn (string $entity): ?EntityMapping => \in_array($entity, ['document_entity', DocumentEntity::class], true) ? $entityMapping : null);

    return new CommandTester(new VisibilityCommand($mapping, "{$this->root}/public", "{$this->root}/storage", 'austral:entity-file:visibility'));
  }

  /**
   * @return FieldFileMapping<DocumentEntity>
   */
  private static function fieldFileMapping(string $fieldname, string $visibility, string $upload, string $thumbnail): FieldFileMapping
  {
    $uploadParameters = new UploadParameters('default_file', visibility: $visibility);
    $uploadParameters->keyname = $fieldname;

    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path($upload, $thumbnail));

    return $fieldFileMapping;
  }
}
