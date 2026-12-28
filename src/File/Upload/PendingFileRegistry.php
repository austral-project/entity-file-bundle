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

namespace Austral\EntityFileBundle\File\Upload;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Files waiting for the save of their entity, so that a flush that fails or is rolled back does not leave the database
 * pointing to a deleted file.
 *
 *  - A replaced or deleted file (with its WebP copy, its croppings and its thumbnails) is deleted only after a
 *    successful flush that saved the new value of the field (FileUploader::uploadFile(), deletion asked by the form).
 *  - The files of a removed entity are deleted only after the flush that removed it (DoctrineListener::preRemove()).
 *  - A flush made inside a transaction (wrapInTransaction(), beginTransaction(), the doctrine_transaction middleware of
 *    Messenger) is not a save yet: nothing is deleted at its postFlush. At the reset, the row is read again in the
 *    database, outside of any transaction: a former file is deleted only when the database no longer points to it, a
 *    new file is removed only when the database does not point to it, the files of a removed entity are deleted only
 *    when its row no longer exists. When the row cannot be read (transaction still open, connection lost), nothing is
 *    deleted: a file may be left without owner, the database does not point to a deleted file.
 *  - A new file whose value was never saved (flush failed, entity never flushed, value replaced again) is removed with
 *    its WebP copy and its croppings at the reset; the deletions that were never confirmed are forgotten.
 *
 * The reset happens at the end of the request or of the command (kernel.terminate, console.terminate), and between
 * two messages of a worker (kernel.reset). Doctrine has no event for a failed flush: what was not confirmed by
 * postFlush is settled by reset().
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class PendingFileRegistry implements ResetInterface
{
  /**
   * Replacements of the file of a field, by object and field. "check": the flush that saved the value inside a
   * transaction, read again at the reset.
   *
   * @var array<string, array{holder: object, fieldname: string, value: string|null, formerValue: string|null, newFile: string|null, removals: list<string>, check: array{entityManager: EntityManagerInterface, class: class-string, ids: array<string, mixed>}|null}>
   */
  protected array $replacements = [];

  /**
   * Files of removed entities, by entity. "flush": the entity manager whose flush removes the entity, "check": its
   * identifier read before the delete, "transaction": that flush happened inside a transaction, "replacements": keys
   * of the replacements of its holders, settled with it.
   *
   * @var array<int, array{entity: object, removals: list<string>, replacements: list<string>, flush: int|null, check: array{entityManager: EntityManagerInterface, class: class-string, ids: array<string, mixed>}|null, transaction: bool}>
   */
  protected array $removals = [];

  /**
   * @var Filesystem
   */
  protected Filesystem $filesystem;

  /**
   * Suffix of the keys of the replacements kept for the check of the reset when the field is replaced again.
   *
   * @var int
   */
  protected int $sequence = 0;

  /**
   * @param LoggerInterface|null $logger
   */
  public function __construct(protected ?LoggerInterface $logger = null)
  {
    $this->filesystem = new Filesystem();
  }

  /**
   * Registers the replacement of the file of a field: a new file sent, or the file deleted (value null).
   *
   * A field replaced twice before its save: a replaced file that was sent in the same request is removed at once, the
   * former file of the database still waits for the save. When the previous value was saved inside a transaction, the
   * database may point to it: nothing is removed at once, the previous replacement is settled by the check of the
   * reset, and its file waits for the save of the new value.
   *
   * @param object       $holder        Object that stores the value: the entity, or its translation for a translated field
   * @param string       $fieldname     Name of the file field
   * @param string|null  $value         New value of the field, null when the file is deleted
   * @param string|null  $newFile       Path of the new file, null when the file is deleted
   * @param list<string> $removals      Paths deleted after the save: former file, WebP copy, croppings, thumbnails
   * @param string|null  $replacedValue Value of the field before the replacement
   *
   * @return void
   */
  public function replace(object $holder, string $fieldname, ?string $value, ?string $newFile, array $removals, ?string $replacedValue = null): void
  {
    $key = $this->key($holder, $fieldname);
    $formerValue = $replacedValue;
    if (isset($this->replacements[$key]) && null !== $this->replacements[$key]['check'])
    {
      // saved inside a transaction: kept for the check of the reset, under another key of the same holder
      $this->replacements[$key.'#'.++$this->sequence] = $this->replacements[$key];
      unset($this->replacements[$key]);
    }
    if (isset($this->replacements[$key]))
    {
      $previous = $this->replacements[$key];
      $formerValue = $previous['formerValue'];
      if (null !== $previous['value'] && $previous['value'] === $replacedValue)
      {
        // the replaced file was sent in this request and was never saved; the paths shared with the former file (the
        // folders of the thumbnails) wait for the save
        $this->removePaths(array_values(array_diff($removals, $previous['removals'])));
        $removals = $previous['removals'];
      }
      else
      {
        $this->removeNewFile($previous['newFile']);
        $removals = array_values(array_unique([...$previous['removals'], ...$removals]));
      }
    }
    $this->replacements[$key] = [
      'holder' => $holder,
      'fieldname' => $fieldname,
      'value' => $value,
      'formerValue' => $formerValue,
      'newFile' => $newFile,
      'removals' => $removals,
      'check' => null,
    ];
  }

  /**
   * Registers the files of a removed entity, deleted after the flush that removes it. The replacements waiting for the
   * save of its holders (the entity, its translations) are settled with it: their former files are deleted with it.
   * They stay registered until then: when the removal is not saved, their new files are removed at the reset.
   *
   * @param object           $entity   Entity given to remove()
   * @param list<string>     $removals Paths deleted after the flush
   * @param iterable<object> $holders  Objects that store the values of the files (the entity, its translations)
   *
   * @return void
   */
  public function remove(object $entity, array $removals, iterable $holders = []): void
  {
    $id = spl_object_id($entity);
    $replacementKeys = $this->removals[$id]['replacements'] ?? [];
    foreach ($holders as $holder)
    {
      $prefix = spl_object_id($holder).'#';
      foreach ($this->replacements as $key => $replacement)
      {
        if (str_starts_with($key, $prefix))
        {
          $removals = [...$removals, ...$replacement['removals']];
          $replacementKeys[] = $key;
        }
      }
    }
    $this->removals[$id] = [
      'entity' => $entity,
      'removals' => array_values(array_unique([...($this->removals[$id]['removals'] ?? []), ...$removals])),
      'replacements' => array_values(array_unique($replacementKeys)),
      'flush' => null,
      'check' => null,
      'transaction' => false,
    ];
  }

  /**
   * onFlush: the removed entities that this flush deletes, with their identifier (read before the delete).
   *
   * @param EntityManagerInterface $entityManager
   *
   * @return void
   */
  public function flushing(EntityManagerInterface $entityManager): void
  {
    $unitOfWork = $entityManager->getUnitOfWork();
    $flush = spl_object_id($entityManager);
    foreach ($this->removals as $id => $removal)
    {
      if ($removal['transaction'])
      {
        continue;
      }
      if ($unitOfWork->isScheduledForDelete($removal['entity']))
      {
        $this->removals[$id]['flush'] = $flush;
        $this->removals[$id]['check'] = $this->check($entityManager, $removal['entity']);
      }
      elseif ($flush === $removal['flush'])
      {
        $this->removals[$id]['flush'] = null;
      }
    }
  }

  /**
   * postFlush: deletes the files of the entities removed by the flush, and the former files of the fields whose new
   * value is saved. Inside a transaction, nothing is deleted: the reset reads the rows again in the database.
   *
   * @param EntityManagerInterface $entityManager
   *
   * @return void
   */
  public function flushed(EntityManagerInterface $entityManager): void
  {
    $unitOfWork = $entityManager->getUnitOfWork();
    $flush = spl_object_id($entityManager);
    $inTransaction = $entityManager->getConnection()->isTransactionActive();
    $paths = [];
    foreach ($this->removals as $id => $removal)
    {
      if ($flush !== $removal['flush'] || $removal['transaction'])
      {
        continue;
      }
      if ($inTransaction)
      {
        $this->removals[$id]['transaction'] = true;
        continue;
      }
      $paths = [...$paths, ...$removal['removals']];
      foreach ($removal['replacements'] as $key)
      {
        unset($this->replacements[$key]);
      }
      unset($this->removals[$id]);
    }
    foreach ($this->replacements as $key => $replacement)
    {
      if (null !== $replacement['check'] || !$unitOfWork->isInIdentityMap($replacement['holder']) || !$this->isSaved($entityManager, $replacement['holder'], $replacement['fieldname'], $replacement['value']))
      {
        continue;
      }
      if ($inTransaction)
      {
        $this->replacements[$key]['check'] = $this->check($entityManager, $replacement['holder']);
        continue;
      }
      $paths = [...$paths, ...$replacement['removals']];
      unset($this->replacements[$key]);
    }
    $this->removePaths($paths);
  }

  /**
   * Whether files are waiting for the save of their entity.
   *
   * @return bool
   */
  public function hasPending(): bool
  {
    return [] !== $this->replacements || [] !== $this->removals;
  }

  /**
   * End of the request or of the command (kernel.terminate, console.terminate), between two messages of a worker
   * (kernel.reset). The flushes made inside a transaction are checked in the database; the new files that were never
   * saved are removed, the deletions that were never confirmed are forgotten.
   *
   * @return void
   */
  public function reset(): void
  {
    $removals = $this->removals;
    $replacements = $this->replacements;
    $this->removals = [];
    $this->replacements = [];
    foreach ($removals as $removal)
    {
      if (!$removal['transaction'])
      {
        continue;
      }
      $stored = null !== $removal['check'] ? $this->storedValue($removal['check'], null) : null;
      if (null !== $stored && !$stored['found'])
      {
        $this->removePaths($removal['removals']);
        foreach ($removal['replacements'] as $key)
        {
          unset($replacements[$key]);
        }
      }
    }
    foreach ($replacements as $replacement)
    {
      if (null === $replacement['check'])
      {
        $this->removeNewFile($replacement['newFile']);
        continue;
      }
      $stored = $this->storedValue($replacement['check'], $replacement['fieldname']);
      if (null === $stored)
      {
        continue;
      }
      if ($stored['found'] && $stored['value'] === $replacement['value'])
      {
        $this->removePaths($replacement['removals']);
        continue;
      }
      // the transaction was rolled back, or the value changed since: the database does not point to the new file
      $this->removeNewFile($replacement['newFile']);
      if (!$stored['found'] || (null !== $replacement['formerValue'] && $stored['value'] !== $replacement['formerValue']))
      {
        $this->removePaths($replacement['removals']);
      }
    }
  }

  /**
   * The value of the field read by Doctrine after the flush is the registered one. A field that Doctrine does not map
   * on the holder cannot be compared: it is saved by the flush of its holder.
   *
   * @param EntityManagerInterface $entityManager
   * @param object                 $holder
   * @param string                 $fieldname
   * @param string|null            $value
   *
   * @return bool
   */
  protected function isSaved(EntityManagerInterface $entityManager, object $holder, string $fieldname, ?string $value): bool
  {
    if (!$entityManager->getClassMetadata($holder::class)->hasField($fieldname))
    {
      return true;
    }
    $originalData = $entityManager->getUnitOfWork()->getOriginalEntityData($holder);

    return \array_key_exists($fieldname, $originalData) && $originalData[$fieldname] === $value;
  }

  /**
   * What is needed to read the row of an entity again at the reset: its entity manager, its class and its identifier.
   *
   * @param EntityManagerInterface $entityManager
   * @param object                 $entity
   *
   * @return array{entityManager: EntityManagerInterface, class: class-string, ids: array<string, mixed>}|null
   */
  protected function check(EntityManagerInterface $entityManager, object $entity): ?array
  {
    try
    {
      $metadata = $entityManager->getClassMetadata($entity::class);

      return ['entityManager' => $entityManager, 'class' => $metadata->getName(), 'ids' => $metadata->getIdentifierValues($entity)];
    }
    catch (\Throwable $exception)
    {
      $this->logger?->warning('Entity file: the identifier of {class} cannot be read, its files are kept: {message}', ['class' => $entity::class, 'message' => $exception->getMessage()]);

      return null;
    }
  }

  /**
   * Reads the row of an entity in the database, outside of any transaction: whether it exists and, with a field, the
   * value of its column. Null when it cannot be read (transaction still open, connection lost, identifier that is an
   * association): nothing is deleted then.
   *
   * @param array{entityManager: EntityManagerInterface, class: class-string, ids: array<string, mixed>} $check
   * @param string|null                                                                                  $fieldname
   *
   * @return array{found: bool, value: string|null}|null
   */
  protected function storedValue(array $check, ?string $fieldname): ?array
  {
    try
    {
      $entityManager = $check['entityManager'];
      $connection = $entityManager->getConnection();
      if ($connection->isTransactionActive())
      {
        throw new \RuntimeException('a transaction is still open');
      }
      // a primary/replica connection reads the primary, as the flush wrote it (PrimaryReadReplicaConnection)
      if (method_exists($connection, 'ensureConnectedToPrimary'))
      {
        $connection->ensureConnectedToPrimary();
      }
      $platform = $connection->getDatabasePlatform();
      $quoteStrategy = $entityManager->getConfiguration()->getQuoteStrategy();
      $metadata = $entityManager->getClassMetadata($check['class']);
      // the table of the column, or the root table for the existence of the row (JOINED inheritance)
      if (null === $fieldname)
      {
        $tableMetadata = $entityManager->getClassMetadata($metadata->rootEntityName);
      }
      else
      {
        $inherited = $metadata->getFieldMapping($fieldname)->inherited;
        $tableMetadata = null !== $inherited ? $entityManager->getClassMetadata($inherited) : $metadata;
      }
      $conditions = [];
      $parameters = [];
      $types = [];
      foreach ($check['ids'] as $idField => $idValue)
      {
        // a field converted by its Doctrine type (an Uuid object too); an association cannot be read here
        if (null === $idValue || $metadata->hasAssociation($idField) || !$metadata->hasField($idField))
        {
          throw new \RuntimeException(\sprintf('the identifier "%s" is not a field', $idField));
        }
        $conditions[] = $quoteStrategy->getColumnName($idField, $tableMetadata, $platform).' = ?';
        $parameters[] = $idValue;
        $types[] = $metadata->getTypeOfField($idField) ?? 'string';
      }
      if ([] === $conditions)
      {
        throw new \RuntimeException('no identifier');
      }
      $row = $connection->fetchNumeric(
        \sprintf('SELECT %s FROM %s WHERE %s', null !== $fieldname ? $quoteStrategy->getColumnName($fieldname, $tableMetadata, $platform) : '1', $quoteStrategy->getTableName($tableMetadata, $platform), implode(' AND ', $conditions)),
        $parameters,
        $types
      );
      if (false === $row)
      {
        return ['found' => false, 'value' => null];
      }
      $value = $row[0] ?? null;

      return ['found' => true, 'value' => \is_scalar($value) ? (string) $value : null];
    }
    catch (\Throwable $exception)
    {
      $this->logger?->warning('Entity file: the saved value of {class} cannot be read, its files are kept: {message}', ['class' => $check['class'], 'message' => $exception->getMessage()]);

      return null;
    }
  }

  /**
   * Removes a new file, its WebP copy and its croppings ("<name>__CROP__<cropper>.<extension>").
   *
   * @param string|null $path
   *
   * @return void
   */
  protected function removeNewFile(?string $path): void
  {
    if (null === $path || '' === $path)
    {
      return;
    }
    $directory = \dirname($path);
    $name = pathinfo($path, \PATHINFO_FILENAME);
    $paths = [$path, "{$directory}/{$name}.webp"];
    // names built by FileUploader (slug and uniqid): no character of a glob pattern
    if (preg_match('/^[A-Za-z0-9._-]+$/', $name))
    {
      $paths = [...$paths, ...(glob("{$directory}/{$name}__CROP__*", \GLOB_NOSORT) ?: [])];
    }
    $this->removePaths($paths);
  }

  /**
   * @param list<string> $paths Files or folders
   *
   * @return void
   */
  protected function removePaths(array $paths): void
  {
    foreach (array_unique($paths) as $path)
    {
      try
      {
        if (file_exists($path) || is_link($path))
        {
          $this->filesystem->remove($path);
        }
      }
      catch (IOExceptionInterface $exception)
      {
        $this->logger?->warning('Entity file: {path} cannot be deleted: {message}', ['path' => $path, 'message' => $exception->getMessage()]);
      }
    }
  }

  /**
   * @param object $holder
   * @param string $fieldname
   *
   * @return string
   */
  protected function key(object $holder, string $fieldname): string
  {
    return spl_object_id($holder).'#'.$fieldname;
  }
}
