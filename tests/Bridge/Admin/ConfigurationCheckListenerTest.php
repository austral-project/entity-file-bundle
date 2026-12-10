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
use Austral\EntityFileBundle\DependencyInjection\ConfigurationMerger;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\FileEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * Category "uploads" of the configuration page of admin-bundle.
 */
final class ConfigurationCheckListenerTest extends TestCase
{
  /**
   * Lines of the card of the private storage, after the rules and the fields.
   */
  private const array PRIVATE_LINES = ['uploads.private.private_path', 'uploads.private.access_role', 'uploads.private.x_accel_redirect'];

  /**
   * @var string|null Writable private folder of a test, removed after it
   */
  private ?string $privatePath = null;

  protected function tearDown(): void
  {
    if (null !== $this->privatePath)
    {
      $filesystem = new Filesystem();
      $filesystem->remove($this->privatePath);
    }
  }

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
      'uploads.default_image.rule', 'uploads.default_image.size_max', 'uploads.default_image.mime_types', 'uploads.default_image.visibility',
      'uploads.default_file.rule', 'uploads.default_file.size_max', 'uploads.default_file.mime_types', 'uploads.default_file.visibility',
      'uploads.file_entity.image.rule', 'uploads.file_entity.image.size_max', 'uploads.file_entity.image.mime_types', 'uploads.file_entity.image.image_size', 'uploads.file_entity.image.visibility', 'uploads.file_entity.image.path',
      'uploads.file_entity.document.rule', 'uploads.file_entity.document.size_max', 'uploads.file_entity.document.mime_types', 'uploads.file_entity.document.visibility', 'uploads.file_entity.document.path',
      ...self::PRIVATE_LINES,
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

  public function testTheVisibilityOfEachRuleAndField(): void
  {
    $checks = $this->checks(
      [
        'image' => new FieldFileMapping(new UploadParameters('default_image', false, ['image/png'], '5M'), new Path('/var/www/public/uploads/file_entity')),
        'invoice' => new FieldFileMapping(new UploadParameters('default_file', false, ['application/pdf'], '2M', null, 'private'), new Path('/var/www/storage/uploads/file_entity')),
        'logo' => new FieldFileMapping(new UploadParameters('default_image', false, ['image/png'], '5M', null, 'public'), new Path('/var/www/public/uploads/file_entity')),
      ],
      ['default_file' => ['visibility' => 'private']],
    );

    foreach (['uploads.default_image.visibility', 'uploads.default_file.visibility', 'uploads.file_entity.image.visibility', 'uploads.file_entity.invoice.visibility'] as $key)
    {
      self::assertNull($checks[$key]->status, "{$key}: a value only.");
      self::assertSame('configuration.check.uploads.lines.visibility', $checks[$key]->label);
    }
    self::assertSame('public', $checks['uploads.default_image.visibility']->value, 'Default rule without visibility.');
    self::assertSame('private', $checks['uploads.default_file.visibility']->value, 'Rule of the configuration.');
    self::assertSame('public', $checks['uploads.file_entity.image.visibility']->value, 'Field without visibility.');
    self::assertSame('private', $checks['uploads.file_entity.invoice.visibility']->value);
    self::assertSame('public', $checks['uploads.file_entity.logo.visibility']->value);
    self::assertSame('/var/www/storage/uploads/file_entity', $checks['uploads.file_entity.invoice.path']->value);
  }

  public function testThePrivateStorageCard(): void
  {
    $privatePath = $this->writablePrivatePath();
    $checks = $this->checks([], [], $privatePath, 'ROLE_ADMIN_ACCESS', true, 'prod');

    foreach (self::PRIVATE_LINES as $key)
    {
      self::assertSame('configuration.check.uploads.private.title', $checks[$key]->group);
      self::assertTrue($checks[$key]->translateGroup);
    }
    self::assertSame('configuration.check.uploads.lines.private_path', $checks['uploads.private.private_path']->label);
    self::assertSame($privatePath, $checks['uploads.private.private_path']->value);
    self::assertSame('configuration.check.uploads.lines.access_role', $checks['uploads.private.access_role']->label);
    self::assertSame('ROLE_ADMIN_ACCESS', $checks['uploads.private.access_role']->value);
    self::assertSame('configuration.check.uploads.lines.x_accel_redirect', $checks['uploads.private.x_accel_redirect']->label);
    self::assertSame('on', $checks['uploads.private.x_accel_redirect']->value);
  }

  public function testWithoutPrivateFieldThePrivateStorageIsNotAWarning(): void
  {
    $checks = $this->checks(
      ['image' => new FieldFileMapping(new UploadParameters('default_image', false, ['image/png'], '5M', null, 'public'), new Path('/var/www/public/uploads/file_entity'))],
      [],
      '/does/not/exist',
      null,
      false,
      'prod',
    );

    foreach (self::PRIVATE_LINES as $key)
    {
      self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $checks[$key]->status, $key);
      self::assertNull($checks[$key]->description, $key);
    }
    self::assertSame('-', $checks['uploads.private.access_role']->value);
    self::assertSame('off', $checks['uploads.private.x_accel_redirect']->value);
  }

  public function testAPrivateFieldWithAValidPrivateStorage(): void
  {
    $checks = $this->checks(self::privateField(), [], $this->writablePrivatePath(), 'ROLE_ADMIN_ACCESS', true, 'prod');

    foreach (self::PRIVATE_LINES as $key)
    {
      self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $checks[$key]->status, $key);
      self::assertNull($checks[$key]->description, $key);
    }
  }

  public function testAPrivateFolderThatDoesNotExistIsAWarning(): void
  {
    $checks = $this->checks(self::privateField(), [], '/does/not/exist', 'ROLE_ADMIN_ACCESS', true, 'prod');

    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['uploads.private.private_path']->status);
    self::assertSame('configuration.check.uploads.private.path_unavailable', $checks['uploads.private.private_path']->description);
    self::assertSame('/does/not/exist', $checks['uploads.private.private_path']->value);
    self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $checks['uploads.private.access_role']->status);
    self::assertSame(ConfigurationCheck::STATUS_SUCCESS, $checks['uploads.private.x_accel_redirect']->status);
  }

  public function testAPrivateFolderThatIsNotWritableIsAWarning(): void
  {
    $privatePath = $this->writablePrivatePath();
    chmod($privatePath, 0o555);
    if (is_writable($privatePath))
    {
      chmod($privatePath, 0o755);
      self::markTestSkipped('The folder stays writable (root user).');
    }

    $checks = $this->checks(self::privateField(), [], $privatePath, 'ROLE_ADMIN_ACCESS', true, 'prod');
    chmod($privatePath, 0o755);

    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['uploads.private.private_path']->status);
    self::assertSame('configuration.check.uploads.private.path_unavailable', $checks['uploads.private.private_path']->description);
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function emptyRoles(): iterable
  {
    yield 'null' => [null];
    yield 'empty' => [''];
  }

  #[DataProvider('emptyRoles')]
  public function testAPrivateFieldWithoutAccessRoleIsAWarning(?string $accessRole): void
  {
    $checks = $this->checks(self::privateField(), [], $this->writablePrivatePath(), $accessRole, true, 'prod');

    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['uploads.private.access_role']->status);
    self::assertSame('configuration.check.uploads.private.no_access_role', $checks['uploads.private.access_role']->description);
    self::assertSame('-', $checks['uploads.private.access_role']->value);
  }

  /**
   * @return iterable<string, array{string, string|null}>
   */
  public static function xAccelRedirectByEnvironment(): iterable
  {
    yield 'prod' => ['prod', ConfigurationCheck::STATUS_WARNING];
    yield 'staging' => ['staging', ConfigurationCheck::STATUS_WARNING];
    yield 'dev' => ['dev', ConfigurationCheck::STATUS_SUCCESS];
    yield 'test' => ['test', ConfigurationCheck::STATUS_SUCCESS];
  }

  #[DataProvider('xAccelRedirectByEnvironment')]
  public function testXAccelRedirectDisabledIsAWarningOutsideOfDevAndTest(string $environment, ?string $status): void
  {
    $checks = $this->checks(self::privateField(), [], $this->writablePrivatePath(), 'ROLE_ADMIN_ACCESS', false, $environment);

    self::assertSame($status, $checks['uploads.private.x_accel_redirect']->status);
    self::assertSame(ConfigurationCheck::STATUS_WARNING === $status ? 'configuration.check.uploads.private.x_accel_redirect_disabled' : null, $checks['uploads.private.x_accel_redirect']->description);
    self::assertSame('off', $checks['uploads.private.x_accel_redirect']->value);
  }

  /**
   * @return array{invoice: FieldFileMapping<object>}
   */
  private static function privateField(): array
  {
    return ['invoice' => new FieldFileMapping(new UploadParameters('default_file', false, ['application/pdf'], '2M', null, 'private'), new Path('/var/www/storage/uploads/file_entity'))];
  }

  private function writablePrivatePath(): string
  {
    $this->privatePath = sys_get_temp_dir().'/austral-entity-file-check-'.bin2hex(random_bytes(6));
    mkdir($this->privatePath, 0o755, true);

    return $this->privatePath;
  }

  /**
   * @param array<string, FieldFileMapping<object>> $fields  File fields of the entity FileEntity
   * @param array<string, array<string, mixed>>     $uploads Rules of the configuration, merged with the default ones
   *
   * @return array<string, ConfigurationCheck> By category and key
   */
  private function checks(array $fields, array $uploads = [], ?string $privatePath = null, ?string $accessRole = null, bool $xAccelRedirectEnabled = false, string $environment = 'prod'): array
  {
    $entityMapping = self::entityMapping(FileEntity::class, 'file_entity');
    foreach ($fields as $fieldname => $fieldMapping)
    {
      $entityMapping->addFieldMapping($fieldname, $fieldMapping);
    }
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntitiesMapping')->willReturn([FileEntity::class => $entityMapping]);

    $configuration = new Configuration();
    $uploadsConfiguration = new UploadsConfiguration(ConfigurationMerger::merge($configuration->getUploadsDefault(), $uploads), new CropperConfiguration([]));

    $event = new ConfigurationCheckEvent(new Request());
    $listener = new ConfigurationCheckListener($mapping, $uploadsConfiguration, $privatePath, $accessRole, $xAccelRedirectEnabled, $environment);
    $listener->configurationCheck($event);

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
