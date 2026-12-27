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

/**
 * A PNG file whose header (IHDR) gives any dimensions, followed by data that GD cannot decode: a "pixel flood" of a
 * few bytes when the dimensions are huge, a picture that cannot be processed when they are small.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class PngHeader
{
  /**
   * The content of the file.
   *
   * @param int $width
   * @param int $height
   *
   * @return string
   */
  public static function content(int $width, int $height): string
  {
    return "\x89PNG\r\n\x1a\n"
      .self::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
      .self::chunk('IDAT', 'not compressed data')
      .self::chunk('IEND', '');
  }

  /**
   * Writes the file.
   *
   * @param string $path
   * @param int    $width
   * @param int    $height
   *
   * @return string The path
   */
  public static function write(string $path, int $width, int $height): string
  {
    if (!is_dir(\dirname($path)))
    {
      mkdir(\dirname($path), 0o777, true);
    }
    file_put_contents($path, self::content($width, $height));

    return $path;
  }

  /**
   * @param string $type
   * @param string $data
   *
   * @return string
   */
  private static function chunk(string $type, string $data): string
  {
    return pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
  }
}
