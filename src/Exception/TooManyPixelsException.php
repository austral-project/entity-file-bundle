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

namespace Austral\EntityFileBundle\Exception;

/**
 * A picture whose dimensions, read from the header of the file, are above austral_entity_file.max_pixels: it is
 * refused before being decoded (GD does not respect memory_limit). The message holds no path.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class TooManyPixelsException extends \InvalidArgumentException
{
  /**
   * @param int $width     Width read from the header of the file
   * @param int $height    Height read from the header of the file
   * @param int $maxPixels Maximum number of pixels (austral_entity_file.max_pixels)
   */
  public function __construct(
    private readonly int $width,
    private readonly int $height,
    private readonly int $maxPixels,
  ) {
    parent::__construct(\sprintf('The picture has %d pixels (%d x %d), more than the %d pixels allowed.', $width * $height, $width, $height, $maxPixels));
  }

  /**
   * getWidth
   *
   * @return int
   */
  public function getWidth(): int
  {
    return $this->width;
  }

  /**
   * getHeight
   *
   * @return int
   */
  public function getHeight(): int
  {
    return $this->height;
  }

  /**
   * getMaxPixels
   *
   * @return int
   */
  public function getMaxPixels(): int
  {
    return $this->maxPixels;
  }
}
