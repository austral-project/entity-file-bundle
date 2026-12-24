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

namespace Austral\EntityFileBundle\File\Cropper;

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\ToolsBundle\AustralTools;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Austral Cropper.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class Cropper
{
  /**
   * @var Filesystem
   */
  protected Filesystem $filesystem;

  /**
   * Cropper constructor
   *
   * @param Image<T>   $image
   * @param Mapping<T> $mapping
   */
  public function __construct(protected Image $image, protected Mapping $mapping)
  {
    $this->filesystem = new Filesystem();
  }

  /**
   * @param FileInterface<T>     $object
   * @param string               $fieldname
   * @param string               $cropperKey
   * @param array<string, mixed> $cropperData
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function crop(FileInterface $object, string $fieldname, string $cropperKey, array $cropperData = []): self
  {
    /** @var FieldFileMapping<T>|null $fieldFileMapping */
    $fieldFileMapping = $this->mapping->getFieldsMappingByFieldname($object->getClassnameForMapping(), FieldFileMapping::class, $fieldname);
    if ($fieldFileMapping)
    {
      if (!$cropperData)
      {
        $cropperData = $fieldFileMapping->getCropperDataValue($object, $cropperKey);
      }
      $filePath = $fieldFileMapping->getObjectFilePath($object);
      $cropArea = $cropperData ? $this->cropArea($cropperData) : null;
      if ($cropArea && $filePath && AustralTools::isImage($filePath) && !Image::isAnimatedWebp($filePath))
      {
        $this->image->open($filePath);

        $rotate = 0;
        $flip = null;

        $this->image->crop(
          $cropArea['naturalWidth'],
          $cropArea['naturalHeight'],
          $cropArea['left'],
          $cropArea['top'],
          $cropArea['width'],
          $cropArea['height'],
          $rotate,
          $flip
        );

        $originalFilename = pathinfo($filePath, PATHINFO_FILENAME);
        $filePathSave = AustralTools::join(
          $fieldFileMapping->getFilePathDir(),
          $originalFilename."__CROP__{$cropperKey}.".$this->image->getExtension()
        );
        $generateOtherFormat = ['webp'];
        foreach ($generateOtherFormat as $format)
        {
          $savePathWidthFormat = AustralTools::join(
            $fieldFileMapping->getFilePathDir(),
            $originalFilename."__CROP__{$cropperKey}.".$format
          );
          if (file_exists($savePathWidthFormat) && is_file($savePathWidthFormat))
          {
            $this->filesystem->remove($savePathWidthFormat);
          }
        }
        $this->image->save($filePathSave, $generateOtherFormat);
      }
    }

    return $this;
  }

  /**
   * Area to crop in the pixels of the original image, from the measures of cropper.js in the pixels of the screen.
   *
   * The measures of cropper.js are decimal numbers: they are only rounded after the zoom, then kept inside the image.
   *
   * @param array<string, mixed> $cropperData
   *
   * @return array{naturalWidth: int, naturalHeight: int, left: int, top: int, width: int, height: int}|null null: nothing to crop
   */
  protected function cropArea(array $cropperData): ?array
  {
    $cropBoxData = AustralTools::valueByKey($cropperData, 'cropBoxData', []);
    $canvasData = AustralTools::valueByKey($cropperData, 'cropCanvas', []);
    $imageData = AustralTools::valueByKey($cropperData, 'imageData', []);

    $naturalWidth = (int) AustralTools::valueByKey($imageData, 'naturalWidth', 0);
    $naturalHeight = (int) AustralTools::valueByKey($imageData, 'naturalHeight', 0);
    $imageWidth = (float) AustralTools::valueByKey($imageData, 'width', 0);
    $cropBoxWidth = (float) AustralTools::valueByKey($cropBoxData, 'width', 0);
    $cropBoxHeight = (float) AustralTools::valueByKey($cropBoxData, 'height', 0);
    if ($naturalWidth <= 0 || $naturalHeight <= 0 || $imageWidth <= 0 || $cropBoxWidth <= 0 || $cropBoxHeight <= 0)
    {
      return null;
    }

    $coeffZoom = $naturalWidth / $imageWidth;
    $positionX = (float) AustralTools::valueByKey($cropBoxData, 'left', 0) - (float) AustralTools::valueByKey($canvasData, 'left', 0);
    $positionY = (float) AustralTools::valueByKey($cropBoxData, 'top', 0) - (float) AustralTools::valueByKey($canvasData, 'top', 0);

    $left = (int) min(max(round($positionX * $coeffZoom), 0), $naturalWidth - 1);
    $top = (int) min(max(round($positionY * $coeffZoom), 0), $naturalHeight - 1);

    return [
      'naturalWidth' => $naturalWidth,
      'naturalHeight' => $naturalHeight,
      'left' => $left,
      'top' => $top,
      'width' => (int) min(max(round($cropBoxWidth * $coeffZoom), 1), $naturalWidth - $left),
      'height' => (int) min(max(round($cropBoxHeight * $coeffZoom), 1), $naturalHeight - $top),
    ];
  }
}
