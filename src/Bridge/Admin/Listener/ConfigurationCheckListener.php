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

namespace Austral\EntityFileBundle\Bridge\Admin\Listener;

use Austral\AdminBundle\Configuration\ConfigurationCheck;
use Austral\AdminBundle\Event\ConfigurationCheckEvent;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\ImageSize;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;

/**
 * Austral Configuration Check Listener.
 *
 * Category "uploads" of the configuration page of admin-bundle: a card (group) by rule, default_image and
 * default_file, then by file field of the entities ("Entity · field"), with its lines: the rule (a warning without
 * maximum size or when it accepts every MIME type: any file, of any size, can be sent to the public folder), the
 * maximum size, the accepted MIME types (one by line), the size of the images and the upload folder.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class ConfigurationCheckListener
{
  public const string CATEGORY = 'uploads';

  /**
   * Upload rules of the configuration shown before the fields (austral_entity_file.uploads).
   */
  private const array DEFAULT_RULES = ['default_image', 'default_file'];

  /**
   * @param Mapping<T>           $mapping
   * @param UploadsConfiguration $uploadsConfiguration
   */
  public function __construct(
    private readonly Mapping $mapping,
    private readonly UploadsConfiguration $uploadsConfiguration,
  ) {
  }

  /**
   * Listener of austral.admin.configuration_check.
   *
   * @param ConfigurationCheckEvent $event
   *
   * @return void
   */
  public function configurationCheck(ConfigurationCheckEvent $event): void
  {
    foreach (self::DEFAULT_RULES as $rule)
    {
      $sizeMax = $this->uploadsConfiguration->get("{$rule}.size.max");
      $mimeTypes = $this->uploadsConfiguration->get("{$rule}.mimeTypes", []);
      self::addRule(
        $event,
        $rule,
        "configuration.check.uploads.{$rule}.title",
        true,
        \is_scalar($sizeMax) ? (string) $sizeMax : null,
        \is_array($mimeTypes) ? $mimeTypes : [],
      );
    }

    foreach ($this->mapping->getEntitiesMapping() as $entityMapping)
    {
      /** @var FieldFileMapping<T> $fieldFileMapping */
      foreach ($entityMapping->getFieldsMappingByClass(FieldFileMapping::class) as $fieldFileMapping)
      {
        $fieldname = $fieldFileMapping->getFieldname();
        self::addRule(
          $event,
          "{$entityMapping->slugger}.{$fieldname}",
          self::shortClassname($entityMapping->entityClass)." · {$fieldname}",
          false,
          $fieldFileMapping->uploadParameters->sizeMax,
          $fieldFileMapping->uploadParameters->mimeTypes,
          $fieldFileMapping->imageSize,
          $fieldFileMapping->path->upload,
        );
      }
    }
  }

  /**
   * The lines of a rule, in its card: the rule (status), the maximum size, the MIME types, the size of the images,
   * the folder.
   *
   * @param ConfigurationCheckEvent $event
   * @param string                  $key
   * @param string                  $group          Translation key, or the entity and the field (shown as it is)
   * @param bool                    $translateGroup
   * @param string|null             $sizeMax
   * @param array<mixed>            $mimeTypes      Empty: every type
   * @param ImageSize|null          $imageSize
   * @param string|null             $path
   *
   * @return void
   */
  private static function addRule(ConfigurationCheckEvent $event, string $key, string $group, bool $translateGroup, ?string $sizeMax, array $mimeTypes, ?ImageSize $imageSize = null, ?string $path = null): void
  {
    $mimeTypes = array_values(array_filter($mimeTypes, \is_string(...)));
    $unrestricted = null === $sizeMax || '' === $sizeMax || [] === $mimeTypes;
    $line = static fn (string $name, ?string $status, string|array|null $value, ?string $description = null): ConfigurationCheck => new ConfigurationCheck(
      self::CATEGORY,
      "{$key}.{$name}",
      $status,
      "configuration.check.uploads.lines.{$name}",
      $description,
      $value,
      group: $group,
      translateGroup: $translateGroup,
    );

    $event->add($line('rule', $unrestricted ? ConfigurationCheck::STATUS_WARNING : ConfigurationCheck::STATUS_SUCCESS, null, $unrestricted ? 'configuration.check.uploads.unrestricted' : null))
      ->add($line('size_max', null, $sizeMax ?: '∞'))
      ->add($line('mime_types', null, $mimeTypes ?: '*/*'));
    if (null !== $imageSize && $imageSize->hasLimit())
    {
      $event->add($line('image_size', null, array_values(array_filter([
        self::dimensions('≥', $imageSize->widthMin, $imageSize->heightMin),
        self::dimensions('≤', $imageSize->widthMax, $imageSize->heightMax),
      ]))));
    }
    if (null !== $path && '' !== $path)
    {
      $event->add($line('path', null, $path));
    }
  }

  /**
   * @param string     $sign
   * @param float|null $width
   * @param float|null $height
   *
   * @return string|null "≥ 100 x 100 px", null without limit
   */
  private static function dimensions(string $sign, ?float $width, ?float $height): ?string
  {
    if (!$width && !$height)
    {
      return null;
    }

    return "{$sign} ".($width ?: '...').' x '.($height ?: '...').' px';
  }

  /**
   * @param string $class
   *
   * @return string
   */
  private static function shortClassname(string $class): string
  {
    $position = strrpos($class, '\\');

    return false === $position ? $class : substr($class, $position + 1);
  }
}
