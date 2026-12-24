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
use Austral\Contracts\Translate\TranslateChildInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityBundle\PropertyAccess\FieldAccessor;
use Austral\EntityFileBundle\Entity\Traits\EntityFileTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

/**
 * Translated test entity, with the interfaces of austral/contracts only (entity-translate-bundle is not a dependency):
 * the file "banner" is its own, the file "image" is stored in its translations. Without translation in the current
 * language, the current translation is a copy of the reference one that is never saved, as in entity-translate-bundle.
 *
 * @extends Entity<object>
 *
 * @implements FileInterface<object>
 * @implements TranslateMasterInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class Page extends Entity implements FileInterface, TranslateMasterInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;

  /**
   * @var string|null
   */
  private ?string $banner = null;

  /**
   * @var Collection<int, TranslateChildInterface<object>>
   */
  private Collection $translates;

  /**
   * @var string|null
   */
  private ?string $languageCurrent = null;

  /**
   * Page constructor.
   */
  public function __construct()
  {
    parent::__construct();
    $this->translates = new ArrayCollection();
  }

  /**
   * getBanner
   *
   * @return string|null
   */
  public function getBanner(): ?string
  {
    return $this->banner;
  }

  /**
   * setBanner
   *
   * @param string|null $banner
   *
   * @return $this
   */
  public function setBanner(?string $banner): self
  {
    $this->banner = $banner;

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function createNewTranslateByLanguage(): TranslateChildInterface
  {
    $translate = new PageTranslate();
    $translate->setLanguage($this->languageCurrent);
    $this->addTranslateByLanguage($translate);

    return $translate;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslateClassname(): string
  {
    return PageTranslate::class;
  }

  /**
   * {@inheritDoc}
   */
  public function __get(string $name): mixed
  {
    $translate = $this->getTranslateCurrent();

    return $translate ? $this->getTranslateValueByKey($translate, $name) : null;
  }

  /**
   * Whether the translation has the field.
   *
   * @param string $name
   *
   * @return bool
   */
  public function __isset(string $name): bool
  {
    return FieldAccessor::isReadable($this->getTranslateClassname(), $name);
  }

  /**
   * {@inheritDoc}
   *
   * @throws \LogicException when the entity has no translation in the current language
   */
  public function __set(string $name, mixed $value): void
  {
    $translate = $this->getTranslateCurrent() ?? $this->createNewTranslateByLanguage();
    if (!$this->translates->contains($translate))
    {
      throw new \LogicException("No translation to write \"{$name}\".");
    }
    $this->setTranslateValueByKey($translate, $name, $value);
  }

  /**
   * {@inheritDoc}
   */
  public function addTranslates(TranslateChildInterface $translate): self
  {
    if (!$this->translates->contains($translate))
    {
      $this->translates->add($translate);
      $translate->setMaster($this);
    }

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function removeTranslates(TranslateChildInterface $translate): self
  {
    $this->translates->removeElement($translate);

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslates(): Collection
  {
    return $this->translates;
  }

  /**
   * {@inheritDoc}
   */
  public function removeAllTranslates(): self
  {
    $this->translates = new ArrayCollection();

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getLanguages(): array
  {
    return array_keys($this->getTranslatesByLanguage());
  }

  /**
   * {@inheritDoc}
   */
  public function getLanguageCurrent(): ?string
  {
    return $this->languageCurrent;
  }

  /**
   * {@inheritDoc}
   */
  public function setCurrentLanguage(?string $value): self
  {
    $this->languageCurrent = $value;

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslateValueByKey(TranslateChildInterface $translate, string $fieldKey): mixed
  {
    return FieldAccessor::isReadable($translate, $fieldKey) ? FieldAccessor::getValue($translate, $fieldKey) : null;
  }

  /**
   * {@inheritDoc}
   */
  public function setTranslateValueByKey(TranslateChildInterface $translate, string $fieldKey, mixed $value = null): self
  {
    FieldAccessor::setValue($translate, $fieldKey, $value);

    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslatesByLanguage(): array
  {
    $translates = [];
    foreach ($this->translates as $translate)
    {
      $translates[(string) $translate->getLanguage()] = $translate;
    }

    return $translates;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslateReferent(): ?TranslateChildInterface
  {
    foreach ($this->translates as $translate)
    {
      if ($translate->getIsReferent())
      {
        return $translate;
      }
    }

    return $this->translates->first() ?: null;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslateByLanguage(string $langue): ?TranslateChildInterface
  {
    return $this->getTranslatesByLanguage()[$langue] ?? null;
  }

  /**
   * {@inheritDoc}
   */
  public function getTranslateCurrent(): ?TranslateChildInterface
  {
    $translate = $this->getTranslateByLanguage((string) $this->languageCurrent);
    if (!$translate && ($referent = $this->getTranslateReferent()))
    {
      $translate = clone $referent;
      $translate->setLanguage($this->languageCurrent);
    }

    return $translate;
  }

  /**
   * {@inheritDoc}
   */
  public function addTranslateByLanguage(TranslateChildInterface $child): self
  {
    return $this->addTranslates($child);
  }
}
