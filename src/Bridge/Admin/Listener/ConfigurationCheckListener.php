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
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;

/**
 * Austral Configuration Check Listener.
 *
 * Category "uploads" of the configuration page of admin-bundle: a card (group) by rule, default_image and
 * default_file, then by file field of the entities ("Entity · field"), with its lines: the rule (a warning without
 * maximum size or when it accepts every MIME type: any file, of any size, can be sent to the public folder), the
 * maximum size, the accepted MIME types (one by line), the size of the images, the visibility and the upload folder.
 * Then the card of the private storage: the private folder (a warning when it does not exist or is not writable),
 * the access role of the default voter (a warning without it) and X-Accel-Redirect (a warning when it is disabled
 * outside of the dev and test environments); these warnings only when a field is private.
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
   * Environments where the private files can be sent by PHP without a warning.
   */
  private const array DEVELOPMENT_ENVIRONMENTS = ['dev', 'test'];

  /**
   * @param Mapping<T>           $mapping
   * @param UploadsConfiguration $uploadsConfiguration
   * @param string|null          $privatePath           austral_entity_file.private.path
   * @param string|null          $accessRole            austral_entity_file.private.access_role
   * @param bool                 $xAccelRedirectEnabled austral_entity_file.private.x_accel_redirect.enabled
   * @param string               $environment           kernel.environment
   */
  public function __construct(
    private readonly Mapping $mapping,
    private readonly UploadsConfiguration $uploadsConfiguration,
    private readonly ?string $privatePath = null,
    private readonly ?string $accessRole = null,
    private readonly bool $xAccelRedirectEnabled = false,
    private readonly string $environment = 'prod',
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
      $visibility = $this->uploadsConfiguration->get("{$rule}.visibility");
      self::addRule(
        $event,
        $rule,
        "configuration.check.uploads.{$rule}.title",
        true,
        \is_scalar($sizeMax) ? (string) $sizeMax : null,
        \is_array($mimeTypes) ? $mimeTypes : [],
        visibility: \is_string($visibility) ? $visibility : UploadParameters::VISIBILITY_PUBLIC,
      );
    }

    $privateFields = 0;

    foreach ($this->mapping->getEntitiesMapping() as $entityMapping)
    {
      /** @var FieldFileMapping<T> $fieldFileMapping */
      foreach ($entityMapping->getFieldsMappingByClass(FieldFileMapping::class) as $fieldFileMapping)
      {
        $fieldname = $fieldFileMapping->getFieldname();
        if ($fieldFileMapping->isPrivate())
        {
          ++$privateFields;
        }
        self::addRule(
          $event,
          "{$entityMapping->slugger}.{$fieldname}",
          self::shortClassname($entityMapping->entityClass)." · {$fieldname}",
          false,
          $fieldFileMapping->uploadParameters->sizeMax,
          $fieldFileMapping->uploadParameters->mimeTypes,
          $fieldFileMapping->imageSize,
          $fieldFileMapping->path->upload,
          $fieldFileMapping->uploadParameters->visibility ?? UploadParameters::VISIBILITY_PUBLIC,
        );
      }
    }

    $this->addPrivateStorage($event, $privateFields > 0);
  }

  /**
   * The card of the private storage: folder, access role, X-Accel-Redirect.
   *
   * @param ConfigurationCheckEvent $event
   * @param bool                    $hasPrivateFields Warnings only when a field is private
   *
   * @return void
   */
  private function addPrivateStorage(ConfigurationCheckEvent $event, bool $hasPrivateFields): void
  {
    $line = self::lineFactory('private', 'configuration.check.uploads.private.title', true);
    $status = static fn (bool $valid): string => $valid || !$hasPrivateFields ? ConfigurationCheck::STATUS_SUCCESS : ConfigurationCheck::STATUS_WARNING;

    $pathValid = null !== $this->privatePath && '' !== $this->privatePath && is_dir($this->privatePath) && is_writable($this->privatePath);
    $roleValid = null !== $this->accessRole && '' !== $this->accessRole;
    $xAccelRedirectValid = $this->xAccelRedirectEnabled || \in_array($this->environment, self::DEVELOPMENT_ENVIRONMENTS, true);

    $event->add($line('private_path', $status($pathValid), $this->privatePath ?: null, $pathValid || !$hasPrivateFields ? null : 'configuration.check.uploads.private.path_unavailable'))
      ->add($line('access_role', $status($roleValid), $this->accessRole ?: '-', $roleValid || !$hasPrivateFields ? null : 'configuration.check.uploads.private.no_access_role'))
      ->add($line('x_accel_redirect', $status($xAccelRedirectValid), $this->xAccelRedirectEnabled ? 'on' : 'off', $xAccelRedirectValid || !$hasPrivateFields ? null : 'configuration.check.uploads.private.x_accel_redirect_disabled'));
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
   * @param string|null             $visibility     public or private
   *
   * @return void
   */
  private static function addRule(ConfigurationCheckEvent $event, string $key, string $group, bool $translateGroup, ?string $sizeMax, array $mimeTypes, ?ImageSize $imageSize = null, ?string $path = null, ?string $visibility = null): void
  {
    $mimeTypes = array_values(array_filter($mimeTypes, \is_string(...)));
    $unrestricted = null === $sizeMax || '' === $sizeMax || [] === $mimeTypes;
    $line = self::lineFactory($key, $group, $translateGroup);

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
    if (null !== $visibility)
    {
      $event->add($line('visibility', null, $visibility));
    }
    if (null !== $path && '' !== $path)
    {
      $event->add($line('path', null, $path));
    }
  }

  /**
   * Builder of the lines of a card: (name, status, value, description) => ConfigurationCheck, labelled
   * configuration.check.uploads.lines.<name>.
   *
   * @param string $key            Prefix of the keys of the lines
   * @param string $group          Translation key, or the entity and the field (shown as it is)
   * @param bool   $translateGroup
   *
   * @return \Closure(string, ?string, string|array<mixed>|null, ?string=): ConfigurationCheck
   */
  private static function lineFactory(string $key, string $group, bool $translateGroup): \Closure
  {
    return static fn (string $name, ?string $status, string|array|null $value, ?string $description = null): ConfigurationCheck => new ConfigurationCheck(
      self::CATEGORY,
      "{$key}.{$name}",
      $status,
      "configuration.check.uploads.lines.{$name}",
      $description,
      $value,
      group: $group,
      translateGroup: $translateGroup,
    );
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
