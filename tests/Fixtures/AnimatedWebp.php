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
 * Writes an animated WebP file, that GD can neither write nor read.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class AnimatedWebp
{
  /**
   * Animated WebP (chunks VP8X, ANIM and ANMF) of 800 x 400 pixels with two frames, made of a still picture of GD.
   *
   * @param string $path
   *
   * @return string Content of the file
   *
   * @throws \RuntimeException when GD does not write a lossless picture
   */
  public static function create(string $path): string
  {
    imagewebp(imagecreatetruecolor(800, 400), $path, IMG_WEBP_LOSSLESS);
    $still = (string) file_get_contents($path);
    $position = strpos($still, 'VP8L');
    if (false === $position)
    {
      throw new \RuntimeException('GD does not write a lossless WebP.');
    }

    $size = substr(pack('V', 799), 0, 3).substr(pack('V', 399), 0, 3);
    $frame = str_repeat("\0", 6).$size."\x64\0\0\0".substr($still, $position);
    $chunks = 'VP8X'.pack('V', 10)."\x02\0\0\0".$size;
    $chunks .= 'ANIM'.pack('V', 6).str_repeat("\0", 6);
    $chunks .= str_repeat('ANMF'.pack('V', \strlen($frame)).$frame, 2);
    $content = 'RIFF'.pack('V', \strlen($chunks) + 4).'WEBP'.$chunks;
    file_put_contents($path, $content);

    return $content;
  }
}
