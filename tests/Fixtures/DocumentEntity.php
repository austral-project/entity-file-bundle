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

namespace Austral\EntityFileBundle\Tests\Fixtures;

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityFileBundle\Entity\Traits\EntityFileTrait;

/**
 * Test entity with a file field "document", whose value is the stored file name (name__UNIQID__id.ext).
 *
 * @extends Entity<object>
 *
 * @implements FileInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DocumentEntity extends Entity implements FileInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;

  /**
   * @var string|null
   */
  private ?string $document = null;

  /**
   * Stored file name of the field "document".
   *
   * @return string|null
   */
  public function getDocument(): ?string
  {
    return $this->document;
  }

  /**
   * @param string|null $document
   *
   * @return $this
   */
  public function setDocument(?string $document): self
  {
    $this->document = $document;

    return $this;
  }
}
