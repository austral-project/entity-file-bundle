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
 * Attribute UploadParameters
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
final class UploadParameters extends AustralEntityAttribute implements EntityFileAttributeInterface
{
  /**
   * Files in the public folder, served by the web server (default).
   */
  public const string VISIBILITY_PUBLIC = 'public';

  /**
   * Files in the private folder (austral_entity_file.private.path), served by FileController after a vote.
   */
  public const string VISIBILITY_PRIVATE = 'private';

  /**
   * @var string
   */
  public string $configName;

  /**
   * @var bool
   */
  public bool $isRequired = false;

  /**
   * @var string[]
   */
  public array $mimeTypes = [];

  /**
   * @var string|null
   */
  public ?string $sizeMax = null;

  /**
   * Property of the name of the file shown to the visitor: an input of the modal of the editor of the file
   * (entity-file-bundle adds it to the form).
   *
   * @var string|null
   */
  public ?string $virtualNameField = null;

  /**
   * Property of the alternative text of the picture: an input of the modal of the editor of the file, for a picture
   * only (entity-file-bundle adds it to the form).
   *
   * @var string|null
   */
  public ?string $altField = null;

  /**
   * @var string
   */
  public string $errorMaxSize = 'file.errors.maxSize';

  /**
   * @var string
   */
  public string $errorMimeTypes = 'file.errors.mimeTypes';

  /**
   * Visibility of the files: self::VISIBILITY_PUBLIC or self::VISIBILITY_PRIVATE, null until the mapping applies the
   * rule of the configuration (uploads.<configName>.visibility, public without it).
   *
   * @var string|null
   */
  public ?string $visibility = null;

  /**
   * @param string             $configName
   * @param bool               $isRequired
   * @param array<int, string> $mimeTypes
   * @param string|null        $sizeMax
   * @param string|null        $virtualNameField
   * @param string|null        $visibility       public or private, null: the rule of the configuration
   * @param string|null        $altField         Property of the alternative text of the picture
   */
  public function __construct(
    string $configName,
    bool $isRequired = false,
    array $mimeTypes = [],
    ?string $sizeMax = null,
    ?string $virtualNameField = null,
    ?string $visibility = null,
    ?string $altField = null,
  ) {
    $this->configName = $configName;
    $this->isRequired = $isRequired;
    $this->mimeTypes = $mimeTypes;
    $this->sizeMax = $sizeMax;
    $this->virtualNameField = $virtualNameField;
    $this->altField = $altField;
    if (null !== $visibility)
    {
      $this->setVisibility($visibility);
    }
  }

  /**
   * Sets the visibility of the files.
   *
   * @param string $visibility
   *
   * @return $this
   *
   * @throws \InvalidArgumentException when the visibility is neither public nor private
   */
  public function setVisibility(string $visibility): self
  {
    if (!\in_array($visibility, [self::VISIBILITY_PUBLIC, self::VISIBILITY_PRIVATE], true))
    {
      throw new \InvalidArgumentException(\sprintf('Unknown visibility "%s" of the upload parameters "%s": expected "%s" or "%s".', $visibility, $this->configName, self::VISIBILITY_PUBLIC, self::VISIBILITY_PRIVATE));
    }
    $this->visibility = $visibility;

    return $this;
  }

  /**
   * Whether the files are stored in the private folder.
   *
   * @return bool
   */
  public function isPrivate(): bool
  {
    return self::VISIBILITY_PRIVATE === $this->visibility;
  }

  /**
   * Type of the file: "picture" when every MIME type accepted is an image, "file" otherwise.
   *
   * @return string
   */
  public function getTypeFile(): string
  {
    $typeFile = $this->mimeTypes ? 'picture' : 'file';
    foreach ($this->mimeTypes as $mimeType)
    {
      if (!str_contains($mimeType, 'image/'))
      {
        $typeFile = 'file';
      }
    }

    return $typeFile;
  }
}
