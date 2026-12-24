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
use Austral\Contracts\Translate\TranslateChildInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityFileBundle\Entity\Traits\EntityFileCropperTrait;

/**
 * Translation of the Page test entity, with the file "image" but without FileInterface, as in website-bundle.
 *
 * @extends Entity<object>
 *
 * @implements CropperInterface<object>
 * @implements TranslateChildInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class PageTranslate extends Entity implements CropperInterface, TranslateChildInterface
{
  /** @use EntityFileCropperTrait<object> */
  use EntityFileCropperTrait;

  /**
   * @var TranslateMasterInterface<object>
   */
  protected TranslateMasterInterface $master;

  /**
   * @var string|null
   */
  protected ?string $language = null;

  /**
   * @var bool
   */
  protected bool $isReferent = false;

  /**
   * @var string|null
   */
  protected ?string $image = null;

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
   * {@inheritDoc}
   */
  public function setMaster(TranslateMasterInterface $master): self
  {
    $this->master = $master;

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getMaster(): TranslateMasterInterface
  {
    return $this->master;
  }

  /**
   * {@inheritDoc}
   */
  public function getLanguage(): ?string
  {
    return $this->language;
  }

  /**
   * {@inheritDoc}
   */
  public function setLanguage(?string $language): self
  {
    $this->language = $language;

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function setIsReferent(bool $isReferent): self
  {
    $this->isReferent = $isReferent;

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getIsReferent(): bool
  {
    return $this->isReferent;
  }
}
