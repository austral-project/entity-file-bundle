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

namespace Austral\EntityFileBundle\Event;

use Austral\EntityFileBundle\Security\PrivateFile;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Austral File Owner Event.
 *
 * "Which objects hold this file?": dispatched (NAME) by a bundle that decides the access to a file of a private field
 * from the object that shows it (seo-bundle and its protected URLs). The entity of the PrivateFile is not always this
 * object: a file of a block of content belongs to the page holding the block. The bundles that know it answer with
 * addOwner() (content-block-bundle: the owner of the block); a file used by several objects has several owners.
 * An owner declared public (addOwner($owner, true): a library, a navigation...) opens the file to everyone when it
 * has no URL; an owner with a URL always follows the rules of its URL (protection included).
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class FileOwnerEvent extends Event
{
  /**
   * Name of the event.
   */
  public const string NAME = 'austral.entity_file.file_owner';

  /**
   * @var list<object> objects holding the file
   */
  private array $owners = [];

  /**
   * @var array<int, true> owners declared public, by spl_object_id()
   */
  private array $publicOwners = [];

  /**
   * FileOwnerEvent constructor
   *
   * @param PrivateFile<T> $privateFile The file asked
   */
  public function __construct(private readonly PrivateFile $privateFile)
  {
  }

  /**
   * getPrivateFile
   * The file asked: its entity, its field and its mapping.
   *
   * @return PrivateFile<T>
   */
  public function getPrivateFile(): PrivateFile
  {
    return $this->privateFile;
  }

  /**
   * addOwner
   * Adds an object holding the file (an object already given is kept once). A public owner opens the file to everyone
   * when it has no URL; an owner given once as public stays public.
   *
   * @param object $owner
   * @param bool   $public true for an owner whose files are open to everyone (library, navigation...)
   *
   * @return $this
   */
  public function addOwner(object $owner, bool $public = false): self
  {
    if (!\in_array($owner, $this->owners, true))
    {
      $this->owners[] = $owner;
    }
    if ($public)
    {
      $this->publicOwners[spl_object_id($owner)] = true;
    }

    return $this;
  }

  /**
   * getOwners
   * The objects holding the file, in the order they were given.
   *
   * @return list<object>
   */
  public function getOwners(): array
  {
    return $this->owners;
  }

  /**
   * isPublicOwner
   * Whether an owner was given as public: without URL, it opens the file to everyone.
   *
   * @param object $owner
   *
   * @return bool
   */
  public function isPublicOwner(object $owner): bool
  {
    return isset($this->publicOwners[spl_object_id($owner)]) && \in_array($owner, $this->owners, true);
  }
}
