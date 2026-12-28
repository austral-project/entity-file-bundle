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

/**
 * Identifier object of TypedIdPicture, stored by PictureIdType (as an Uuid object with the type "uuid").
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final readonly class PictureId implements \Stringable
{
  /**
   * @param string $value
   */
  public function __construct(public string $value)
  {
  }

  /**
   * @return string
   */
  public function __toString(): string
  {
    return $this->value;
  }
}
