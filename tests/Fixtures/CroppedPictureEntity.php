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

use Austral\Contracts\File\CropperInterface;
use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityFileBundle\Entity\Traits\EntityFileCropperTrait;
use Austral\EntityFileBundle\Entity\Traits\EntityFileTrait;

/**
 * Test entity with a picture "image" and the cropping data of its fields.
 *
 * @extends Entity<object>
 *
 * @implements FileInterface<object>
 * @implements CropperInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class CroppedPictureEntity extends Entity implements FileInterface, CropperInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;

  /** @use EntityFileCropperTrait<object> */
  use EntityFileCropperTrait;

  /**
   * @var string|null
   */
  private ?string $image = null;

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
}
