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

namespace Austral\EntityFileBundle;

use Austral\EntityFileBundle\DependencyInjection\Compiler\EntityFileCompiler;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Austral EntityFile Bundle.
 *
 * Its resources follow the structure recommended by Symfony, at the root of the package: config/ and translations/.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class AustralEntityFileBundle extends Bundle
{
  public function build(ContainerBuilder $container): void
  {
    parent::build($container);
    $container->addCompilerPass(new EntityFileCompiler(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 1000);
  }

  /**
   * {@inheritDoc}
   */
  public function getPath(): string
  {
    // Modern structure: config/ and translations/ are at the root of the bundle
    return \dirname(__DIR__);
  }
}
