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

namespace Austral\EntityFileBundle\Security;

use Austral\Contracts\File\FileInterface;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;

/**
 * Austral Private File.
 *
 * Subject of the vote on PrivateFileVoter::ATTRIBUTE (AUSTRAL_FILE_ACCESS) before FileController sends a file of a
 * private field: the entity, the field and its mapping, and for a thumbnail the type (original or cropper key), the
 * mode, the width and the height asked (all null for a download).
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final readonly class PrivateFile
{
  /**
   * PrivateFile constructor
   *
   * @param FileInterface<T>    $object
   * @param string              $fieldname
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param string|null         $type             Thumbnail: "original" or the key of a cropper; null for a download
   * @param string|null         $mode             Thumbnail: mode asked; null for a download
   * @param int|null            $width            Thumbnail: width asked
   * @param int|null            $height           Thumbnail: height asked
   */
  public function __construct(
    public FileInterface $object,
    public string $fieldname,
    public FieldFileMapping $fieldFileMapping,
    public ?string $type = null,
    public ?string $mode = null,
    public ?int $width = null,
    public ?int $height = null,
  ) {
  }

  /**
   * Whether the file is asked as a download (no thumbnail parameters).
   *
   * @return bool
   */
  public function isDownload(): bool
  {
    return null === $this->type;
  }
}
