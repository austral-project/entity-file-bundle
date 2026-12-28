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

namespace Austral\EntityFileBundle\Tests\Fixtures\Doctrine;

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityFileBundle\Entity\Traits\EntityFileTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * Doctrine test entity of a JOINED inheritance: the picture "image" in the root table, the child in its own table.
 *
 * @extends Entity<object>
 *
 * @implements FileInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[ORM\Entity]
#[ORM\Table(name: 'joined_picture')]
#[ORM\InheritanceType('JOINED')]
#[ORM\DiscriminatorColumn(name: 'kind', type: 'string')]
#[ORM\DiscriminatorMap(['base' => JoinedPicture::class, 'child' => JoinedChildPicture::class])]
class JoinedPicture extends Entity implements FileInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;

  /**
   * @var string
   */
  #[ORM\Id]
  #[ORM\Column(name: 'id', type: 'string', length: 40)]
  protected string $id;

  /**
   * @var string|null
   */
  #[ORM\Column(name: 'image', type: 'string', length: 255, nullable: true)]
  protected ?string $image = null;

  /**
   * @param string $id
   */
  public function __construct(string $id)
  {
    parent::__construct();
    $this->id = $id;
  }

  /**
   * @return string|null
   */
  public function getImage(): ?string
  {
    return $this->image;
  }

  /**
   * @param string|null $image
   *
   * @return $this
   */
  public function setImage(?string $image): self
  {
    $this->image = $image;

    return $this;
  }
}
