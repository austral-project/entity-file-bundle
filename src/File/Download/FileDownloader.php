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

namespace Austral\EntityFileBundle\File\Download;

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\File\Link\ObjectIdentifier;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral File Download.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class FileDownloader implements ResetInterface
{
  /**
   * @var string|null
   */
  protected ?string $objectFilePath = null;

  /**
   * @var string|null
   */
  protected ?string $name = null;

  /**
   * @var FileInterface<T>|null
   */
  protected ?FileInterface $object = null;

  /**
   * @var FieldFileMapping<T>|null
   */
  protected ?FieldFileMapping $fieldFileMapping = null;

  /**
   * FileDownloader constructor.
   *
   * @param Mapping<T> $mapping
   */
  public function __construct(
    protected Mapping $mapping
  ) {
  }

  /**
   * @param string $entityKey Slugger (or class name) of the entity
   * @param string $fieldname
   * @param string $id        Id of the entity, with the language for a translated field (ObjectIdentifier)
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function init(string $entityKey, string $fieldname, string $id): FileDownloader
  {
    $this->reset();

    /** @var FieldFileMapping<T>|null $fieldFieldMapping */
    $fieldFieldMapping = $this->mapping->getFieldsMappingByFieldname($entityKey, FieldFileMapping::class, $fieldname);
    /** @var FileInterface<T>|null $object */
    $object = $fieldFieldMapping ? ObjectIdentifier::find($this->mapping, $fieldFieldMapping, $entityKey, $id) : $this->mapping->getObject($entityKey, $id);
    if ($object)
    {
      if ($fieldFieldMapping)
      {
        $this->object = $object;
        $this->fieldFileMapping = $fieldFieldMapping;
        $this->objectFilePath = $fieldFieldMapping->getObjectFilePath($object);
        if ($this->objectFilePath && !file_exists($this->objectFilePath) && !is_file($this->objectFilePath))
        {
          throw new \InvalidArgumentException("Not file exist {$this->objectFilePath}");
        }
        $this->name = $fieldFieldMapping->getFilename($object);
      }
      else
      {
        throw new \InvalidArgumentException('Object '.get_class($object).' is not init FieldMapping');
      }
    }

    return $this;
  }

  /**
   * Forgets the file of the previous init() (between two requests of a worker, kernel.reset).
   *
   * @return void
   */
  public function reset(): void
  {
    $this->objectFilePath = null;
    $this->name = null;
    $this->object = null;
    $this->fieldFileMapping = null;
  }

  /**
   * Entity of the file found by init(), null when it is not found.
   *
   * @return FileInterface<T>|null
   */
  public function getObject(): ?FileInterface
  {
    return $this->object;
  }

  /**
   * Mapping of the field found by init(), null when the entity is not found.
   *
   * @return FieldFileMapping<T>|null
   */
  public function getFieldFileMapping(): ?FieldFileMapping
  {
    return $this->fieldFileMapping;
  }

  /**
   * @return string|null
   */
  public function getObjectFilePath(): ?string
  {
    return $this->objectFilePath;
  }

  /**
   * @return false|int
   */
  public function getSize(): false|int
  {
    return $this->objectFilePath ? filesize($this->objectFilePath) : false;
  }

  /**
   * @param string|null $default
   *
   * @return string|null
   */
  public function getName(?string $default = null): ?string
  {
    return $this->name ?: $default;
  }
}
