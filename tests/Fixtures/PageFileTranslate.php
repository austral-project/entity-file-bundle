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

namespace Austral\EntityFileBundle\Tests\Fixtures;

use Austral\Contracts\File\FileInterface;
use Austral\EntityFileBundle\Entity\Traits\EntityFileTrait;

/**
 * Translation of the Page test entity that implements FileInterface.
 *
 * @implements FileInterface<object>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class PageFileTranslate extends PageTranslate implements FileInterface
{
  /** @use EntityFileTrait<object> */
  use EntityFileTrait;
}
