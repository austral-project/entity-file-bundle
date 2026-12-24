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
use Austral\EntityFileBundle\Command\CompressCommand;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * austral:file:compress compresses the pictures of the upload and thumbnail folders of every file field.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(CompressCommand::class)]
final class CompressCommandTest extends TestCase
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
    $this->root = sys_get_temp_dir().'/austral-entity-file-compress-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document", 0o777, true);
    mkdir("{$this->root}/thumbnail/42", 0o777, true);
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  /**
   * @return void
   */
  public function testThePicturesOfTheFieldsAreCompressed(): void
  {
    foreach (['uploads/document/photo.png', 'uploads/document/contract.pdf', 'thumbnail/42/photo.jpg'] as $file)
    {
      touch("{$this->root}/{$file}");
    }
    $compressed = [];
    $compression = $this->createStub(Compression::class);
    $compression->method('compress')->willReturnCallback(static function (string $path) use (&$compressed): void {
      $compressed[] = $path;
    });

    $status = new CommandTester($this->command($compression))->execute([]);

    self::assertSame(Command::SUCCESS, $status);
    self::assertSame(["{$this->root}/uploads/document/photo.png", "{$this->root}/thumbnail/42/photo.jpg"], $compressed);
  }

  /**
   * @param string $option
   *
   * @return void
   */
  #[TestWith(['--force'])]
  #[TestWith(['-f'])]
  public function testTheForceOptionNoLongerExists(string $option): void
  {
    $command = $this->command($this->createStub(Compression::class));

    self::assertStringNotContainsString('force', $command->getHelp());
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage("The \"{$option}\" option does not exist.");

    $command->run(new StringInput($option), new NullOutput());
  }

  /**
   * @param Compression $compression
   *
   * @return CompressCommand<object>
   */
  private function command(Compression $compression): CompressCommand
  {
    $uploadParameters = new UploadParameters('default_file');
    $uploadParameters->keyname = 'document';
    $entityMapping = new EntityMapping(DocumentEntity::class, 'document_entity');
    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads", "{$this->root}/thumbnail"));
    $entityMapping->addFieldMapping('document', $fieldFileMapping);
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntitiesMapping')->willReturn([DocumentEntity::class => $entityMapping]);

    return new CompressCommand($compression, $mapping, 'austral:file:compress');
  }
}
