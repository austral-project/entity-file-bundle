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

namespace Austral\EntityFileBundle\DependencyInjection\Compiler;

use Austral\EntityFileBundle\DependencyInjection\ConfigurationMerger;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Austral Upload File Compiler.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class EntityFileCompiler implements CompilerPassInterface
{
  /**
   * Init Configuration Austral Admin with all parameters defined
   */
  public function process(ContainerBuilder $container): void
  {
    foreach (['uploads', 'cropper', 'image_size'] as $keyParameter)
    {
      /** @var array<string, mixed> $initialConfig */
      $initialConfig = $container->getParameter("austral_entity_file.{$keyParameter}");

      $allsParameters = $container->getParameterBag()->all();
      $keys = array_keys($allsParameters);
      $matches = preg_grep("/austral_entity_file\.{$keyParameter}\.\w/i", $keys);
      if (false === $matches)
      {
        $matches = [];
      }

      /** @var array<int|string, bool> $flip */
      $flip = array_fill_keys($matches, true);
      $australManagerBundlesModules = array_intersect_key($allsParameters, $flip);
      $bundlesModules = [];

      foreach ($australManagerBundlesModules as $keyParameters => $australAdminModules)
      {
        if (is_array($australAdminModules))
        {
          foreach ($australAdminModules as $moduleKey => $australAdminModule)
          {
            $bundlesModules[$moduleKey] = \is_array($australAdminModule)
              ? ConfigurationMerger::merge(\is_array($bundlesModules[$moduleKey] ?? null) ? $bundlesModules[$moduleKey] : [], $australAdminModule)
              : $australAdminModule;
          }
          $container->getParameterBag()->remove($keyParameters);
        }
      }
      $container->setParameter("austral_entity_file.{$keyParameter}", ConfigurationMerger::merge($bundlesModules, $initialConfig));
    }
  }
}
