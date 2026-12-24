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
use Doctrine\ORM\Event\PreRemoveEventArgs;

/**
 * Austral Doctrine Listener.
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
   * @param Mapping<T>      $mapping
   * @param FileUploader<T> $fileUploader
   */
  public function __construct(protected Mapping $mapping, protected FileUploader $fileUploader)
  {
  }

  /**
   * Deletes the files of a removed entity: a translation loses the files of its own fields only, an entity loses its
   * files and those of all its translations (already deleted ones are skipped, whatever the order of the cascades).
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

    /** @var FieldFileMapping<T> $fieldFileMapping */
    foreach ($this->mapping->getFieldsMappingByClass($master->getClassnameForMapping(), FieldFileMapping::class) as $fieldFileMapping)
    {
      if ($fieldFileMapping->isTranslated())
      {
        /** @var EntityInterface<T> $translate */
        foreach ($isTranslation || !$master instanceof TranslateMasterInterface ? [$object] : $master->getTranslates() as $translate)
        {
          $this->deleteFiles($fieldFileMapping, $translate);
        }
      }
      elseif ($object instanceof FileInterface && !$isTranslation)
      {
        /** @var FileInterface<T> $file */
        $file = $object;
        $this->deleteFiles($fieldFileMapping, $file);
      }
    }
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
