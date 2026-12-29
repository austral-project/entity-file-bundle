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

namespace Austral\EntityFileBundle\File\Image;

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Link\ObjectIdentifier;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\ToolsBundle\AustralTools;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Austral Image Render.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class ImageRender
{
  /**
   * Maximum width and height of a thumbnail asked by a URL, in pixels.
   */
  public const int MAX_DIMENSION = 4000;

  /**
   * @var Filesystem
   */
  protected Filesystem $filesystem;

  /**
   * ImageRender constructor.
   *
   * @param Mapping<T>           $mapping
   * @param Image<T>             $imageLib
   * @param UploadsConfiguration $uploadsConfiguration
   * @param Cropper<T>           $cropper
   * @param Compression          $compression
   */
  public function __construct(
    protected Mapping $mapping,
    protected Image $imageLib,
    protected UploadsConfiguration $uploadsConfiguration,
    protected Cropper $cropper,
    protected Compression $compression,
  ) {
    $this->filesystem = new Filesystem();
  }

  /**
   * Mapping of a file field, before any render (FileController checks the visibility of the field first).
   *
   * @param string $entityKey Class or slugger of the entity
   * @param string $fieldname
   *
   * @return FieldFileMapping<T>|null
   */
  public function getFieldFileMapping(string $entityKey, string $fieldname): ?FieldFileMapping
  {
    $fieldFileMapping = $this->mapping->getFieldsMappingByFieldname($entityKey, FieldFileMapping::class, $fieldname);

    return $fieldFileMapping instanceof FieldFileMapping ? $fieldFileMapping : null;
  }

  /**
   * Entity of a file, before any render (FileController votes on it for a private field).
   *
   * @param string      $entityKey Class or slugger of the entity
   * @param string      $id        Id of the entity, with the language for a translated field (ObjectIdentifier)
   * @param string|null $fieldname File field asked, needed to read the language in the id
   *
   * @return FileInterface<T>|null
   */
  public function getObject(string $entityKey, string $id, ?string $fieldname = null): ?FileInterface
  {
    $fieldFileMapping = null !== $fieldname ? $this->getFieldFileMapping($entityKey, $fieldname) : null;
    /** @var FileInterface<T>|null $object */
    $object = $fieldFileMapping ? ObjectIdentifier::find($this->mapping, $fieldFileMapping, $entityKey, $id) : $this->mapping->getObject($entityKey, $id);

    return $object instanceof FileInterface ? $object : null;
  }

  /**
   * @param string                $entityKey
   * @param string                $id        Id of the entity, with the language for a translated field
   * @param string                $fieldname
   * @param string                $type
   * @param string                $mode
   * @param int|null              $width
   * @param int|null              $height
   * @param string|null           $value
   * @param string|null           $extension
   * @param bool                  $force
   * @param FileInterface<T>|null $object    Entity already loaded (private field), loaded here when null
   * @param bool                  $render    false: only a thumbnail already on the disk is returned, nothing is computed
   *                                         nor written, $force is ignored
   *
   * @return string
   *
   * @throws \InvalidArgumentException when the thumbnail is not on the disk and $render is false, when a value of the
   *                                   URL is not a single path segment, when the width or the height is not between 1
   *                                   and MAX_DIMENSION, when the field, the entity or the file is not found, when a
   *                                   path leaves the storage of the field, or when the picture is above max_pixels
   *                                   (TooManyPixelsException) or is not a picture
   * @throws \Exception
   */
  public function initRender(string $entityKey, string $id, string $fieldname, string $type = 'original', string $mode = 'resize', ?int $width = null, ?int $height = null, ?string $value = null, ?string $extension = null, bool $force = false, ?FileInterface $object = null, bool $render = true): string
  {
    foreach (['id' => $id, 'fieldname' => $fieldname, 'type' => $type, 'mode' => $mode, 'value' => $value, 'extension' => $extension] as $segmentName => $segment)
    {
      if (!$this->isPathSegment($segment))
      {
        throw new \InvalidArgumentException("EntityFileBundle -> ImageRender : Invalid {$segmentName} in the URL");
      }
    }
    foreach (['width' => $width, 'height' => $height] as $dimensionName => $dimension)
    {
      if (null !== $dimension && 0 !== $dimension && ($dimension < 1 || $dimension > self::MAX_DIMENSION))
      {
        throw new \InvalidArgumentException(\sprintf('EntityFileBundle -> ImageRender : The %s must be between 1 and %d', $dimensionName, self::MAX_DIMENSION));
      }
    }

    $modeResize = null;
    if (str_contains($mode, 'resize'))
    {
      $modeResize = 'ratio';
      if (str_contains($mode, '-'))
      {
        [$mode, $modeResize] = explode('-', $mode);
      }
    }

    $cropperKey = null;
    if ('original' != $type)
    {
      $cropperKey = $type;
      $type = 'crop';
      if ('resize' !== $mode)
      {
        $mode = 'resize';
      }
    }

    $fieldFileMapping = $this->getFieldFileMapping($entityKey, $fieldname);
    if (!$fieldFileMapping)
    {
      throw new \InvalidArgumentException("EntityFileBundle -> ImageRender : Not file field {$fieldname} in {$entityKey}");
    }

    if (!$object && (!$value || !$extension))
    {
      /** @var FileInterface<T>|null $object */
      $object = ObjectIdentifier::find($this->mapping, $fieldFileMapping, $entityKey, $id);
    }
    if ($object && (!$value || !$extension))
    {
      $value = $value ?: $fieldFileMapping->getFilenameWithoutExtension($object);
      $extension = $extension ?: $fieldFileMapping->getFilenameExtension($object);
    }

    $imageThumbnailPathDir = AustralTools::join(
      $fieldFileMapping->path->thumbnail,
      $id,
      $fieldname,
      $cropperKey ?: $type,
      $mode.($modeResize ? "-{$modeResize}" : ''),
      "{$width}x{$height}"
    );
    $imageThumbnailPath = AustralTools::join($imageThumbnailPathDir, "{$value}.{$extension}");
    if (!FieldFileMapping::isPathInside($imageThumbnailPath, $fieldFileMapping->path->thumbnail))
    {
      throw new \InvalidArgumentException('EntityFileBundle -> ImageRender : The thumbnail path leaves the thumbnail folder of the field');
    }

    if (file_exists($imageThumbnailPath) && (!$force || !$render))
    {
      return $imageThumbnailPath;
    }
    if (!$render)
    {
      throw new \InvalidArgumentException('EntityFileBundle -> ImageRender : The thumbnail is not on the disk and cannot be rendered (address without valid signature)');
    }

    if (!$object)
    {
      /** @var FileInterface<T>|null $object */
      $object = ObjectIdentifier::find($this->mapping, $fieldFileMapping, $entityKey, $id);
      if (!$object)
      {
        throw new \InvalidArgumentException("EntityFileBundle -> ImageRender : Not object {$entityKey} -> id : {$id}");
      }
    }

    if (!$fileName = $object->getValueByFieldname($fieldname))
    {
      throw new \InvalidArgumentException("EntityFileBundle -> ImageRender : Not fieldname {$fieldname} in object {$entityKey} -> id : {$id}");
    }

    $reelFilePath = AustralTools::join(
      $fieldFileMapping->path->upload,
      $fieldname,
      $fileName
    );

    $originalExtension = $fieldFileMapping->getFilenameExtension($object);
    if ($originalExtension !== $extension)
    {
      $imageThumbnailPathSave = AustralTools::join(
        $imageThumbnailPathDir,
        $value.'.'.$originalExtension
      );
      // only the compression can create the extension asked, later: without it, the thumbnail is not computed again
      if (!$force && !$this->compression->isEnabled() && is_file($imageThumbnailPathSave))
      {
        return $imageThumbnailPathSave;
      }
    }
    else
    {
      $imageThumbnailPathSave = $imageThumbnailPath;
    }

    if ('crop' == $type && $fieldFileMapping->getCropperDataByFieldname($object, $cropperKey))
    {
      $fileNameWithoutExtension = pathinfo($reelFilePath, PATHINFO_FILENAME);
      $cropExtension = pathinfo($reelFilePath, PATHINFO_EXTENSION);
      $reelFilePath = AustralTools::join(
        $fieldFileMapping->path->upload,
        $fieldname,
        "{$fileNameWithoutExtension}__CROP__{$cropperKey}.{$cropExtension}"
      );
      if (!file_exists($reelFilePath))
      {
        $this->cropper->crop($object, $fieldname, $cropperKey);
      }
      if (!file_exists($reelFilePath))
      {
        $reelFilePath = AustralTools::join(
          $fieldFileMapping->path->upload,
          $fieldname,
          $fileName
        );
      }
    }

    if (!file_exists($reelFilePath) || !is_file($reelFilePath))
    {
      throw new \InvalidArgumentException(sprintf('EntityFileBundle -> ImageRender : File not found %s', $reelFilePath));
    }
    if (!FieldFileMapping::isPathInside($reelFilePath, $fieldFileMapping->getFilePathDir()) || !FieldFileMapping::isPathInside($imageThumbnailPathSave, $fieldFileMapping->path->thumbnail))
    {
      throw new \InvalidArgumentException('EntityFileBundle -> ImageRender : The file path leaves the storage of the field');
    }

    if ('svg' != AustralTools::extension($reelFilePath) && ($width || $height) && !Image::isAnimatedWebp($reelFilePath))
    {
      $image = $this->imageLib->open($reelFilePath);
      $image->autoRotate();
      if ('resize' === $mode)
      {
        $image->resize($width, $height, $modeResize);
      }
      else
      {
        // "o-ratio" and "i-ratio" (suffix added by Generator) act as "o" and "i"
        $image->thumbnail($width, $height, explode('-', $mode, 2)[0]);
      }
      // a WebP image is already the webp version
      $image->save($imageThumbnailPathSave, 'webp' === $originalExtension ? [] : ['webp']);
      if (!file_exists($imageThumbnailPath))
      {
        $imageThumbnailPath = $imageThumbnailPathSave;
      }
    }
    else
    {
      // the compression command decodes the picture too
      $this->imageLib->checkPixels($reelFilePath);
      $this->filesystem->copy($reelFilePath, $imageThumbnailPathSave);
      $this->compression->compress($imageThumbnailPathSave, ['webp']);
      $imageThumbnailPath = $reelFilePath;
    }

    return $imageThumbnailPath;
  }

  /**
   * Whether a value of the URL is a single path segment (null: not given): no folder separator, no "." or "..",
   * no control character and no "?", "%" or "#".
   *
   * @param string|null $segment
   *
   * @return bool
   */
  protected function isPathSegment(?string $segment): bool
  {
    if (null === $segment)
    {
      return true;
    }

    return '.' !== $segment && '..' !== $segment && 1 !== preg_match('/[\/\\\\?%#\x00-\x1f\x7f]/', $segment);
  }
}
