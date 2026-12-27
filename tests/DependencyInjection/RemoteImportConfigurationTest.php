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
use Austral\EntityFileBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Import of a remote file (austral_entity_file.remote_import) and maximum number of pixels (max_pixels): default
 * values, parameters of the extension and bounds.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(Configuration::class)]
#[CoversClass(AustralEntityFileExtension::class)]
final class RemoteImportConfigurationTest extends TestCase
{
  public function testTheDefaultValues(): void
  {
    self::assertSame(['max_size' => '10M', 'timeout' => 10.0], $this->remoteImport([]));

    $container = $this->container([]);
    self::assertSame('10M', $container->getParameter('austral_entity_file.remote_import.max_size'));
    self::assertSame(10.0, $container->getParameter('austral_entity_file.remote_import.timeout'));
    self::assertFalse($container->hasParameter('austral_entity_file.remote_import.proxy'), 'The import never goes through a proxy.');
    self::assertSame(40_000_000, $container->getParameter('austral_entity_file.max_pixels'));
  }

  public function testTheMaximumNumberOfPixels(): void
  {
    self::assertSame(1_000_000, $this->container(['max_pixels' => 1_000_000])->getParameter('austral_entity_file.max_pixels'));

    $this->expectException(InvalidConfigurationException::class);
    new Processor()->processConfiguration(new Configuration(), [['max_pixels' => 0]]);
  }

  /**
   * @return iterable<string, array{array<string, mixed>, int|string, float}>
   */
  public static function validValues(): iterable
  {
    yield 'megabytes' => [['max_size' => '5M', 'timeout' => 4.5], '5M', 4.5];
    yield 'kilobytes and integer timeout' => [['max_size' => '512k', 'timeout' => 3], '512k', 3.0];
    yield 'bytes' => [['max_size' => 1048576], 1048576, 10.0];
    yield 'highest values' => [['max_size' => '50M', 'timeout' => 60], '50M', 60.0];
  }

  /**
   * @param array<string, mixed> $remoteImport
   */
  #[DataProvider('validValues')]
  public function testTheValuesOfTheProject(array $remoteImport, int|string $maxSize, float $timeout): void
  {
    $container = $this->container(['remote_import' => $remoteImport]);

    self::assertSame($maxSize, $container->getParameter('austral_entity_file.remote_import.max_size'));
    self::assertSame($timeout, $container->getParameter('austral_entity_file.remote_import.timeout'));
  }

  /**
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function invalidValues(): iterable
  {
    yield 'size 0' => [['max_size' => 0]];
    yield 'negative size' => [['max_size' => -1]];
    yield 'size not readable' => [['max_size' => 'ten megabytes']];
    yield 'empty size' => [['max_size' => '']];
    yield 'size above 50M' => [['max_size' => '51M']];
    yield 'bytes above 50M' => [['max_size' => 50 * 1024 * 1024 + 1]];
    yield 'timeout 0' => [['timeout' => 0]];
    yield 'negative timeout' => [['timeout' => -5]];
    yield 'timeout above 60 seconds' => [['timeout' => 61]];
    yield 'no proxy option' => [['proxy' => 'http://proxy.example:3128']];
  }

  /**
   * @param array<string, mixed> $remoteImport
   */
  #[DataProvider('invalidValues')]
  public function testInvalidValuesAreRefused(array $remoteImport): void
  {
    $this->expectException(InvalidConfigurationException::class);

    $this->remoteImport(['remote_import' => $remoteImport]);
  }

  /**
   * @param array<string, mixed> $config
   *
   * @return array<string, mixed>
   */
  private function remoteImport(array $config): array
  {
    $processed = new Processor()->processConfiguration(new Configuration(), [$config]);
    self::assertIsArray($processed['remote_import']);

    return $processed['remote_import'];
  }

  /**
   * @param array<string, mixed> $config
   *
   * @return ContainerBuilder
   */
  private function container(array $config): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', sys_get_temp_dir());
    $container->setParameter('kernel.bundles', []);
    new AustralEntityFileExtension()->load([$config], $container);

    return $container;
  }
}
