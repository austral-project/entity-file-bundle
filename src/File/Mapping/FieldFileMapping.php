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

namespace Austral\EntityFileBundle\File\Mapping;

use Austral\Contracts\Entity\EntityInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Mapping\FieldMapping;
use Austral\EntityBundle\Mapping\FieldMappingInterface;
use Austral\EntityFileBundle\Attribute as AustralFile;
use Austral\ToolsBundle\AustralTools;
use Symfony\Component\Filesystem\Path;

/**
 * Austral FieldFileMapping.
 *
 * @template T of object
 *
 * @extends FieldMapping<T>
 *
 * @implements FieldMappingInterface<T>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
final class FieldFileMapping extends FieldMapping implements FieldMappingInterface
{
  /**
   * @var AustralFile\UploadParameters
   */
  public AustralFile\UploadParameters $uploadParameters;

  /**
   * @var AustralFile\Path
   */
  public AustralFile\Path $path;

  /**
   * @var AustralFile\ImageSize|null
   */
  public ?AustralFile\ImageSize $imageSize = null;

  /**
   * @var AustralFile\Croppers<T>|null
   */
  public ?AustralFile\Croppers $croppers = null;

  /**
   * FieldFileMapping constructor
   *
   * @param AustralFile\UploadParameters $uploadParameters
   * @param AustralFile\Path             $path
   * @param AustralFile\ImageSize|null   $imageSize
   * @param AustralFile\Croppers<T>|null $croppers
   */
  public function __construct(
    AustralFile\UploadParameters $uploadParameters,
    AustralFile\Path $path,
    ?AustralFile\ImageSize $imageSize = null,
    ?AustralFile\Croppers $croppers = null
  ) {
    $this->uploadParameters = $uploadParameters;
    $this->path = $path;
    $this->imageSize = $imageSize;
    $this->croppers = $croppers;
  }

  /**
   * @return string
   */
  public function getSlugger(): string
  {
    return $this->entityMapping->slugger ?? '';
  }

  /**
   * Whether the field belongs to the translation of the entity: a translated entity that does not have the property
   * itself. Its accessors are not looked at, an entity can have getImage() to read its current translation.
   *
   * @return bool
   */
  public function isTranslated(): bool
  {
    $entityClass = $this->entityMapping?->entityClass;
    $fieldname = $this->getFieldname();

    return null !== $entityClass
      && null !== $fieldname
      && is_a($entityClass, TranslateMasterInterface::class, true)
      && !property_exists($entityClass, $fieldname);
  }

  /**
   * @param EntityInterface<T> $object
   * @param bool               $reel
   * @param string|null        $default
   *
   * @return string|null
   *
   * @throws \Exception
   */
  protected function getEntityFileValue(EntityInterface $object, bool $reel = true, ?string $default = null): ?string
  {
    $valueKey = $reel ? $this->uploadParameters->keyname : ($this->uploadParameters->virtualNameField ?? $this->uploadParameters->keyname);
    $value = $valueKey ? $object->getValueByFieldname($valueKey) : null;

    return $value ?: $default;
  }

  /**
   * @param EntityInterface<T> $object
   *
   * @return string|null
   *
   * @throws \Exception
   */
  public function getObjectFilePath(EntityInterface $object): ?string
  {
    $filePath = null;
    $pathDir = $this->getFilePathDir();
    if (($value = $this->getEntityFileValue($object)) && $pathDir)
    {
      $filePath = AustralTools::join(
        $pathDir,
        $value
      );
    }

    // a value of the database never reads a file outside of the folder of the field
    return ($filePath && file_exists($filePath) && is_file($filePath) && self::isPathInside($filePath, $pathDir)) ? $filePath : null;
  }

  /**
   * Whether the files of the field are stored in the private folder (austral_entity_file.private.path).
   *
   * @return bool
   */
  public function isPrivate(): bool
  {
    return $this->uploadParameters->isPrivate();
  }

  /**
   * Whether a path stays strictly under a folder: ".." segments resolved, then the symbolic links when both exist.
   * A value read from the database or from a URL must never build a path outside of the storage of the field.
   *
   * @param string $path
   * @param string $directory
   *
   * @return bool
   */
  public static function isPathInside(string $path, string $directory): bool
  {
    if ('' === $path || '' === $directory || str_contains($path, "\0") || !Path::isAbsolute($path) || !Path::isAbsolute($directory))
    {
      return false;
    }
    $canonicalPath = Path::canonicalize($path);
    $canonicalDirectory = Path::canonicalize($directory);
    if ($canonicalPath === $canonicalDirectory || !Path::isBasePath($canonicalDirectory, $canonicalPath))
    {
      return false;
    }

    $realPath = file_exists($canonicalPath) ? realpath($canonicalPath) : false;
    $realDirectory = file_exists($canonicalDirectory) ? realpath($canonicalDirectory) : false;
    if (false !== $realPath && false !== $realDirectory)
    {
      return str_starts_with($realPath, rtrim($realDirectory, '/').'/');
    }

    return true;
  }

  /**
   * @return string
   */
  public function getFilePathDir(): string
  {
    return AustralTools::join(
      $this->path->upload,
      $this->uploadParameters->keyname
    );
  }

  /**
   * @param EntityInterface<T> $object
   * @param bool               $reel
   *
   * @return ?string
   *
   * @throws \Exception
   */
  public function getFilename(EntityInterface $object, bool $reel = false): ?string
  {
    if (!$reel)
    {
      $value = $this->getEntityFileValue($object, $reel, $this->getEntityFileValue($object));
    }
    else
    {
      $value = $this->getEntityFileValue($object);
    }
    if ($value)
    {
      preg_match("/(.*)__UNIQID__.*(\..*)/", $value, $matches);
      if (3 == count($matches))
      {
        return $matches[1].$matches[2];
      }

      return $value;
    }

    return null;
  }

  /**
   * @param EntityInterface<T> $object
   *
   * @return string|null
   *
   * @throws \Exception
   */
  public function getFilenameWithoutExtension(EntityInterface $object): ?string
  {
    return $this->getFilename($object) ? pathinfo($this->getFilename($object), PATHINFO_FILENAME) : null;
  }

  /**
   * @param EntityInterface<T> $object
   *
   * @return string|null
   *
   * @throws \Exception
   */
  public function getFilenameExtension(EntityInterface $object): ?string
  {
    return $this->getEntityFileValue($object) ? pathinfo($this->getEntityFileValue($object), PATHINFO_EXTENSION) : null;
  }

  /**
   * @param string $cropperKey
   *
   * @return AustralFile\Cropper<T>|null
   */
  public function getCropperByName(string $cropperKey): ?AustralFile\Cropper
  {
    return $this->croppers ? (array_key_exists($cropperKey, $this->croppers->croppers) ? $this->croppers->croppers[$cropperKey] : null) : null;
  }

  /**
   * @param EntityInterface<T> $object
   *
   * @return array<string, mixed>
   *
   * @throws \Exception
   */
  public function getCropperData(EntityInterface $object): array
  {
    $value = $object->getValueByFieldname('cropperData');

    return ($value && is_array($value)) ? $value : [];
  }

  /**
   * @param EntityInterface<T> $object
   * @param string             $cropperKey
   *
   * @return array<string, mixed>
   *
   * @throws \Exception
   */
  public function getCropperDataByFieldname(EntityInterface $object, string $cropperKey): array
  {
    if ($this->getCropperByName($cropperKey) && $this->getFieldname())
    {
      return array_key_exists($this->getFieldname(), $this->getCropperData($object)) ? $this->getCropperData($object)[$this->getFieldname()] : [];
    }

    return [];
  }

  /**
   * @param EntityInterface<T> $object
   * @param string             $cropperKey
   *
   * @return array<string, mixed>
   *
   * @throws \Exception
   */
  public function getCropperDataValue(EntityInterface $object, string $cropperKey): array
  {
    if ($cropper = $this->getCropperByName($cropperKey))
    {
      return array_key_exists($cropper->key, $this->getCropperDataByFieldname($object, $cropperKey)) ? $this->getCropperDataByFieldname($object, $cropperKey)[$cropper->key] : [];
    }

    return [];
  }
}
