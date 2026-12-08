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

namespace Austral\EntityFileBundle\Tests\Bridge\Admin;

use Austral\AdminBundle\Configuration\ConfigurationCheck;
use Austral\AdminBundle\Event\ConfigurationCheckEvent;
use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\ImageSize;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Bridge\Admin\Listener\ConfigurationCheckListener;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\DependencyInjection\Configuration;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\FileEntity;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Category "uploads" of the configuration page of admin-bundle.
 */
final class ConfigurationCheckListenerTest extends TestCase
{
  public function testACardByRuleAndByField(): void
  {
    $checks = $this->checks([
      'image' => new FieldFileMapping(
        new UploadParameters('default_image', false, ['image/png', 'image/jpeg'], '5M'),
        new Path('/var/www/public/uploads/file_entity'),
        new ImageSize(null, 800, 2000, 600),
      ),
      'document' => new FieldFileMapping(new UploadParameters('default_file', false, [], '2M'), new Path('/var/www/public/uploads/file_entity')),
    ]);

    self::assertSame([
      'uploads.default_image.rule', 'uploads.default_image.size_max', 'uploads.default_image.mime_types',
      'uploads.default_file.rule', 'uploads.default_file.size_max', 'uploads.default_file.mime_types',
      'uploads.file_entity.image.rule', 'uploads.file_entity.image.size_max', 'uploads.file_entity.image.mime_types', 'uploads.file_entity.image.image_size', 'uploads.file_entity.image.path',
      'uploads.file_entity.document.rule', 'uploads.file_entity.document.size_max', 'uploads.file_entity.document.mime_types', 'uploads.file_entity.document.path',
    ], array_keys($checks));

    $rule = $checks['uploads.file_entity.image.rule'];
    self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $rule->status);
    self::assertSame('configuration.check.uploads.lines.rule', $rule->label);
    self::assertNull($rule->description);
    self::assertSame('FileEntity · image', $rule->group);
    self::assertFalse($rule->translateGroup, 'The entity and the field, shown as they are.');
    self::assertSame('configuration.check.uploads.default_image.title', $checks['uploads.default_image.rule']->group);
    self::assertTrue($checks['uploads.default_image.rule']->translateGroup);

    self::assertNull($checks['uploads.file_entity.image.size_max']->status, 'A value only.');
    self::assertSame('5M', $checks['uploads.file_entity.image.size_max']->value);
    self::assertSame(['image/png', 'image/jpeg'], $checks['uploads.file_entity.image.mime_types']->value);
    self::assertSame(['≥ 800 x 600 px', '≤ 2000 x ... px'], $checks['uploads.file_entity.image.image_size']->value);
    self::assertSame('/var/www/public/uploads/file_entity', $checks['uploads.file_entity.image.path']->value);
  }

  public function testARuleThatAcceptsEveryTypeOrSizeIsAWarning(): void
  {
    $checks = $this->checks([
      'document' => new FieldFileMapping(new UploadParameters('default_file', false, [], '2M'), new Path('/uploads')),
      'archive' => new FieldFileMapping(new UploadParameters('default_file', false, ['application/zip']), new Path('/uploads')),
    ]);

    self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $checks['uploads.default_image.rule']->status, 'default_image: 100M and a list of types.');
    self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $checks['uploads.default_file.rule']->status, 'default_file: 100M and a list of types by default.');
    self::assertIsArray($checks['uploads.default_file.mime_types']->value);
    self::assertContains('application/pdf', $checks['uploads.default_file.mime_types']->value);

    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['uploads.file_entity.document.rule']->status);
    self::assertSame('configuration.check.uploads.unrestricted', $checks['uploads.file_entity.document.rule']->description);
    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['uploads.file_entity.archive.rule']->status);
    self::assertSame('∞', $checks['uploads.file_entity.archive.size_max']->value);
  }

  /**
   * @param array<string, FieldFileMapping<object>> $fields File fields of the entity FileEntity
   *
   * @return array<string, ConfigurationCheck> By category and key
   */
  private function checks(array $fields): array
  {
    $entityMapping = self::entityMapping(FileEntity::class, 'file_entity');
    foreach ($fields as $fieldname => $fieldMapping)
    {
      $entityMapping->addFieldMapping($fieldname, $fieldMapping);
    }
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntitiesMapping')->willReturn([FileEntity::class => $entityMapping]);

    $configuration = new Configuration();
    $uploads = new UploadsConfiguration($configuration->getUploadsDefault(), new CropperConfiguration([]));

    $event = new ConfigurationCheckEvent(new Request());
    new ConfigurationCheckListener($mapping, $uploads)->configurationCheck($event);

    $checks = [];
    foreach ($event->getChecks() as $check)
    {
      self::assertSame(ConfigurationCheckListener::CATEGORY, $check->category);
      $checks["{$check->category}.{$check->key}"] = $check;
    }

    return $checks;
  }

  /**
   * @param class-string $entityClass
   *
   * @return EntityMapping<object>
   */
  private static function entityMapping(string $entityClass, string $slugger): EntityMapping
  {
    return new EntityMapping($entityClass, $slugger);
  }
}
