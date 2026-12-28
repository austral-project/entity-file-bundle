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

namespace Austral\EntityFileBundle\Listener;

use Austral\Contracts\File\CropperInterface;
use Austral\EntityBundle\EntityAttributes\EntityAttributes;
use Austral\EntityBundle\Event\EntityMappingEvent;
use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityFileBundle\Attribute as AustralFile;
use Austral\EntityFileBundle\Bridge\EntityTranslate\Entity\Traits\EntityFileCropperTranslateMasterTrait;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Configuration\ImageSizeConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\Entity\Traits\EntityFileCropperTrait;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\ToolsBundle\AustralTools;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Austral EntityAttribute Listener.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class EntityMappingListener
{
  /**
   * Default upload folder of a private field.
   */
  public const string PRIVATE_UPLOAD_PATH = '%austral_entity_file.private.path%/uploads/@entity_slugger_case@';

  /**
   * Default thumbnail folder of a private field.
   */
  public const string PRIVATE_THUMBNAIL_PATH = '%austral_entity_file.private.path%/thumbnail/@entity_slugger_case@';

  /**
   * Public folder of the project, where a private field must never store its files.
   */
  protected const string PUBLIC_PATH = '%kernel.project_dir%/%austral.file.public.path%';

  /**
   * @param ParameterBagInterface  $parameterBag
   * @param UploadsConfiguration   $uploadsConfiguration
   * @param CropperConfiguration   $cropperConfiguration
   * @param ImageSizeConfiguration $imageSizeConfiguration
   */
  public function __construct(
    protected ParameterBagInterface $parameterBag,
    protected UploadsConfiguration $uploadsConfiguration,
    protected CropperConfiguration $cropperConfiguration,
    protected ImageSizeConfiguration $imageSizeConfiguration,
  ) {
  }

  /**
   * @param EntityMappingEvent<T> $entityAttributeEvent
   *
   * @return void
   *
   * @throws \Exception
   */
  public function mapping(EntityMappingEvent $entityAttributeEvent): void
  {
    $initialiseEntitesAttributes = $entityAttributeEvent->getEntitiesAttributes();

    /**
     * @var EntityAttributes<T> $entityAttribute
     */
    foreach ($initialiseEntitesAttributes->all() as $entityAttribute)
    {
      $this->checkCropperInterface($entityAttribute->getClassname());
      foreach ($entityAttribute->getFieldsAttributes() as $fieldname => $attributes)
      {
        $attributesEnabled = [];
        foreach ($attributes as $attribute)
        {
          if (AustralTools::usedImplements($attribute, AustralFile\EntityFileAttributeInterface::class))
          {
            $attributesEnabled[$attribute->getClassname()] = $attribute;
          }
        }

        if (count($attributesEnabled) > 0)
        {
          if (!$entityMapping = $entityAttributeEvent->getMapping()->getEntityMapping($entityAttribute->getClassname()))
          {
            $entityMapping = new EntityMapping($entityAttribute->getClassname(), $entityAttribute->getSlugger());
          }
          if (!array_key_exists(AustralFile\UploadParameters::class, $attributesEnabled))
          {
            $attributesEnabled[AustralFile\UploadParameters::class] = new AustralFile\UploadParameters('default_image');
            $attributesEnabled[AustralFile\UploadParameters::class]->keyname = $fieldname;
          }
          if ($attributesEnabled[AustralFile\UploadParameters::class]->configName)
          {
            if (!$attributesEnabled[AustralFile\UploadParameters::class]->mimeTypes)
            {
              $attributesEnabled[AustralFile\UploadParameters::class]->mimeTypes = $this->uploadsConfiguration->get("{$attributesEnabled[AustralFile\UploadParameters::class]->configName}.mimeTypes", []);
            }
            if (!$attributesEnabled[AustralFile\UploadParameters::class]->sizeMax)
            {
              $attributesEnabled[AustralFile\UploadParameters::class]->sizeMax = $this->uploadsConfiguration->get("{$attributesEnabled[AustralFile\UploadParameters::class]->configName}.size.max", null);
            }
            if (!$attributesEnabled[AustralFile\UploadParameters::class]->isRequired)
            {
              $attributesEnabled[AustralFile\UploadParameters::class]->isRequired = $this->uploadsConfiguration->get("{$attributesEnabled[AustralFile\UploadParameters::class]->configName}.required", false);
            }
            // the attribute has no argument for the messages: the rule, then the default messages
            $attributesEnabled[AustralFile\UploadParameters::class]->errorMaxSize = $this->uploadsConfiguration->get("{$attributesEnabled[AustralFile\UploadParameters::class]->configName}.errors.maxSize") ?: 'file.errors.maxSize';
            $attributesEnabled[AustralFile\UploadParameters::class]->errorMimeTypes = $this->uploadsConfiguration->get("{$attributesEnabled[AustralFile\UploadParameters::class]->configName}.errors.mimeTypes") ?: 'file.errors.mimeTypes';
          }

          // visibility: the attribute, then the rule of the configuration, public without them
          if (null === $attributesEnabled[AustralFile\UploadParameters::class]->visibility)
          {
            $visibility = $attributesEnabled[AustralFile\UploadParameters::class]->configName
              ? $this->uploadsConfiguration->get("{$attributesEnabled[AustralFile\UploadParameters::class]->configName}.visibility", null)
              : null;
            $attributesEnabled[AustralFile\UploadParameters::class]->setVisibility(\is_string($visibility) ? $visibility : AustralFile\UploadParameters::VISIBILITY_PUBLIC);
          }
          $isPrivate = $attributesEnabled[AustralFile\UploadParameters::class]->isPrivate();

          $explicitPath = array_key_exists(AustralFile\Path::class, $attributesEnabled);
          if (!$explicitPath)
          {
            $attributesEnabled[AustralFile\Path::class] = $isPrivate ? new AustralFile\Path(self::PRIVATE_UPLOAD_PATH, self::PRIVATE_THUMBNAIL_PATH) : new AustralFile\Path();
            $attributesEnabled[AustralFile\Path::class]->keyname = $fieldname;
          }
          $attributesEnabled[AustralFile\Path::class]->upload = $this->replacePath($attributesEnabled[AustralFile\Path::class]->upload, $entityAttribute->getSlugger());
          $attributesEnabled[AustralFile\Path::class]->thumbnail = $this->replacePath($attributesEnabled[AustralFile\Path::class]->thumbnail, $entityAttribute->getSlugger());
          if ($isPrivate)
          {
            $this->checkPrivatePath($entityAttribute->getClassname(), $fieldname, $attributesEnabled[AustralFile\Path::class], $explicitPath);
          }

          if (array_key_exists(AustralFile\ImageSize::class, $attributesEnabled))
          {
            if (!$attributesEnabled[AustralFile\ImageSize::class]->configName)
            {
              $attributesEnabled[AustralFile\ImageSize::class]->configName = 'default';
            }
            if (!$attributesEnabled[AustralFile\ImageSize::class]->widthMin)
            {
              $attributesEnabled[AustralFile\ImageSize::class]->widthMin = $this->imageSizeConfiguration->get("{$attributesEnabled[AustralFile\ImageSize::class]->configName}.width.min", null);
            }
            if (!$attributesEnabled[AustralFile\ImageSize::class]->widthMax)
            {
              $attributesEnabled[AustralFile\ImageSize::class]->widthMax = $this->imageSizeConfiguration->get("{$attributesEnabled[AustralFile\ImageSize::class]->configName}.width.max", null);
            }
            if (!$attributesEnabled[AustralFile\ImageSize::class]->heightMin)
            {
              $attributesEnabled[AustralFile\ImageSize::class]->heightMin = $this->imageSizeConfiguration->get("{$attributesEnabled[AustralFile\ImageSize::class]->configName}.height.min", null);
            }
            if (!$attributesEnabled[AustralFile\ImageSize::class]->heightMax)
            {
              $attributesEnabled[AustralFile\ImageSize::class]->heightMax = $this->imageSizeConfiguration->get("{$attributesEnabled[AustralFile\ImageSize::class]->configName}.height.max", null);
            }
          }
          if (array_key_exists(AustralFile\Croppers::class, $attributesEnabled))
          {
            if (!$attributesEnabled[AustralFile\Croppers::class]->croppers)
            {
              unset($attributesEnabled[AustralFile\Croppers::class]);
            }
            else
            {
              foreach ($attributesEnabled[AustralFile\Croppers::class]->croppers as $key => $cropper)
              {
                if (!$cropper instanceof AustralFile\Cropper)
                {
                  if (!$this->cropperConfiguration->getConfig($cropper))
                  {
                    throw new \Exception("{$cropper} cropper name is not defined !!!");
                  }
                  $cropperObject = new AustralFile\Cropper(
                    $this->cropperConfiguration->get("{$cropper}.name", null),
                    $this->cropperConfiguration->get("{$cropper}.picto", null),
                    $this->cropperConfiguration->get("{$cropper}.ratio", null)
                  );
                  $cropperObject->key = $cropper;
                }
                else
                {
                  $cropperObject = $cropper;
                  // A cropper of the entity without picto: the picto of the cropper of the configuration with its key
                  // (desktop, tablet, mobile...), when there is one
                  if (null === $cropperObject->picto || '' === $cropperObject->picto)
                  {
                    $picto = $this->cropperConfiguration->get("{$cropperObject->key}.picto", null);
                    $cropperObject->picto = \is_string($picto) && '' !== $picto ? $picto : null;
                  }
                }
                unset($attributesEnabled[AustralFile\Croppers::class]->croppers[$key]);
                $attributesEnabled[AustralFile\Croppers::class]->croppers[$cropperObject->key] = $cropperObject;
              }
            }
          }

          /** @var AustralFile\UploadParameters $attributesUploadParameters */
          $attributesUploadParameters = $attributesEnabled[AustralFile\UploadParameters::class];

          /** @var AustralFile\Path $attributesPath */
          $attributesPath = $attributesEnabled[AustralFile\Path::class];

          /** @var FieldFileMapping<T> $fieldFileMapping */
          $fieldFileMapping = new FieldFileMapping(
            $attributesUploadParameters,
            $attributesPath,
            array_key_exists(AustralFile\ImageSize::class, $attributesEnabled) ? $attributesEnabled[AustralFile\ImageSize::class] : null,
            array_key_exists(AustralFile\Croppers::class, $attributesEnabled) ? $attributesEnabled[AustralFile\Croppers::class] : null
          );

          $entityMapping->addFieldMapping($fieldname, $fieldFileMapping);
          $entityAttributeEvent->getMapping()->addEntityMapping($entityAttribute->getClassname(), $entityMapping);
        }
      }
    }
  }

  /**
   * Since 4.0 the croppers of an entity are detected by CropperInterface, not by the use of a cropper trait.
   * An entity that uses a cropper trait without the interface would lose its cropping data without any error.
   *
   * @param string $classname
   *
   * @return void
   *
   * @throws \LogicException
   */
  protected function checkCropperInterface(string $classname): void
  {
    if (is_a($classname, CropperInterface::class, true))
    {
      return;
    }
    foreach ([EntityFileCropperTrait::class, EntityFileCropperTranslateMasterTrait::class] as $cropperTrait)
    {
      if (AustralTools::usedClass($classname, $cropperTrait))
      {
        throw new \LogicException(sprintf('%s uses %s but does not implement %s: add the interface, otherwise the cropping data is not saved.', $classname, $cropperTrait, CropperInterface::class));
      }
    }
  }

  /**
   * A private field must store its files in resolved folders outside of the public folder of the project
   * (%kernel.project_dir%/%austral.file.public.path%), default folders included (austral_entity_file.private.path
   * given by an environment variable is only known here). Symbolic links are resolved.
   *
   * @param string           $classname
   * @param string           $fieldname
   * @param AustralFile\Path $path         Resolved folders of the field
   * @param bool             $explicitPath Whether the folders come from a #[Path] attribute of the field
   *
   * @return void
   *
   * @throws \LogicException when a folder of the private field is not resolved or is inside the public folder
   */
  protected function checkPrivatePath(string $classname, string $fieldname, AustralFile\Path $path, bool $explicitPath): void
  {
    $origin = $explicitPath ? 'its #[Path] attribute' : 'austral_entity_file.private.path';
    foreach ([$path->upload, $path->thumbnail] as $folder)
    {
      if (!Path::isAbsolute($folder) || str_contains($folder, '%'))
      {
        throw new \LogicException(\sprintf('The private field %s::$%s has an unresolved folder "%s": check %s.', $classname, $fieldname, $folder, $origin));
      }
    }

    $publicPath = $this->replacePath(self::PUBLIC_PATH, '');
    if (!Path::isAbsolute($publicPath) || str_contains($publicPath, '%'))
    {
      throw new \LogicException(\sprintf('The public folder "%s" is not resolved: the folders of the private field %s::$%s cannot be checked.', $publicPath, $classname, $fieldname));
    }
    $publicPath = $this->realPath($publicPath);
    foreach ([$path->upload, $path->thumbnail] as $folder)
    {
      if (Path::isBasePath($publicPath, $this->realPath($folder)))
      {
        throw new \LogicException(\sprintf('The private field %s::$%s stores its files in the public folder (%s) by %s: they would be served without access control. Choose a folder outside of the public folder.', $classname, $fieldname, $folder, $origin));
      }
    }
  }

  /**
   * Canonical path with the symbolic links resolved: the deepest existing folder goes through realpath(), the
   * folders that do not exist yet are appended to it.
   *
   * @param string $path Absolute path
   *
   * @return string
   */
  protected function realPath(string $path): string
  {
    $path = Path::canonicalize($path);
    $missing = [];
    $existing = $path;
    while (!file_exists($existing) && \dirname($existing) !== $existing)
    {
      array_unshift($missing, basename($existing));
      $existing = \dirname($existing);
    }
    $real = realpath($existing);
    if (false === $real)
    {
      return $path;
    }

    return Path::canonicalize(implode('/', [$real, ...$missing]));
  }

  /**
   * @param string $path
   * @param string $entitySlugger
   *
   * @return string
   */
  protected function replacePath(string $path, string $entitySlugger): string
  {
    preg_match_all("|%(\S+)%|iuU", $path, $matches, PREG_SET_ORDER);
    foreach ($matches as $match)
    {
      if ($this->parameterBag->has($match[1]))
      {
        $parameter = $this->parameterBag->get($match[1]);
        $path = $parameter && is_string($parameter) ? str_replace($match[0], $parameter, $path) : $path;
      }
    }

    return str_replace('@entity_slugger_case@', $entitySlugger, $path);
  }
}
