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

namespace Austral\EntityFileBundle\File\Upload;

use Austral\Contracts\Entity\EntityInterface;
use Austral\Contracts\File\CropperInterface;
use Austral\Contracts\File\FileInterface;
use Austral\Contracts\Translate\TranslateChildInterface;
use Austral\Contracts\Translate\TranslateMasterInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Exception\TooManyPixelsException;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Link\ObjectIdentifier;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\ToolsBundle\AustralTools;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Austral File Uploads services.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class FileUploader
{
  /**
   * @var Request|null
   */
  protected ?Request $request = null;

  /**
   * @var Filesystem
   */
  protected Filesystem $filesystem;

  /**
   * @var AsciiSlugger
   */
  protected AsciiSlugger $slugger;

  /**
   * UploadFiles constructor.
   *
   * @param Mapping<T>               $mapping
   * @param Cropper<T>               $cropper
   * @param CropperConfiguration     $cropperConfiguration
   * @param Image<T>                 $image
   * @param TranslatorInterface|null $translator           Translates the error of a required file
   * @param PendingFileRegistry|null $pendingFiles         Deletes a replaced file after the save of its entity; without
   *                                                       it, the replaced file is deleted at once
   */
  public function __construct(
    protected Mapping $mapping,
    protected Cropper $cropper,
    protected CropperConfiguration $cropperConfiguration,
    protected Image $image,
    protected ?TranslatorInterface $translator = null,
    protected ?PendingFileRegistry $pendingFiles = null,
  ) {
    $this->filesystem = new Filesystem();
    $this->slugger = new AsciiSlugger();
  }

  /**
   * setRequest
   *
   * @param RequestStack $request
   *
   * @return $this
   */
  public function setRequest(RequestStack $request): static
  {
    $this->request = $request->getCurrentRequest();

    return $this;
  }

  /**
   * Adds an error, already translated (file.errors.required, domain validators), to each required field without file.
   *
   * @param FormInterface<mixed> $form
   * @param FileInterface<T>     $object
   *
   * @return bool
   *
   * @throws \Exception
   */
  public function validateRequiredFiles(FormInterface $form, FileInterface $object): bool
  {
    $uploadedFiles = $object->getUploadFiles();
    $requiredFileSuccess = true;

    /**
     * @var FieldFileMapping<T> $fieldFileMapping
     */
    foreach ($this->mapping->getFieldsMappingByClass($object->getClassnameForMapping(), FieldFileMapping::class) as $fieldFileMapping)
    {
      if ($fieldFileMapping->uploadParameters->isRequired && !$fieldFileMapping->getObjectFilePath($object))
      {
        // A file field that is not in this form (not visible for the user, or not declared) cannot be filled here.
        if ($fieldFileMapping->getFieldname() && $form->has($fieldFileMapping->getFieldname()) && (!array_key_exists($fieldFileMapping->getFieldname(), $uploadedFiles) || !($uploadedFiles[$fieldFileMapping->getFieldname()] instanceof UploadedFile)))
        {
          $requiredFileSuccess = false;
          $form->get($fieldFileMapping->getFieldname())->addError(new FormError($this->translator?->trans('file.errors.required', [], 'validators') ?? 'This file is required.'));
        }
      }
    }

    return $requiredFileSuccess;
  }

  /**
   * Adds an error, already translated (file.errors.tooManyPixels, domain validators), to each field whose sent picture
   * is above the maximum number of pixels (austral_entity_file.max_pixels): read from the header, never decoded.
   *
   * @param FormInterface<mixed> $form
   * @param FileInterface<T>     $object
   *
   * @return bool
   *
   * @throws \Exception
   */
  public function validateImageSizes(FormInterface $form, FileInterface $object): bool
  {
    $success = true;
    foreach ($object->getUploadFiles() as $fieldname => $uploadedFile)
    {
      if (!$uploadedFile instanceof UploadedFile || !\is_string($fieldname) || !$form->has($fieldname))
      {
        continue;
      }
      try
      {
        $this->image->checkPixels($uploadedFile->getPathname());
      }
      catch (TooManyPixelsException $exception)
      {
        $success = false;
        $parameters = ['{{ width }}' => (string) $exception->getWidth(), '{{ height }}' => (string) $exception->getHeight(), '{{ max_pixels }}' => (string) $exception->getMaxPixels()];
        $message = $this->translator?->trans('file.errors.tooManyPixels', $parameters, 'validators')
          ?? strtr('The picture is too large ({{ width }} x {{ height }} pixels). The maximum is {{ max_pixels }} pixels.', $parameters);
        $form->get($fieldname)->addError(new FormError($message));
      }
    }

    return $success;
  }

  /**
   * @param FormInterface<mixed> $form
   * @param FileInterface<T>     $object
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function uploadFiles(FormInterface $form, FileInterface $object): self
  {
    /**
     * @var FieldFileMapping<T> $fieldFileMapping
     */
    foreach ($this->mapping->getFieldsMappingByClass($object->getClassnameForMapping(), FieldFileMapping::class) as $fieldFileMapping)
    {
      if ($fieldFileMapping->getFieldname() && array_key_exists($fieldFileMapping->getFieldname(), $object->getUploadFiles()))
      {
        if ($object->getUploadFiles()[$fieldFileMapping->getFieldname()] instanceof UploadedFile)
        {
          $this->uploadFile($fieldFileMapping, $object, $object->getUploadFiles()[$fieldFileMapping->getFieldname()]);
        }
      }

      $this->generateCrop($fieldFileMapping, $object);

      if ($fieldFileMapping->getFieldname() && array_key_exists($fieldFileMapping->getFieldname(), $object->getDeleteFiles()))
      {
        if ($object->getDeleteFiles()[$fieldFileMapping->getFieldname()] && !$fieldFileMapping->uploadParameters->isRequired)
        {
          // the file, its WebP copy, its croppings and its thumbnails are deleted after the save of the entity
          $this->replaceFile($fieldFileMapping, $object);
        }
      }
    }

    return $this;
  }

  /**
   * generateCrop
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param FileInterface<T>    $object
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function generateCrop(FieldFileMapping $fieldFileMapping, FileInterface $object): static
  {
    if (method_exists($object, 'getGenerateCropperByKey') && $fieldFileMapping->croppers)
    {
      if ($fieldFileMapping->getFieldname() && array_key_exists($fieldFileMapping->getFieldname(), $object->getGenerateCropperByKey()))
      {
        foreach ($object->getGenerateCropperByKey()[$fieldFileMapping->getFieldname()] as $cropperKey => $value)
        {
          // the keys are sent by the form: only the croppers of the field are known
          $cropperKey = (string) $cropperKey;
          if (!$fieldFileMapping->getCropperByName($cropperKey))
          {
            continue;
          }
          $this->cropper->crop($object, $fieldFileMapping->getFieldname(), $cropperKey, $fieldFileMapping->getCropperDataValue($object, $cropperKey));
          $this->deleteThumbnails($fieldFileMapping, $object, $cropperKey);
        }
      }
    }

    return $this;
  }

  /**
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $objectSource
   * @param EntityInterface<T>  $objectDestination
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function copyFilename(FieldFileMapping $fieldFileMapping, EntityInterface $objectSource, EntityInterface $objectDestination): self
  {
    if ($filenameSource = $fieldFileMapping->getObjectValue($objectSource))
    {
      $pathInfo = pathinfo($filenameSource);
      $originalFilenameValues = explode('__UNIQID__', $filenameSource);
      $filenameDestination = AustralTools::valueByKey($originalFilenameValues, 0, $filenameSource).
        self::uniqueSuffix().'.'.
        AustralTools::valueByKey($pathInfo, 'extension');
      $fieldFileMapping->setObjectValue($objectDestination, null, $filenameDestination);
    }

    return $this;
  }

  /**
   * Copies the file of a field. Nothing is copied when the value of one of the objects points outside of the folder of
   * the field.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $objectSource
   * @param EntityInterface<T>  $objectDestination
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function copyFile(FieldFileMapping $fieldFileMapping, EntityInterface $objectSource, EntityInterface $objectDestination): self
  {
    if ($filenameSource = $fieldFileMapping->getObjectValue($objectSource))
    {
      $filesystem = new Filesystem();
      $uploadsPath = AustralTools::join(
        $fieldFileMapping->path->upload,
        $fieldFileMapping->getFieldname()
      );
      $pathSource = AustralTools::join($uploadsPath, $filenameSource);

      $filenameDestination = $fieldFileMapping->getObjectValue($objectDestination);
      $pathDestination = AustralTools::join($uploadsPath, $filenameDestination);

      if (file_exists($pathSource) && is_file($pathSource) && FieldFileMapping::isPathInside($pathSource, $uploadsPath) && FieldFileMapping::isPathInside($pathDestination, $uploadsPath))
      {
        $filesystem->copy($pathSource, $pathDestination);
        if (AustralTools::isImage($pathSource) && 'svg' != AustralTools::extension($pathSource) && !Image::isAnimatedWebp($pathSource))
        {
          $this->image->open($pathDestination)->autoRotate()->save($pathDestination, ['webp']);
        }
      }
    }

    return $this;
  }

  /**
   * Stores a sent file in the field. The former file, its WebP copy, its croppings and its thumbnails are deleted after
   * the save of the entity (PendingFileRegistry), and the new file is removed if the entity is never saved. The data of
   * the croppings made on the former picture are removed (resetCroppings()).
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param FileInterface<T>    $object
   * @param UploadedFile        $uploadedFile
   *
   * @return $this
   *
   * @throws \LogicException        when the field is translated and the entity has translations, but none in its current language
   * @throws TooManyPixelsException when the picture is above the maximum number of pixels (the file is not moved)
   * @throws \Exception             when the picture cannot be processed (the moved file is deleted)
   */
  public function uploadFile(FieldFileMapping $fieldFileMapping, FileInterface $object, UploadedFile $uploadedFile): self
  {
    $this->checkCurrentTranslation($fieldFileMapping, $object);
    $this->image->checkPixels($uploadedFile->getPathname());
    $uploadsPath = AustralTools::join(
      $fieldFileMapping->path->upload,
      $fieldFileMapping->getFieldname()
    );
    $originalFilename = pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME);
    $safeFilename = $this->slugger->slug($originalFilename)->lower()->toString();
    $filename = $safeFilename.self::uniqueSuffix().'.'.($uploadedFile->guessExtension() ?? $uploadedFile->guessClientExtension());
    $uploadedFile->move(
      $uploadsPath,
      $filename
    );
    $object->setUploadFileByFieldname($fieldFileMapping->getFieldname(), null);
    $filePath = AustralTools::join($uploadsPath, $filename);
    try
    {
      if (AustralTools::isImage($filename) && 'svg' != AustralTools::extension($filePath) && !Image::isAnimatedWebp($filePath))
      {
        $this->image->open($filePath)->autoRotate()->save($filePath, ['webp']);
      }
    }
    catch (\Throwable $exception)
    {
      // no file without owner in the folder of the field
      $this->filesystem->remove([$filePath, AustralTools::join($uploadsPath, pathinfo($filename, PATHINFO_FILENAME).'.webp')]);

      throw $exception;
    }
    $this->replaceFile($fieldFileMapping, $object, $filename, $filePath, $uploadsPath);
    $this->resetCroppings($fieldFileMapping, $object);

    return $this;
  }

  /**
   * The croppings of the field made on its former picture are removed: only those made on the new file are kept, the
   * ones to generate (generateCropperByKey, sent by the form with the file).
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param FileInterface<T>    $object
   *
   * @return void
   */
  protected function resetCroppings(FieldFileMapping $fieldFileMapping, FileInterface $object): void
  {
    $fieldname = $fieldFileMapping->getFieldname();
    if (!$object instanceof CropperInterface || null === $fieldname)
    {
      return;
    }
    $cropperData = $object->getCropperData();
    if (!\array_key_exists($fieldname, $cropperData))
    {
      return;
    }
    $generated = $object->getGenerateCropperByKey()[$fieldname] ?? [];
    $kept = \is_array($cropperData[$fieldname]) && \is_array($generated) ? array_intersect_key($cropperData[$fieldname], $generated) : [];
    if ($kept)
    {
      $cropperData[$fieldname] = $kept;
    }
    else
    {
      unset($cropperData[$fieldname]);
    }
    $object->setCropperData($cropperData);
  }

  /**
   * Replaces the file of a field by a new one, or deletes it (filename null). The former file, its WebP copy, its
   * croppings and its thumbnails are deleted after the save of the entity when the registry of pending files is set,
   * at once otherwise. A file used by another translation is kept.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object           Entity (its current translation for a translated field) or translation
   * @param string|null         $filename         Stored name of the new file, null to delete the file
   * @param string|null         $filePath         Path of the new file
   * @param string|null         $uploadsPath
   *
   * @return void
   *
   * @throws \Exception
   */
  protected function replaceFile(FieldFileMapping $fieldFileMapping, EntityInterface $object, ?string $filename = null, ?string $filePath = null, ?string $uploadsPath = null): void
  {
    $replacedValue = $fieldFileMapping->getObjectValue($object);
    $removals = [...$this->detachFile($fieldFileMapping, $object, $uploadsPath), ...$this->thumbnailPaths($fieldFileMapping, $object)];
    if (null !== $filename)
    {
      $fieldFileMapping->setObjectValue($object, null, $filename);
    }
    $fieldname = $fieldFileMapping->getFieldname();
    if (null === $this->pendingFiles || null === $fieldname)
    {
      $this->removePaths($removals);

      return;
    }
    // the value read again: a setter of the application may change it
    $value = $fieldFileMapping->getObjectValue($object);
    $this->pendingFiles->replace($this->valueHolder($fieldFileMapping, $object), $fieldname, \is_string($value) ? $value : null, $filePath, $removals, \is_string($replacedValue) ? $replacedValue : null);
  }

  /**
   * The object that stores the value of the field: the current translation of the entity for a translated field.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object
   *
   * @return object
   */
  protected function valueHolder(FieldFileMapping $fieldFileMapping, EntityInterface $object): object
  {
    if ($object instanceof TranslateMasterInterface && $fieldFileMapping->isTranslated() && ($translate = $object->getTranslateCurrent()))
    {
      return $translate;
    }

    return $object;
  }

  /**
   * Refuses to write a translated field in a language without translation: the name of the file would be lost. An
   * entity without any translation is accepted, its first one is created by the write. Public so that a caller can
   * check it before preparing the file (RemoteFileImporter, before the download).
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object
   *
   * @return void
   *
   * @throws \LogicException when the entity has translations, but none in its current language
   */
  public function checkCurrentTranslation(FieldFileMapping $fieldFileMapping, EntityInterface $object): void
  {
    if (!$object instanceof TranslateMasterInterface || !$fieldFileMapping->isTranslated())
    {
      return;
    }
    $translate = $object->getTranslateCurrent();
    if ($translate && !$object->getTranslates()->contains($translate))
    {
      $language = $object->getLanguageCurrent();
      throw new \LogicException(sprintf('The file of the field "%s" of "%s" cannot be saved: %s. Choose an existing language with setCurrentLanguage(), or add the translation before the upload.', $fieldFileMapping->getFieldname(), $object::class, $language ? sprintf('the entity has no translation in the language "%s"', $language) : 'no language is chosen'));
    }
  }

  /**
   * Deletes the file of a field, its webp copy and its croppings, and empties the field. The file is kept when another
   * translation of the entity uses it, or when the value points outside of the folder of the field. The deletion is
   * immediate: FileUploader::uploadFile() and the deletion asked by the form wait for the save of the entity.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object           Entity (its current translation for a translated field) or translation
   * @param string|null         $uploadsPath
   *
   * @return $this
   *
   * @throws \Exception
   */
  public function deleteFileByFieldname(FieldFileMapping $fieldFileMapping, EntityInterface $object, ?string $uploadsPath = null): self
  {
    $this->removePaths($this->detachFile($fieldFileMapping, $object, $uploadsPath));

    return $this;
  }

  /**
   * Empties the field and returns the paths of its file, its webp copy and its croppings, without deleting them. No
   * path when another translation of the entity uses the file, or when the value points outside of the folder of the
   * field.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object           Entity (its current translation for a translated field) or translation
   * @param string|null         $uploadsPath
   *
   * @return list<string>
   *
   * @throws \Exception
   */
  public function detachFile(FieldFileMapping $fieldFileMapping, EntityInterface $object, ?string $uploadsPath = null): array
  {
    if (!$uploadsPath)
    {
      $uploadsPath = AustralTools::join(
        $fieldFileMapping->path->upload,
        $fieldFileMapping->getFieldname()
      );
    }

    $value = $fieldFileMapping->getObjectValue($object);
    if (!$value)
    {
      return [];
    }
    $fieldFileMapping->setObjectValue($object, null);
    if ($this->isUsedByAnotherTranslation($fieldFileMapping, $object, $value))
    {
      return [];
    }
    $oldFilePath = AustralTools::join($uploadsPath, $value);
    if (!FieldFileMapping::isPathInside($oldFilePath, $uploadsPath))
    {
      return [];
    }
    $oldFilename = pathinfo($oldFilePath, PATHINFO_FILENAME);
    $paths = [$oldFilePath, AustralTools::join($uploadsPath, "{$oldFilename}.webp")];
    // the croppers of the field, and those of the cropping data (the configuration may have changed)
    $cropperKeys = array_keys($fieldFileMapping->croppers->croppers ?? []);
    if (method_exists($object, 'getCropperDataByFilename'))
    {
      $cropperKeys = array_unique([...$cropperKeys, ...array_keys($object->getCropperDataByFilename($fieldFileMapping->getFieldname()))]);
    }
    $extension = pathinfo($oldFilePath, PATHINFO_EXTENSION);
    foreach ($cropperKeys as $cropperKey)
    {
      $paths[] = AustralTools::join($uploadsPath, "{$oldFilename}__CROP__{$cropperKey}.{$extension}");
      $paths[] = AustralTools::join($uploadsPath, "{$oldFilename}__CROP__{$cropperKey}.webp");
    }

    return array_values(array_filter($paths, static fn (string $path): bool => is_file($path) && FieldFileMapping::isPathInside($path, $uploadsPath)));
  }

  /**
   * Removes files and folders.
   *
   * @param list<string> $paths
   *
   * @return void
   */
  protected function removePaths(array $paths): void
  {
    foreach ($paths as $path)
    {
      if (file_exists($path))
      {
        $this->filesystem->remove($path);
      }
    }
  }

  /**
   * Whether another translation of the entity has the same file in the field (data of the 3.1, copy of a translation).
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object           Entity or translation
   * @param string              $value            Stored name of the file
   *
   * @return bool
   */
  protected function isUsedByAnotherTranslation(FieldFileMapping $fieldFileMapping, EntityInterface $object, string $value): bool
  {
    $master = $object instanceof TranslateChildInterface ? $object->getMaster() : $object;
    if (!$master instanceof TranslateMasterInterface || !$fieldFileMapping->isTranslated())
    {
      return false;
    }
    $translate = $object instanceof TranslateChildInterface ? $object : $master->getTranslateCurrent();
    foreach ($master->getTranslates() as $otherTranslate)
    {
      if ($otherTranslate !== $translate && $fieldFileMapping->getObjectValue($otherTranslate) === $value)
      {
        return true;
      }
    }

    return false;
  }

  /**
   * Deletes the thumbnails of a field. For a translated field: those of the language shown, and those of the former
   * folder without language. A sub-folder that is not inside the folder of the thumbnails of the field, or a folder
   * of the entity that is not inside the folder of the thumbnails, is ignored.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object           Entity (its current translation for a translated field) or translation
   * @param string|null         $subDir
   *
   * @return $this
   */
  public function deleteThumbnails(FieldFileMapping $fieldFileMapping, EntityInterface $object, ?string $subDir = null): self
  {
    $this->removePaths($this->thumbnailPaths($fieldFileMapping, $object, $subDir));

    return $this;
  }

  /**
   * The folders (and webp files) of the thumbnails of a field, without deleting them: those deleted by
   * FileUploader::deleteThumbnails().
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   * @param EntityInterface<T>  $object           Entity (its current translation for a translated field) or translation
   * @param string|null         $subDir
   *
   * @return list<string>
   */
  public function thumbnailPaths(FieldFileMapping $fieldFileMapping, EntityInterface $object, ?string $subDir = null): array
  {
    $paths = [];
    foreach (array_unique([ObjectIdentifier::build($fieldFileMapping, $object), ObjectIdentifier::id($object)]) as $identifier)
    {
      $thumbnailPath = AustralTools::join(
        $fieldFileMapping->path->thumbnail,
        $identifier,
        $fieldFileMapping->getFieldname()
      );
      if ($subDir)
      {
        $fieldThumbnailPath = $thumbnailPath;
        $thumbnailPath = AustralTools::join($fieldThumbnailPath, $subDir);
        if (!FieldFileMapping::isPathInside($fieldThumbnailPath, $fieldFileMapping->path->thumbnail) || !FieldFileMapping::isPathInside($thumbnailPath, $fieldThumbnailPath))
        {
          continue;
        }
      }
      elseif (!FieldFileMapping::isPathInside($thumbnailPath, $fieldFileMapping->path->thumbnail))
      {
        continue;
      }
      $paths[] = $thumbnailPath;
      $thumbnailPathByFieldname = pathinfo($thumbnailPath, PATHINFO_FILENAME);
      $paths[] = AustralTools::join($thumbnailPath, "{$thumbnailPathByFieldname}.webp");
    }

    return $paths;
  }

  /**
   * uniqueSuffix
   *
   * Suffix of a file name: the separator __UNIQID__ (read by FieldFileMapping) and 16 random hexadecimal characters.
   *
   * @return string
   *
   * @throws \Random\RandomException when no source of randomness is available
   */
  private static function uniqueSuffix(): string
  {
    return '__UNIQID__'.bin2hex(random_bytes(8));
  }
}
