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

namespace Austral\EntityFileBundle\Listener;

use Austral\Contracts\Entity\EntityInterface;
use Austral\Contracts\File\FileInterface;
use Austral\Contracts\Translate\TranslateChildInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\File\Upload\PendingFileRegistry;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;

/**
 * Austral Doctrine Listener.
 *
 * The files of a removed entity, and the files replaced or deleted by FileUploader, are deleted after the flush that
 * saves the change (PendingFileRegistry): onFlush, postFlush. Without the registry, the files of a removed entity are
 * deleted at once.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class DoctrineListener
{
  /**
   * DoctrineListener constructor
   *
   * @param Mapping<T>               $mapping
   * @param FileUploader<T>          $fileUploader
   * @param PendingFileRegistry|null $pendingFiles
   */
  public function __construct(protected Mapping $mapping, protected FileUploader $fileUploader, protected ?PendingFileRegistry $pendingFiles = null)
  {
  }

  /**
   * Deletes the files of a removed entity: a translation loses the files of its own fields only, an entity loses its
   * files and those of all its translations (already deleted ones are skipped, whatever the order of the cascades).
   * The fields are emptied at once, the files are deleted after the flush that removes the entity.
   *
   * @param PreRemoveEventArgs $args
   *
   * @return void
   *
   * @throws \Exception
   */
  public function preRemove(PreRemoveEventArgs $args): void
  {
    $object = $args->getObject();
    if (!$object instanceof FileInterface && !$object instanceof TranslateChildInterface && !$object instanceof TranslateMasterInterface)
    {
      return;
    }
    $isTranslation = $object instanceof TranslateChildInterface;
    $master = $isTranslation ? $object->getMaster() : $object;
    /** @var list<array{FieldFileMapping<T>, EntityInterface<T>}> $files */
    $files = [];

    /** @var FieldFileMapping<T> $fieldFileMapping */
    foreach ($this->mapping->getFieldsMappingByClass($master->getClassnameForMapping(), FieldFileMapping::class) as $fieldFileMapping)
    {
      if ($fieldFileMapping->isTranslated())
      {
        /** @var EntityInterface<T> $translate */
        foreach ($isTranslation || !$master instanceof TranslateMasterInterface ? [$object] : $master->getTranslates() as $translate)
        {
          $files[] = [$fieldFileMapping, $translate];
        }
      }
      elseif ($object instanceof FileInterface && !$isTranslation)
      {
        /** @var FileInterface<T> $file */
        $file = $object;
        $files[] = [$fieldFileMapping, $file];
      }
    }

    if (null === $this->pendingFiles)
    {
      foreach ($files as [$fieldFileMapping, $file])
      {
        $this->deleteFiles($fieldFileMapping, $file);
      }

      return;
    }
    $removals = [];
    $holders = [];
    foreach ($files as [$fieldFileMapping, $file])
    {
      $removals = [...$removals, ...$this->fileUploader->detachFile($fieldFileMapping, $file), ...$this->fileUploader->thumbnailPaths($fieldFileMapping, $file)];
      $holders[] = $file;
    }
    $this->pendingFiles->remove($object, $removals, $holders);
  }

  /**
   * The removed entities that the flush deletes.
   *
   * @param OnFlushEventArgs $args
   *
   * @return void
   */
  public function onFlush(OnFlushEventArgs $args): void
  {
    $this->pendingFiles?->flushing($args->getObjectManager());
  }

  /**
   * Deletes the files waiting for this flush: those of the removed entities, the replaced and deleted ones.
   *
   * @param PostFlushEventArgs $args
   *
   * @return void
   */
  public function postFlush(PostFlushEventArgs $args): void
  {
    $this->pendingFiles?->flushed($args->getObjectManager());
  }

  /**
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object
   *
   * @return void
   *
   * @throws \Exception
   */
  protected function deleteFiles(FieldFileMapping $fieldFileMapping, EntityInterface $object): void
  {
    $this->fileUploader->deleteFileByFieldname($fieldFileMapping, $object)
      ->deleteThumbnails($fieldFileMapping, $object);
  }
}
