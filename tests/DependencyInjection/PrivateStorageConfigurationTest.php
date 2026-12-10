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

namespace Austral\EntityFileBundle\Tests\DependencyInjection;

use Austral\EntityFileBundle\DependencyInjection\AustralEntityFileExtension;
use Austral\EntityFileBundle\DependencyInjection\Compiler\EntityFileCompiler;
use Austral\EntityFileBundle\DependencyInjection\Configuration;
use Austral\EntityFileBundle\DependencyInjection\ConfigurationMerger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Visibility of the upload rules (uploads.<rule>.visibility) and private storage (austral_entity_file.private):
 * tree, default values, merge with the default rules and the rules of the bundles, parameters of the extension and
 * refusal of a private folder inside the public folder.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(Configuration::class)]
#[CoversClass(AustralEntityFileExtension::class)]
#[CoversClass(ConfigurationMerger::class)]
final class PrivateStorageConfigurationTest extends TestCase
{
  private const string PROJECT_DIR = '/var/www';

  public function testWithoutVisibilityEveryRuleIsPublic(): void
  {
    $uploads = $this->uploads(['uploads' => ['invoice' => ['size' => ['max' => '1M'], 'mimeTypes' => ['application/pdf']]]]);

    self::assertSame('public', $uploads['default_image']['visibility'] ?? 'public', 'The default rules stay public.');
    self::assertSame('public', $uploads['default_file']['visibility'] ?? 'public', 'The default rules stay public.');
    self::assertSame('public', $uploads['invoice']['visibility'] ?? 'public', 'A rule without visibility is public.');
  }

  public function testTheDefaultRulesHaveNoVisibility(): void
  {
    $configuration = new Configuration();
    $defaults = $configuration->getUploadsDefault();

    self::assertArrayNotHasKey('visibility', $defaults['default_image']);
    self::assertArrayNotHasKey('visibility', $defaults['default_file']);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function visibilities(): iterable
  {
    yield 'public' => ['public'];
    yield 'private' => ['private'];
  }

  #[DataProvider('visibilities')]
  public function testARuleCanSetItsVisibility(string $visibility): void
  {
    $uploads = $this->uploads(['uploads' => ['invoice' => ['size' => ['max' => '1M'], 'mimeTypes' => ['application/pdf'], 'visibility' => $visibility]]]);

    self::assertSame($visibility, $uploads['invoice']['visibility']);
    self::assertSame(['application/pdf'], $uploads['invoice']['mimeTypes']);
  }

  public function testTheVisibilityOfADefaultRuleIsMergedWithItsDefaultValues(): void
  {
    $uploads = $this->uploads(['uploads' => ['default_file' => ['visibility' => 'private']]]);

    self::assertSame('private', $uploads['default_file']['visibility']);
    self::assertSame('100M', $uploads['default_file']['size']['max'], 'The default values are kept.');
    self::assertContains('application/pdf', $uploads['default_file']['mimeTypes'], 'Not replaced by the empty list of the processor.');
    self::assertSame('public', $uploads['default_image']['visibility'] ?? 'public');
  }

  public function testConfigurationMergerKeepsTheVisibility(): void
  {
    $merged = ConfigurationMerger::merge(
      ['invoice' => ['size' => ['max' => '1M'], 'mimeTypes' => ['application/pdf'], 'visibility' => 'private']],
      ['invoice' => ['size' => ['max' => '2M'], 'mimeTypes' => []]],
    );
    self::assertSame(['invoice' => ['size' => ['max' => '2M'], 'mimeTypes' => ['application/pdf'], 'visibility' => 'private']], $merged);

    $merged = ConfigurationMerger::merge(['invoice' => ['visibility' => 'private']], ['invoice' => ['visibility' => 'public']]);
    self::assertSame(['invoice' => ['visibility' => 'public']], $merged);
  }

  public function testTheApplicationOverridesTheVisibilityOfABundle(): void
  {
    $bundle = ['invoice' => ['size' => ['max' => '10M'], 'mimeTypes' => ['application/pdf'], 'visibility' => 'private']];

    $uploads = $this->uploads([], ['austral_entity_file.uploads.a_bundle' => $bundle]);
    self::assertSame('private', $uploads['invoice']['visibility']);

    $uploads = $this->uploads(['uploads' => ['invoice' => ['visibility' => 'public']]], ['austral_entity_file.uploads.a_bundle' => $bundle]);
    self::assertSame('public', $uploads['invoice']['visibility']);
    self::assertSame('10M', $uploads['invoice']['size']['max']);
    self::assertSame(['application/pdf'], $uploads['invoice']['mimeTypes']);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidVisibilities(): iterable
  {
    yield 'unknown' => ['secret'];
    yield 'upper case' => ['PRIVATE'];
    yield 'empty' => [''];
  }

  #[DataProvider('invalidVisibilities')]
  public function testAnotherVisibilityIsRefused(string $visibility): void
  {
    $this->expectException(InvalidConfigurationException::class);

    $this->process(['uploads' => ['invoice' => ['size' => ['max' => '1M'], 'visibility' => $visibility]]]);
  }

  public function testThePrivateNodeHasDefaultValues(): void
  {
    $config = $this->process([]);

    self::assertSame('%kernel.project_dir%/storage', $config['private']['path']);
    self::assertSame('ROLE_ADMIN_ACCESS', $config['private']['access_role']);
    self::assertFalse($config['private']['x_accel_redirect']['enabled']);
    self::assertSame('/protected-uploads', $config['private']['x_accel_redirect']['prefix']);
  }

  public function testTheExtensionExposesThePrivateParameters(): void
  {
    $container = $this->load([]);

    self::assertSame('%kernel.project_dir%/storage', $container->getParameter('austral_entity_file.private.path'));
    self::assertSame('ROLE_ADMIN_ACCESS', $container->getParameter('austral_entity_file.private.access_role'));
    self::assertFalse($container->getParameter('austral_entity_file.private.x_accel_redirect.enabled'));
    self::assertSame('/protected-uploads', $container->getParameter('austral_entity_file.private.x_accel_redirect.prefix'));
    self::assertSame(self::PROJECT_DIR.'/storage', $container->getParameterBag()->resolveValue('%austral_entity_file.private.path%'));
  }

  public function testTheExtensionExposesTheConfiguredPrivateValues(): void
  {
    $container = $this->load(['private' => [
      'path' => '/srv/files',
      'access_role' => 'ROLE_INVOICE',
      'x_accel_redirect' => ['enabled' => true, 'prefix' => '/internal-files'],
    ]]);

    self::assertSame('/srv/files', $container->getParameter('austral_entity_file.private.path'));
    self::assertSame('ROLE_INVOICE', $container->getParameter('austral_entity_file.private.access_role'));
    self::assertTrue($container->getParameter('austral_entity_file.private.x_accel_redirect.enabled'));
    self::assertSame('/internal-files', $container->getParameter('austral_entity_file.private.x_accel_redirect.prefix'));
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function emptyAccessRoles(): iterable
  {
    yield 'null' => [null];
    yield 'empty' => [''];
  }

  #[DataProvider('emptyAccessRoles')]
  public function testAnEmptyAccessRoleIsNull(?string $accessRole): void
  {
    $container = $this->load(['private' => ['access_role' => $accessRole]]);

    self::assertNull($container->getParameter('austral_entity_file.private.access_role'));
  }

  /**
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function invalidPrivateNodes(): iterable
  {
    yield 'empty path' => [['path' => '']];
    yield 'prefix without slash' => [['x_accel_redirect' => ['prefix' => 'protected-uploads']]];
    yield 'empty prefix' => [['x_accel_redirect' => ['prefix' => '']]];
    yield 'unknown key' => [['public' => true]];
  }

  /**
   * @param array<string, mixed> $private
   */
  #[DataProvider('invalidPrivateNodes')]
  public function testAnInvalidPrivateNodeIsRefused(array $private): void
  {
    $this->expectException(InvalidConfigurationException::class);

    $this->process(['private' => $private]);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function privatePathsInThePublicFolder(): iterable
  {
    yield 'the public folder' => [self::PROJECT_DIR.'/public'];
    yield 'the public folder with a slash' => [self::PROJECT_DIR.'/public/'];
    yield 'a folder of the public folder' => [self::PROJECT_DIR.'/public/storage'];
    yield 'with parameters' => ['%kernel.project_dir%/%austral.file.public.path%/private'];
    yield 'with dots' => [self::PROJECT_DIR.'/var/../public/./private'];
  }

  #[DataProvider('privatePathsInThePublicFolder')]
  public function testAPrivatePathInThePublicFolderIsRefusedAtCompilation(string $privatePath): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->expectExceptionMessage('is inside the public folder of the project');

    $this->load(['private' => ['path' => $privatePath]]);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function privatePathsOutsideThePublicFolder(): iterable
  {
    yield 'default' => ['%kernel.project_dir%/storage'];
    yield 'a folder of the project' => [self::PROJECT_DIR.'/storage'];
    yield 'a folder whose name starts with public' => [self::PROJECT_DIR.'/publicity'];
    yield 'outside of the project' => ['/srv/files'];
    yield 'environment variable' => ['%env(PRIVATE_PATH)%'];
    yield 'relative path' => ['storage'];
  }

  #[DataProvider('privatePathsOutsideThePublicFolder')]
  public function testAPrivatePathOutsideThePublicFolderIsAccepted(string $privatePath): void
  {
    $container = $this->load(['private' => ['path' => $privatePath]]);

    self::assertSame($privatePath, $container->getParameter('austral_entity_file.private.path'));
  }

  public function testThePublicFolderDefinedByTheProjectIsChecked(): void
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', self::PROJECT_DIR);
    $container->setParameter('kernel.bundles', []);
    $container->setParameter('austral.file.public.path', 'web');
    $extension = new AustralEntityFileExtension();

    $this->expectException(InvalidConfigurationException::class);
    $this->expectExceptionMessage('is inside the public folder of the project ('.self::PROJECT_DIR.'/web)');

    $extension->load([['private' => ['path' => '%kernel.project_dir%/web/private']]], $container);
  }

  public function testOutsideOfThePublicFolderDefinedByTheProjectThePrivatePathIsAccepted(): void
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', self::PROJECT_DIR);
    $container->setParameter('kernel.bundles', []);
    $container->setParameter('austral.file.public.path', 'web');
    $extension = new AustralEntityFileExtension();
    $extension->load([['private' => ['path' => '%kernel.project_dir%/public/private']]], $container);

    self::assertSame('%kernel.project_dir%/public/private', $container->getParameter('austral_entity_file.private.path'));
  }

  public function testThePrivatePathIsNotCheckedWithoutTheProjectFolder(): void
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.bundles', []);
    $extension = new AustralEntityFileExtension();
    $extension->load([['private' => ['path' => '%kernel.project_dir%/public/private']]], $container);

    self::assertSame('%kernel.project_dir%/public/private', $container->getParameter('austral_entity_file.private.path'));
  }

  /**
   * @param array<string, mixed> $config
   *
   * @return array<string, mixed>
   */
  private function process(array $config): array
  {
    $processor = new Processor();

    return $processor->processConfiguration(new Configuration(), [$config]);
  }

  /**
   * @param array<string, mixed> $config
   */
  private function load(array $config): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', self::PROJECT_DIR);
    $container->setParameter('kernel.bundles', []);
    $extension = new AustralEntityFileExtension();
    $extension->load([$config], $container);

    return $container;
  }

  /**
   * @param array<string, mixed> $config
   * @param array<string, mixed> $bundleParameters
   *
   * @return array<string, array<string, mixed>>
   */
  private function uploads(array $config, array $bundleParameters = []): array
  {
    $container = $this->load($config);
    foreach ($bundleParameters as $name => $value)
    {
      $container->setParameter($name, $value);
    }
    $compiler = new EntityFileCompiler();
    $compiler->process($container);

    /** @var array<string, array<string, mixed>> $uploads */
    $uploads = $container->getParameter('austral_entity_file.uploads');

    return $uploads;
  }
}
