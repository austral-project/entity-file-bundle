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

namespace Austral\EntityFileBundle\Attribute;

use Austral\EntityBundle\Attribute\AustralEntityAttribute;

/**
 * Attribute Croppers
 *
 * @template T of object
 *
 * @Attribute
 *
 * @Target({"TARGET_PROPERTY", "TARGET_METHOD"})
 *
 * @author  Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class Croppers extends AustralEntityAttribute implements EntityFileAttributeInterface
{
  /**
   * @var array<array-key, Cropper<T>|string> a cropper, or the key of a cropper of the configuration (austral_entity_file.croppers);
   *                                          by key of cropper once read by EntityMappingListener
   */
  public array $croppers = [];

  /**
   * Croppers constructor
   *
   * @param array<array-key, Cropper<T>|string> $croppers a cropper, or the key of a cropper of the configuration
   */
  public function __construct(array $croppers = [])
  {
    $this->croppers = $croppers;
  }
}
