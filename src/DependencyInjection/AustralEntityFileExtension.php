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

namespace Austral\EntityFileBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Filesystem\Path;

/**
 * Austral File Entity Bundle Extension.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class AustralEntityFileExtension extends Extension
{
  /**
   * {@inheritdoc}
   *
   * @throws \Exception
   */
  public function load(array $configs, ContainerBuilder $container): void
  {
    $configuration = new Configuration();
    $config = $this->processConfiguration($configuration, $configs);

    $config['uploads'] = ConfigurationMerger::merge($configuration->getUploadsDefault(), $config['uploads']);
    $config['image_size'] = ConfigurationMerger::merge($configuration->getImageSizeDefault(), $config['image_size']);
    if ($config['cropper'])
    {
      $config['cropper'] = ConfigurationMerger::merge($configuration->getCropperDefault(), $config['cropper']);
    }

    $container->setParameter('austral_entity_file.uploads', $config['uploads']);
    $container->setParameter('austral_entity_file.compression', $config['compression']);
    $container->setParameter('austral_entity_file.cropper', $config['cropper']);
    $container->setParameter('austral_entity_file.image_size', $config['image_size']);

    $accessRole = $config['private']['access_role'];
    $container->setParameter('austral_entity_file.private.path', $config['private']['path']);
    $container->setParameter('austral_entity_file.private.access_role', \is_string($accessRole) && '' !== $accessRole ? $accessRole : null);
    $container->setParameter('austral_entity_file.private.x_accel_redirect.enabled', $config['private']['x_accel_redirect']['enabled']);
    $container->setParameter('austral_entity_file.private.x_accel_redirect.prefix', $config['private']['x_accel_redirect']['prefix']);
    $container->setParameter('austral_entity_file.remote_import.max_size', $config['remote_import']['max_size']);
    $container->setParameter('austral_entity_file.remote_import.timeout', (float) $config['remote_import']['timeout']);
    $container->setParameter('austral_entity_file.max_pixels', $config['max_pixels']);

    // public folder defined by the project, read before parameters.yaml gives its default value
    $projectPublicPath = $container->hasParameter('austral.file.public.path') ? $container->getParameter('austral.file.public.path') : null;

    $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config'));
    $loader->load('parameters.yaml');
    $this->checkPrivatePath($container, \is_string($projectPublicPath) && '' !== $projectPublicPath ? $projectPublicPath : null);
    $loader->load('services.yaml');
    $loader->load('command.yaml');
    $this->loadBridges($container, $loader);
  }

  /**
   * Early check: refuses a private folder inside the public folder of the project, whose files would be served by
   * the web server without access control. EntityMappingListener checks again the resolved folders of each private
   * field at runtime (environment variables, symbolic links): a path that cannot be resolved here is not checked.
   *
   * @param ContainerBuilder $container
   * @param string|null      $projectPublicPath austral.file.public.path defined by the project, null: the default one
   *
   * @return void
   *
   * @throws InvalidConfigurationException when austral_entity_file.private.path is the public folder or inside it
   */
  protected function checkPrivatePath(ContainerBuilder $container, ?string $projectPublicPath = null): void
  {
    try
    {
      $privatePath = $container->getParameterBag()->resolveValue('%austral_entity_file.private.path%');
      $publicPath = $container->getParameterBag()->resolveValue('%kernel.project_dir%/'.($projectPublicPath ?? '%austral.file.public.path%'));
    }
    catch (ParameterNotFoundException)
    {
      return;
    }
    if (!\is_string($privatePath) || !\is_string($publicPath) || !Path::isAbsolute($privatePath) || !Path::isAbsolute($publicPath))
    {
      return;
    }

    if (Path::isBasePath(Path::canonicalize($publicPath), Path::canonicalize($privatePath)))
    {
      throw new InvalidConfigurationException(\sprintf('The private folder "austral_entity_file.private.path" (%s) is inside the public folder of the project (%s): its files would be served without access control. Choose a folder outside of it, for example "%%kernel.project_dir%%/storage".', $privatePath, $publicPath));
    }
  }

  /**
   * Loads the services of the bridges, only when the bundle they integrate with is registered.
   *
   * @throws \Exception
   */
  protected function loadBridges(ContainerBuilder $container, YamlFileLoader $loader): void
  {
    $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
    $bundles = is_array($bundles) ? $bundles : [];

    if (in_array('Austral\\FormBundle\\AustralFormBundle', $bundles, true))
    {
      $loader->load('bridge/form.yaml');
    }
    if (in_array('Austral\\AdminBundle\\AustralAdminBundle', $bundles, true))
    {
      $loader->load('bridge/admin.yaml');
    }
  }

  /**
   * @return string
   */
  public function getNamespace(): string
  {
    return 'https://austral.dev/schema/dic/austral_entity_file';
  }
}
