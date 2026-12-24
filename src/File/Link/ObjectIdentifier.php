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

namespace Austral\EntityFileBundle\File\Link;

use Austral\Contracts\Entity\EntityInterface;
use Austral\Contracts\File\FileInterface;
use Austral\Contracts\Translate\TranslateChildInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;

/**
 * Identifier of an entity in the address of a file and in the folder of its thumbnails: the segment {id} of the
 * routes. It is the id of the entity, followed by the language for a field of the translation: "42" or "42@fr".
 * This class is the only one that writes and reads it.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class ObjectIdentifier
{
  /**
   * Between the id and the language.
   */
  private const string SEPARATOR = '@';

  /**
   * Identifier of an entity for a file field, with the language of the translation shown for a translated field.
   *
   * @param FieldFileMapping<covariant object> $fieldFileMapping
   * @param EntityInterface<covariant object>  $object           Entity, or one of its translations
   *
   * @return string
   */
  public static function build(FieldFileMapping $fieldFileMapping, EntityInterface $object): string
  {
    $language = $fieldFileMapping->isTranslated() ? self::translation($object)?->getLanguage() : null;

    return self::id($object).(null !== $language && '' !== $language ? self::SEPARATOR.$language : '');
  }

  /**
   * Id of an entity without language, the one of the entity for a translation.
   *
   * @param EntityInterface<covariant object> $object
   *
   * @return string
   */
  public static function id(EntityInterface $object): string
  {
    $object = $object instanceof TranslateChildInterface ? $object->getMaster() : $object;

    return $object instanceof FileInterface ? $object->getObjectIdToFile() : $object->getId();
  }

  /**
   * Entity of an identifier. With a language, this language becomes the current one of the entity. The language starts
   * after the first separator, it can contain another one (ca_ES@valencia), or after the last one when the id contains
   * one. Without translation in this language, the whole identifier is tried as an id.
   *
   * @param Mapping<covariant object>          $mapping
   * @param FieldFileMapping<covariant object> $fieldFileMapping
   * @param string                             $entityKey        Class or slugger of the entity
   * @param string                             $identifier
   *
   * @return EntityInterface<object>|null null when the entity is not found, or has no translation in the language
   *
   * @throws \Throwable
   */
  public static function find(Mapping $mapping, FieldFileMapping $fieldFileMapping, string $entityKey, string $identifier): ?EntityInterface
  {
    if ($fieldFileMapping->isTranslated() && str_contains($identifier, self::SEPARATOR))
    {
      foreach (array_unique([strpos($identifier, self::SEPARATOR), strrpos($identifier, self::SEPARATOR)]) as $position)
      {
        $object = $mapping->getObject($entityKey, substr($identifier, 0, (int) $position));
        $language = substr($identifier, (int) $position + 1);
        if ($object instanceof TranslateMasterInterface && null !== $object->getTranslateByLanguage($language))
        {
          $object->setCurrentLanguage($language);

          return $object;
        }
      }
    }

    return $mapping->getObject($entityKey, $identifier);
  }

  /**
   * Translation shown by an entity: the current one, the reference one when the entity has none in its current
   * language (its current translation is then a copy that is never saved).
   *
   * @param EntityInterface<covariant object> $object Entity, or one of its translations
   *
   * @return TranslateChildInterface<covariant object>|null
   */
  private static function translation(EntityInterface $object): ?TranslateChildInterface
  {
    if ($object instanceof TranslateChildInterface)
    {
      return $object;
    }
    if (!$object instanceof TranslateMasterInterface)
    {
      return null;
    }
    $translate = $object->getTranslateCurrent();

    return $translate && $object->getTranslates()->contains($translate) ? $translate : $object->getTranslateReferent();
  }
}
