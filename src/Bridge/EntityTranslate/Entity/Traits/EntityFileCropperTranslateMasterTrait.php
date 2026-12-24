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

namespace Austral\EntityFileBundle\Bridge\EntityTranslate\Entity\Traits;

use Austral\Contracts\File\CropperInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityTranslateBundle\Entity\Traits\EntityTranslateMasterTrait;

/**
 * Austral Translate Entity File Cropper To Master Translate Trait.
 *
 * @template T of object
 *
 * @phpstan-require-implements TranslateMasterInterface
 *
 * @phpstan-require-extends Entity
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
trait EntityFileCropperTranslateMasterTrait
{
  use EntityTranslateMasterTrait;

  /**
   * @return CropperInterface|null
   *
   * @throws \Exception
   */
  private function getTranslateCurrentCropper(): ?CropperInterface
  {
    $translate = $this->getTranslateCurrent();

    return $translate instanceof CropperInterface ? $translate : null;
  }

  /**
   * Current translation for a write, the first one is created when the entity has none.
   *
   * @param string $fieldname Field written, named by the exception
   *
   * @return CropperInterface
   *
   * @throws \LogicException when the translation class does not implement CropperInterface, or when the entity has
   *                         translations but none in the current language
   * @throws \Exception
   */
  private function getCropperOrFail(string $fieldname): CropperInterface
  {
    $translate = is_a($this->getTranslateClassname(), CropperInterface::class, true) ? $this->getTranslateForWrite($fieldname) : null;

    return $translate instanceof CropperInterface ? $translate : throw new \LogicException(sprintf('The translation class "%s" of "%s" must implement %s.', $this->getTranslateClassname(), static::class, CropperInterface::class));
  }

  /**
   * @return array<string, mixed>
   *
   * @throws \Exception
   */
  public function getCropperData(): array
  {
    return $this->getTranslateCurrentCropper()?->getCropperData() ?? [];
  }

  /**
   * @param array<string, mixed> $cropperData
   *
   * @return $this
   *
   * @throws \LogicException when the translation class does not implement CropperInterface, or when the entity has
   *                         translations but none in the current language
   */
  public function setCropperData(array $cropperData): static
  {
    $this->getCropperOrFail('cropperData')->setCropperData($cropperData);

    return $this;
  }

  /**
   * @param string $filename
   *
   * @return array<string, mixed>
   *
   * @throws \Exception
   */
  public function getCropperDataByFilename(string $filename): array
  {
    return $this->getTranslateCurrentCropper()?->getCropperDataByFilename($filename) ?? [];
  }

  /**
   * @return array<string, mixed>
   *
   * @throws \Exception
   */
  public function getGenerateCropperByKey(): array
  {
    return $this->getTranslateCurrentCropper()?->getGenerateCropperByKey() ?? [];
  }

  /**
   * @param array<string, mixed> $generateCropperByKey
   *
   * @return $this
   *
   * @throws \LogicException when the translation class does not implement CropperInterface, or when the entity has
   *                         translations but none in the current language
   */
  public function setGenerateCropperByKey(array $generateCropperByKey): static
  {
    $this->getCropperOrFail('generateCropperByKey')->setGenerateCropperByKey($generateCropperByKey);

    return $this;
  }
}
