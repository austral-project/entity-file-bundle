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

namespace Austral\EntityFileBundle\Configuration;

use Austral\ToolsBundle\Configuration\BaseConfiguration;

/**
 * Austral File Entity Compression Parameters.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class CompressionConfiguration extends BaseConfiguration
{
  /**
   * @var int|null
   */
  protected ?int $niveauMax = 2;

  /**
   * @var string|null
   */
  protected ?string $prefix = 'entity_file_compression';

  /**
   * Initialize the service
   *
   * @param array<mixed> $config
   */
  public function __construct(array $config)
  {
    parent::__construct($config);
  }
}
