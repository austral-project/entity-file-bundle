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
 * Doctrine test entity whose identifier is an object converted by its type (PictureIdType, stored with a prefix).
 *
 * @extends Entity<object>
 *
 * @implements FileInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[ORM\Entity]
#[ORM\Table(name: 'typed_id_picture')]
class TypedIdPicture extends Entity implements FileInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;

  /**
   * @var PictureId
   */
  #[ORM\Id]
  #[ORM\Column(name: 'picture_id', type: PictureIdType::NAME)]
  protected PictureId $pictureId;

  /**
   * @var string|null
   */
  #[ORM\Column(name: 'image', type: 'string', length: 255, nullable: true)]
  protected ?string $image = null;

  /**
   * @param PictureId $pictureId
   */
  public function __construct(PictureId $pictureId)
  {
    parent::__construct();
    $this->pictureId = $pictureId;
  }

  /**
   * {@inheritDoc}
   */
  public function getId(): string
  {
    return (string) $this->pictureId;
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
