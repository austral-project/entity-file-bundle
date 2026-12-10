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

use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Security\PrivateFileVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Voter of a project: grants AUSTRAL_FILE_ACCESS on a private file to the user "owner", without any role.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class GrantingPrivateFileVoter implements VoterInterface
{
  public const string OWNER = 'owner';

  /**
   * {@inheritDoc}
   */
  public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
  {
    if (!$subject instanceof PrivateFile || !\in_array(PrivateFileVoter::ATTRIBUTE, $attributes, true))
    {
      return self::ACCESS_ABSTAIN;
    }

    return self::OWNER === $token->getUserIdentifier() ? self::ACCESS_GRANTED : self::ACCESS_ABSTAIN;
  }
}
