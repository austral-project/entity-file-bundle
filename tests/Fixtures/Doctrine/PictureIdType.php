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

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Doctrine type "picture_id": a PictureId stored as a string.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class PictureIdType extends Type
{
  public const string NAME = 'picture_id';

  /**
   * @param array<string, mixed> $column
   */
  public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
  {
    return $platform->getStringTypeDeclarationSQL(['length' => 40]);
  }

  /**
   * {@inheritDoc}
   */
  public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
  {
    return $value instanceof PictureId ? 'id-'.$value->value : null;
  }

  /**
   * {@inheritDoc}
   */
  public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?PictureId
  {
    return \is_string($value) ? new PictureId(substr($value, 3)) : null;
  }
}
