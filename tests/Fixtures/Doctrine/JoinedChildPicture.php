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

namespace Austral\EntityFileBundle\Tests\Fixtures\Doctrine;

use Doctrine\ORM\Mapping as ORM;

/**
 * Child of JoinedPicture, with its own table.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[ORM\Entity]
#[ORM\Table(name: 'joined_child_picture')]
class JoinedChildPicture extends JoinedPicture
{
  /**
   * @var string|null
   */
  #[ORM\Column(name: 'caption', type: 'string', length: 255, nullable: true)]
  protected ?string $caption = null;
}
