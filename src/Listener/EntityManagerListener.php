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

use Austral\Contracts\File\FileInterface;
use Austral\Contracts\Translate\TranslateChildInterface;
use Austral\EntityBundle\Event\EntityManagerEvent;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;

/**
 * Austral EntityManager Listener.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class EntityManagerListener
{
  /**
   * @param Mapping<T>      $mapping
   * @param FileUploader<T> $fileUploader
   */
  public function __construct(protected Mapping $mapping, protected FileUploader $fileUploader)
  {
  }

  /**
   * @param EntityManagerEvent<T> $entityManagerEvent
   *
   * @throws \Exception
   */
  public function duplicate(EntityManagerEvent $entityManagerEvent): void
  {
    $this->copyFilenameOrFile($entityManagerEvent, 'filename');
  }

  /**
   * @param EntityManagerEvent<T> $entityManagerEvent
   *
   * @throws \Exception
   */
  public function copyFile(EntityManagerEvent $entityManagerEvent): void
  {
    $this->copyFilenameOrFile($entityManagerEvent, 'file');
  }

  /**
   * An entity copies the files of its own fields, a translation those of the translated fields: each translation of a
   * duplicated entity is duplicated on its own (entity-translate-bundle), with its own event.
   *
   * @param EntityManagerEvent<T> $entityManagerEvent
   * @param string                $type
   *
   * @return void
   *
   * @throws \Exception
   */
  protected function copyFilenameOrFile(EntityManagerEvent $entityManagerEvent, string $type): void
  {
    if (!$sourceObject = $entityManagerEvent->getSourceObject())
    {
      return;
    }
    $object = $entityManagerEvent->getObject();
    $isTranslation = $object instanceof TranslateChildInterface;
    $objectMaster = $isTranslation ? $object->getMaster() : $object;

    if ($isTranslation || $objectMaster instanceof FileInterface)
    {
      /** @var FieldFileMapping<T> $fieldFileMapping */
      foreach ($this->mapping->getFieldsMappingByClass($objectMaster->getClassnameForMapping(), FieldFileMapping::class) as $fieldFileMapping)
      {
        if ($isTranslation !== $fieldFileMapping->isTranslated())
        {
          continue;
        }
        if ('file' === $type)
        {
          $this->fileUploader->copyFile($fieldFileMapping, $sourceObject, $object);
        }
        elseif ('filename' === $type)
        {
          $this->fileUploader->copyFilename($fieldFileMapping, $sourceObject, $object);
        }
      }
    }
  }
}
