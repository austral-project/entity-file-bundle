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

namespace Austral\EntityFileBundle\Tests\Listener;

use Austral\EntityBundle\Attribute\AustralEntityAttribute;
use Austral\EntityBundle\EntityAttributes\EntitiesAttributes;
use Austral\EntityBundle\EntityAttributes\EntityAttributes;
use Austral\EntityBundle\Event\EntityMappingEvent;
use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\ImageSize;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Configuration\ImageSizeConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\DependencyInjection\Configuration;
use Austral\EntityFileBundle\DependencyInjection\ConfigurationMerger;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Listener\EntityMappingListener;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Visibility of a file field (attribute, then rule of the configuration, then public) and folders of a private field.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(EntityMappingListener::class)]
final class EntityMappingListenerVisibilityTest extends TestCase
{
  /**
   * Parameters of the application: project in /var/www, public folder "public", private folder /var/www/storage.
   */
  private const array PARAMETERS = [
    'kernel.project_dir' => '/var/www',
    'austral.file.public.path' => 'public',
    'austral_entity_file.private.path' => '/var/www/storage',
  ];

  /**
   * Rules of the project: "invoice" private, "logo" public.
   */
  private const array UPLOADS = [
    'invoice' => ['size' => ['max' => '1M'], 'mimeTypes' => ['application/pdf'], 'visibility' => 'private'],
    'logo' => ['size' => ['max' => '1M'], 'mimeTypes' => ['image/png'], 'visibility' => 'public'],
    'brochure' => ['size' => ['max' => '1M'], 'mimeTypes' => ['application/pdf']],
  ];

  /**
   * @return iterable<string, array{string|null, string|null, string}>
   */
  public static function visibilities(): iterable
  {
    yield 'default rule, no attribute' => ['default_file', null, 'public'];
    yield 'rule without visibility' => ['brochure', null, 'public'];
    yield 'private rule' => ['invoice', null, 'private'];
    yield 'public rule' => ['logo', null, 'public'];
    yield 'attribute private over a public rule' => ['logo', 'private', 'private'];
    yield 'attribute private over the default rule' => ['default_file', 'private', 'private'];
    yield 'attribute public over a private rule' => ['invoice', 'public', 'public'];
    yield 'unknown rule' => ['unknown', null, 'public'];
  }

  #[DataProvider('visibilities')]
  public function testTheAttributeThenTheRuleThenPublic(string $configName, ?string $attributeVisibility, string $visibility): void
  {
    $fieldFileMapping = $this->map([$this->uploadParameters($configName, $attributeVisibility)]);

    self::assertSame($visibility, $fieldFileMapping->uploadParameters->visibility);
    self::assertSame('private' === $visibility, $fieldFileMapping->isPrivate());
  }

  public function testAFieldWithoutUploadParametersIsPublic(): void
  {
    $imageSize = new ImageSize(null, 800, 2000, 600, 1500);
    $imageSize->keyname = 'document';

    $fieldFileMapping = $this->map([$imageSize]);

    self::assertSame('default_image', $fieldFileMapping->uploadParameters->configName);
    self::assertSame(UploadParameters::VISIBILITY_PUBLIC, $fieldFileMapping->uploadParameters->visibility);
    self::assertSame('/var/www/public/uploads/document_entity', $fieldFileMapping->path->upload);
  }

  public function testAPublicFieldKeepsThePublicFolders(): void
  {
    $fieldFileMapping = $this->map([$this->uploadParameters('default_file')]);

    self::assertSame('/var/www/public/uploads/document_entity', $fieldFileMapping->path->upload);
    self::assertSame('/var/www/public/thumbnail/document_entity', $fieldFileMapping->path->thumbnail);
  }

  public function testAPrivateFieldUsesThePrivateFoldersByDefault(): void
  {
    $fieldFileMapping = $this->map([$this->uploadParameters('invoice')]);

    self::assertSame('/var/www/storage/uploads/document_entity', $fieldFileMapping->path->upload);
    self::assertSame('/var/www/storage/thumbnail/document_entity', $fieldFileMapping->path->thumbnail);
    self::assertSame('/var/www/storage/uploads/document_entity/document', $fieldFileMapping->getFilePathDir());
  }

  public function testThePrivateFolderConstants(): void
  {
    self::assertSame('%austral_entity_file.private.path%/uploads/@entity_slugger_case@', EntityMappingListener::PRIVATE_UPLOAD_PATH);
    self::assertSame('%austral_entity_file.private.path%/thumbnail/@entity_slugger_case@', EntityMappingListener::PRIVATE_THUMBNAIL_PATH);
  }

  public function testAPrivateFieldWithoutPrivateFolderIsRefused(): void
  {
    $parameters = self::PARAMETERS;
    unset($parameters['austral_entity_file.private.path']);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage(\sprintf('The private field %s::$document has an unresolved folder', DocumentEntity::class));

    $this->map([$this->uploadParameters('invoice')], $parameters);
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function pathsInThePublicFolder(): iterable
  {
    yield 'upload folder' => ['/var/www/public/secret/@entity_slugger_case@', '/var/www/storage/thumbnail/@entity_slugger_case@'];
    yield 'thumbnail folder' => ['/var/www/storage/uploads/@entity_slugger_case@', '/var/www/public/secret-thumbnail/@entity_slugger_case@'];
    yield 'with parameters' => ['%kernel.project_dir%/%austral.file.public.path%/uploads/@entity_slugger_case@', '/var/www/storage/thumbnail'];
    yield 'with dots' => ['/var/www/storage/../public/uploads', '/var/www/storage/thumbnail'];
    yield 'the public folder' => ['/var/www/public', '/var/www/storage/thumbnail'];
  }

  #[DataProvider('pathsInThePublicFolder')]
  public function testAnExplicitPathInThePublicFolderOfAPrivateFieldIsRefused(string $upload, string $thumbnail): void
  {
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage(\sprintf('The private field %s::$document stores its files in the public folder', DocumentEntity::class));

    $this->map([$this->uploadParameters('invoice'), $this->path($upload, $thumbnail)]);
  }

  public function testAnExplicitPathInThePublicFolderOfAPrivateAttributeIsRefused(): void
  {
    $this->expectException(\LogicException::class);

    $this->map([$this->uploadParameters('default_file', 'private'), $this->path('/var/www/public/uploads/@entity_slugger_case@', '/var/www/public/thumbnail/@entity_slugger_case@')]);
  }

  public function testAnExplicitPathOutsideOfThePublicFolderOfAPrivateFieldIsKept(): void
  {
    $fieldFileMapping = $this->map([$this->uploadParameters('invoice'), $this->path('/srv/invoices/@entity_slugger_case@', '%kernel.project_dir%/var/invoices/@entity_slugger_case@')]);

    self::assertTrue($fieldFileMapping->isPrivate());
    self::assertSame('/srv/invoices/document_entity', $fieldFileMapping->path->upload);
    self::assertSame('/var/www/var/invoices/document_entity', $fieldFileMapping->path->thumbnail);
  }

  public function testAnExplicitPathInThePublicFolderOfAPublicFieldIsKept(): void
  {
    $fieldFileMapping = $this->map([$this->uploadParameters('logo'), $this->path('/var/www/public/logos/@entity_slugger_case@', '/var/www/public/logos-thumbnail/@entity_slugger_case@')]);

    self::assertFalse($fieldFileMapping->isPrivate());
    self::assertSame('/var/www/public/logos/document_entity', $fieldFileMapping->path->upload);
  }

  public function testAnUnresolvedExplicitPathOfAPrivateFieldIsRefused(): void
  {
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('has an unresolved folder "%unknown.parameter%/document_entity"');

    $this->map([$this->uploadParameters('invoice'), $this->path('%unknown.parameter%/@entity_slugger_case@', '/var/www/storage/thumbnail')]);
  }

  public function testADefaultPrivateFolderInThePublicFolderIsRefused(): void
  {
    $parameters = ['austral_entity_file.private.path' => '/var/www/public/storage'] + self::PARAMETERS;

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('by austral_entity_file.private.path');

    $this->map([$this->uploadParameters('invoice')], $parameters);
  }

  public function testAPrivateFieldWithoutPublicFolderIsRefused(): void
  {
    $parameters = self::PARAMETERS;
    unset($parameters['austral.file.public.path']);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('is not resolved: the folders of the private field');

    $this->map([$this->uploadParameters('invoice')], $parameters);
  }

  public function testAPublicFieldWithoutPrivateFolderIsAccepted(): void
  {
    $parameters = self::PARAMETERS;
    unset($parameters['austral_entity_file.private.path']);

    $fieldFileMapping = $this->map([$this->uploadParameters('logo')], $parameters);

    self::assertFalse($fieldFileMapping->isPrivate());
  }

  public function testAPrivateFolderLinkedIntoThePublicFolderIsRefused(): void
  {
    $projectDir = sys_get_temp_dir().'/austral-entity-file-mapping-'.bin2hex(random_bytes(6));
    mkdir("{$projectDir}/public/hidden", 0o777, true);
    $filesystem = new Filesystem();
    try
    {
      if (!@symlink("{$projectDir}/public/hidden", "{$projectDir}/storage"))
      {
        self::markTestSkipped('Symbolic links are not supported.');
      }
      $parameters = ['kernel.project_dir' => $projectDir, 'austral_entity_file.private.path' => "{$projectDir}/storage"] + self::PARAMETERS;

      $this->expectException(\LogicException::class);
      $this->expectExceptionMessage('stores its files in the public folder');

      $this->map([$this->uploadParameters('invoice')], $parameters);
    }
    finally
    {
      $filesystem->remove($projectDir);
    }
  }

  public function testAPrivateFolderOutsideOfThePublicFolderIsAccepted(): void
  {
    $projectDir = sys_get_temp_dir().'/austral-entity-file-mapping-'.bin2hex(random_bytes(6));
    mkdir("{$projectDir}/public", 0o777, true);
    mkdir("{$projectDir}/storage", 0o777, true);
    $filesystem = new Filesystem();
    try
    {
      $parameters = ['kernel.project_dir' => $projectDir, 'austral_entity_file.private.path' => "{$projectDir}/storage"] + self::PARAMETERS;

      $fieldFileMapping = $this->map([$this->uploadParameters('invoice')], $parameters);

      self::assertSame("{$projectDir}/storage/uploads/document_entity", $fieldFileMapping->path->upload);
    }
    finally
    {
      $filesystem->remove($projectDir);
    }
  }

  private function uploadParameters(string $configName, ?string $visibility = null): UploadParameters
  {
    $uploadParameters = new UploadParameters($configName, visibility: $visibility);
    $uploadParameters->keyname = 'document';

    return $uploadParameters;
  }

  private function path(string $upload, string $thumbnail): Path
  {
    $path = new Path($upload, $thumbnail);
    $path->keyname = 'document';

    return $path;
  }

  /**
   * Maps the field "document" of DocumentEntity with its attributes.
   *
   * @param list<AustralEntityAttribute> $attributes
   * @param array<string, mixed>         $parameters
   *
   * @return FieldFileMapping<object>
   */
  private function map(array $attributes, array $parameters = self::PARAMETERS): FieldFileMapping
  {
    $fieldAttributes = [];
    foreach ($attributes as $attribute)
    {
      $fieldAttributes[$attribute->getClassname()] = $attribute;
    }
    $entityAttributes = $this->createStub(EntityAttributes::class);
    $entityAttributes->method('getClassname')->willReturn(DocumentEntity::class);
    $entityAttributes->method('getSlugger')->willReturn('document_entity');
    $entityAttributes->method('getFieldsAttributes')->willReturn(['document' => $fieldAttributes]);
    $entitiesAttributes = $this->createStub(EntitiesAttributes::class);
    $entitiesAttributes->method('all')->willReturn([DocumentEntity::class => $entityAttributes]);

    /** @var EntityMapping<object>|null $entityMapping */
    $entityMapping = null;
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntityMapping')->willReturn(null);
    $mapping->method('addEntityMapping')->willReturnCallback(static function (string $classname, EntityMapping $added) use (&$entityMapping, $mapping): Mapping {
      $entityMapping = $added;

      return $mapping;
    });

    $configuration = new Configuration();
    $uploadsConfiguration = new UploadsConfiguration(ConfigurationMerger::merge($configuration->getUploadsDefault(), self::UPLOADS), new CropperConfiguration([]));
    $listener = new EntityMappingListener(new ParameterBag($parameters), $uploadsConfiguration, new CropperConfiguration([]), $this->createStub(ImageSizeConfiguration::class));
    $listener->mapping(new EntityMappingEvent($mapping, $entitiesAttributes));

    self::assertInstanceOf(EntityMapping::class, $entityMapping);
    $fieldFileMapping = $entityMapping->getFieldsMappingByFieldname(FieldFileMapping::class, 'document');
    self::assertInstanceOf(FieldFileMapping::class, $fieldFileMapping);

    return $fieldFileMapping;
  }
}
