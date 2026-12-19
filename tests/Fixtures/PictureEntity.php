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
 * Test entity with a picture "image", the name of the file shown to the visitor (imageReelname) and its alternative
 * text (imageAlt).
 *
 * @extends Entity<object>
 *
 * @implements FileInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class PictureEntity extends Entity implements FileInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;

  /**
   * @var string|null
   */
  private ?string $image = null;

  /**
   * @var string|null
   */
  private ?string $imageReelname = null;

  /**
   * @var string|null
   */
  private ?string $imageAlt = null;

  /**
   * getImage
   *
   * @return string|null
   */
  public function getImage(): ?string
  {
    return $this->image;
  }

  /**
   * setImage
   *
   * @param string|null $image
   *
   * @return $this
   */
  public function setImage(?string $image): self
  {
    $this->image = $image;

    return $this;
  }

  /**
   * getImageReelname
   *
   * @return string|null
   */
  public function getImageReelname(): ?string
  {
    return $this->imageReelname;
  }

  /**
   * setImageReelname
   *
   * @param string|null $imageReelname
   *
   * @return $this
   */
  public function setImageReelname(?string $imageReelname): self
  {
    $this->imageReelname = $imageReelname;

    return $this;
  }

  /**
   * getImageAlt
   *
   * @return string|null
   */
  public function getImageAlt(): ?string
  {
    return $this->imageAlt;
  }

  /**
   * setImageAlt
   *
   * @param string|null $imageAlt
   *
   * @return $this
   */
  public function setImageAlt(?string $imageAlt): self
  {
    $this->imageAlt = $imageAlt;

    return $this;
  }
}
