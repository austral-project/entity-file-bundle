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

namespace Austral\EntityFileBundle\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Austral Private File Voter.
 *
 * Default voter of the files of the private fields: grants AUSTRAL_FILE_ACCESS on a PrivateFile to an authenticated
 * user who has the role austral_entity_file.private.access_role (role hierarchy applied by the access decision
 * manager), abstains otherwise. It never denies: with the affirmative strategy of Symfony, a project adds its own
 * voters to grant more (owner of the entity, signed link...), and without any voter granting the access is denied.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class PrivateFileVoter implements CacheableVoterInterface
{
  /**
   * Attribute voted before sending a file of a private field, on a PrivateFile subject.
   */
  public const string ATTRIBUTE = 'AUSTRAL_FILE_ACCESS';

  /**
   * PrivateFileVoter constructor
   *
   * @param AccessDecisionManagerInterface|null $accessDecisionManager null without SecurityBundle: the voter always abstains
   * @param string|null                         $accessRole            null or empty: the voter always abstains
   */
  public function __construct(
    private readonly ?AccessDecisionManagerInterface $accessDecisionManager = null,
    private readonly ?string $accessRole = null,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public function supportsAttribute(string $attribute): bool
  {
    return self::ATTRIBUTE === $attribute;
  }

  /**
   * {@inheritDoc}
   */
  public function supportsType(string $subjectType): bool
  {
    return is_a($subjectType, PrivateFile::class, true);
  }

  /**
   * {@inheritDoc}
   */
  public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
  {
    if (!$subject instanceof PrivateFile || !\in_array(self::ATTRIBUTE, $attributes, true))
    {
      return self::ACCESS_ABSTAIN;
    }
    if (null === $this->accessDecisionManager || null === $this->accessRole || '' === $this->accessRole || !$token->getUser() instanceof UserInterface)
    {
      $vote?->addReason('No access role configured or no authenticated user: the default voter abstains.');

      return self::ACCESS_ABSTAIN;
    }
    if ($this->accessDecisionManager->decide($token, [$this->accessRole]))
    {
      $vote?->addReason(\sprintf('The user has the role "%s".', $this->accessRole));

      return self::ACCESS_GRANTED;
    }
    $vote?->addReason(\sprintf('The user does not have the role "%s": the default voter abstains.', $this->accessRole));

    return self::ACCESS_ABSTAIN;
  }
}
