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

namespace Austral\EntityFileBundle\Command;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\ToolsBundle\AustralTools;
use Austral\ToolsBundle\Command\Base\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Path;

/**
 * Austral Visibility Command.
 *
 * Moves the files of the file fields (originals, croppings __CROP__, webp copies, thumbnails) from the opposite
 * storage to the one expected by their current visibility: public folder (%austral.file.public.path%) or private
 * folder (austral_entity_file.private.path). Run it after changing the visibility of a field. A field with a
 * #[Path] attribute is not moved (its opposite storage is unknown), a file already present in the target is kept.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class VisibilityCommand extends Command
{
  /**
   * @var string
   */
  protected string $titleCommande = 'Move the files of the fields to the storage of their visibility';

  /**
   * @var bool
   */
  protected bool $dryRun = false;

  /**
   * @var int
   */
  protected int $moved = 0;

  /**
   * @var int
   */
  protected int $conflicts = 0;

  /**
   * Files kept in the opposite storage (already in the target, not a regular file).
   *
   * @var list<string>
   */
  protected array $remaining = [];

  /**
   * VisibilityCommand constructor
   *
   * @param Mapping<object> $mapping
   * @param string          $publicPath  %kernel.project_dir%/%austral.file.public.path%
   * @param string          $privatePath austral_entity_file.private.path
   * @param string|null     $name
   * @param callable|null   $code
   */
  public function __construct(
    protected Mapping $mapping,
    protected string $publicPath,
    protected string $privatePath,
    ?string $name = null,
    ?callable $code = null
  ) {
    parent::__construct($name, $code);
  }

  /**
   * {@inheritDoc}
   */
  protected function configure(): void
  {
    $this
      ->setDefinition([
        new InputArgument('entity', InputArgument::OPTIONAL, 'Class or slugger of the entity (every entity when not given)'),
        new InputArgument('field', InputArgument::OPTIONAL, 'File field of the entity (every file field when not given)'),
        new InputOption('--dry-run', null, InputOption::VALUE_NONE, 'List the files to move without moving them'),
      ])
      ->setDescription($this->titleCommande)
      ->setHelp(
        <<<'EOF'
          The <info>%command.name%</info> command moves the files of the fields whose visibility changed
          (uploads.<rule>.visibility or #[UploadParameters(visibility: ...)]) to their new storage

            <info>php %command.full_name% --dry-run</info>
            <info>php %command.full_name%</info>
            <info>php %command.full_name% "App\Entity\Invoice"</info>
            <info>php %command.full_name% invoice document --dry-run</info>
          EOF
      )
    ;
  }

  /**
   * Moves the files of the mapped file fields, of an entity or of one of its fields.
   *
   * @param InputInterface  $input
   * @param OutputInterface $output
   *
   * @return void
   *
   * @throws \InvalidArgumentException when the entity or the field given is not a mapped file field
   * @throws \RuntimeException         when files of the opposite storage were kept instead of being moved
   */
  protected function executeCommand(InputInterface $input, OutputInterface $output): void
  {
    $this->dryRun = (bool) $input->getOption('dry-run');
    $this->moved = 0;
    $this->conflicts = 0;
    $this->remaining = [];
    $entity = $input->getArgument('entity');
    $field = $input->getArgument('field');

    if (\is_string($entity) && '' !== $entity)
    {
      $entityMapping = $this->mapping->getEntityMapping($entity);
      if (!$entityMapping)
      {
        throw new \InvalidArgumentException(\sprintf('The entity "%s" is not mapped.', $entity));
      }
      $entitiesMapping = [$entityMapping];
    }
    else
    {
      $entitiesMapping = $this->mapping->getEntitiesMapping();
    }

    $fieldFound = false;
    /** @var EntityMapping<object> $entityMapping */
    foreach ($entitiesMapping as $entityMapping)
    {
      /** @var FieldFileMapping<object> $fieldFileMapping */
      foreach ($entityMapping->getFieldsMappingByClass(FieldFileMapping::class) as $fieldFileMapping)
      {
        if (\is_string($field) && '' !== $field && $field !== $fieldFileMapping->getFieldname())
        {
          continue;
        }
        $fieldFound = true;
        $this->moveField($entityMapping->slugger, $fieldFileMapping);
      }
    }
    if (\is_string($field) && '' !== $field && !$fieldFound)
    {
      throw new \InvalidArgumentException(\sprintf('The field "%s" is not a file field of the entity "%s".', $field, \is_string($entity) ? $entity : ''));
    }

    $this->viewMessage(\sprintf($this->dryRun ? '%d file(s) to move.' : '%d file(s) moved.', $this->moved), self::MESSAGE_TYPE_NOTE);
    if ([] !== $this->remaining)
    {
      $this->viewMessage('Files kept in the opposite storage:', self::MESSAGE_TYPE_CAUTION);
      foreach ($this->remaining as $remaining)
      {
        $this->viewMessage(" - {$remaining}", self::MESSAGE_TYPE_TEXT);
      }
    }
    if ($this->conflicts > 0)
    {
      throw new \RuntimeException(\sprintf('%d file(s) already present in the target storage were kept: compare them and move the others by hand.', $this->conflicts));
    }
  }

  /**
   * Moves the files of a field from its opposite storage.
   *
   * @param string                   $slugger
   * @param FieldFileMapping<object> $fieldFileMapping
   *
   * @return void
   */
  protected function moveField(string $slugger, FieldFileMapping $fieldFileMapping): void
  {
    $fieldname = (string) $fieldFileMapping->getFieldname();
    $isPrivate = $fieldFileMapping->isPrivate();
    $targetRoot = $isPrivate ? $this->privatePath : $this->publicPath;
    $sourceRoot = $isPrivate ? $this->publicPath : $this->privatePath;
    $visibility = $isPrivate ? UploadParameters::VISIBILITY_PRIVATE : UploadParameters::VISIBILITY_PUBLIC;

    if (
      !self::samePath($fieldFileMapping->path->upload, AustralTools::join($targetRoot, 'uploads', $slugger))
      || !self::samePath($fieldFileMapping->path->thumbnail, AustralTools::join($targetRoot, 'thumbnail', $slugger))
    ) {
      $this->viewMessage("{$slugger}.{$fieldname}: #[Path] attribute, not moved (move its files by hand).", self::MESSAGE_TYPE_CAUTION);

      return;
    }

    $this->viewMessage("{$slugger}.{$fieldname} -> {$visibility}", self::MESSAGE_TYPE_SECTION);

    // originals, croppings and their webp copies: uploads/<slugger>/<keyname of the upload parameters>
    $targetUpload = $fieldFileMapping->getFilePathDir();
    $this->moveDirectory(
      AustralTools::join($sourceRoot, 'uploads', $slugger, Path::makeRelative($targetUpload, $fieldFileMapping->path->upload)),
      $targetUpload,
      $isPrivate
    );

    // thumbnails: thumbnail/<slugger>/<id>/<field>/...
    $sourceThumbnail = AustralTools::join($sourceRoot, 'thumbnail', $slugger);
    foreach (is_dir($sourceThumbnail) ? (scandir($sourceThumbnail) ?: []) : [] as $id)
    {
      if ('.' !== $id && '..' !== $id && is_dir(AustralTools::join($sourceThumbnail, $id, $fieldname)))
      {
        $this->moveDirectory(
          AustralTools::join($sourceThumbnail, $id, $fieldname),
          AustralTools::join($fieldFileMapping->path->thumbnail, $id, $fieldname),
          $isPrivate
        );
      }
    }
  }

  /**
   * Moves the files of a folder (recursively) into another one, keeping a file already present in the target.
   *
   * @param string $source
   * @param string $target
   * @param bool   $sourceIsPublic Whether the source is the public storage (a kept file stays publicly exposed)
   *
   * @return void
   */
  protected function moveDirectory(string $source, string $target, bool $sourceIsPublic): void
  {
    if (!is_dir($source))
    {
      return;
    }
    $exposed = $sourceIsPublic ? ': the source file stays publicly exposed' : '';

    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
    /** @var \SplFileInfo $file */
    foreach ($iterator as $file)
    {
      $sourceFile = $file->getPathname();
      if ($file->isLink() || !$file->isFile())
      {
        $this->remaining[] = $sourceFile;
        $this->viewMessage("Skipped (not a regular file){$exposed}: {$sourceFile}", self::MESSAGE_TYPE_CAUTION);
        continue;
      }
      $targetFile = AustralTools::join($target, Path::makeRelative($sourceFile, $source));
      if (file_exists($targetFile))
      {
        ++$this->conflicts;
        $this->remaining[] = $sourceFile;
        $this->viewMessage("Kept, {$targetFile} already exists{$exposed}: {$sourceFile}", self::MESSAGE_TYPE_CAUTION);
        continue;
      }

      ++$this->moved;
      if ($this->dryRun)
      {
        $this->viewMessage("{$sourceFile} -> {$targetFile}", self::MESSAGE_TYPE_TEXT);
        continue;
      }
      $this->filesystem->mkdir(\dirname($targetFile));
      try
      {
        $this->filesystem->rename($sourceFile, $targetFile);
      }
      catch (IOException)
      {
        // other device (Docker volume): copy then remove
        $this->filesystem->copy($sourceFile, $targetFile, true);
        $this->filesystem->remove($sourceFile);
      }
      $this->viewMessage("{$sourceFile} -> {$targetFile}", self::MESSAGE_TYPE_TEXT);
    }
  }

  /**
   * Whether two paths are the same once canonicalized.
   *
   * @param string $path
   * @param string $otherPath
   *
   * @return bool
   */
  protected static function samePath(string $path, string $otherPath): bool
  {
    return Path::canonicalize($path) === Path::canonicalize($otherPath);
  }
}
