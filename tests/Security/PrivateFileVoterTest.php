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

namespace Austral\EntityFileBundle\Tests\Security;

use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Security\PrivateFileVoter;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Austral\EntityFileBundle\Tests\Fixtures\GrantingPrivateFileVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Default voter of the private files: grants with the access role, abstains otherwise (never denies), and the
 * affirmative strategy of Symfony lets the voters of a project grant more.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(PrivateFileVoter::class)]
#[CoversClass(PrivateFile::class)]
final class PrivateFileVoterTest extends TestCase
{
  private const string ROLE = 'ROLE_ADMIN_ACCESS';

  public function testTheAttribute(): void
  {
    self::assertSame('AUSTRAL_FILE_ACCESS', PrivateFileVoter::ATTRIBUTE);
  }

  public function testItSupportsOnlyItsAttributeAndThePrivateFiles(): void
  {
    $voter = new PrivateFileVoter();

    self::assertTrue($voter->supportsAttribute(PrivateFileVoter::ATTRIBUTE));
    self::assertFalse($voter->supportsAttribute('ROLE_ADMIN_ACCESS'));
    self::assertFalse($voter->supportsAttribute('EDIT'));
    self::assertTrue($voter->supportsType(PrivateFile::class));
    self::assertFalse($voter->supportsType(DocumentEntity::class));
    self::assertFalse($voter->supportsType('null'));
    self::assertFalse($voter->supportsType('string'));
  }

  public function testItGrantsWithTheRole(): void
  {
    $token = self::token('admin', [self::ROLE]);
    $accessDecisionManager = $this->createMock(AccessDecisionManagerInterface::class);
    $accessDecisionManager->expects(self::once())->method('decide')->with($token, [self::ROLE])->willReturn(true);
    $voter = new PrivateFileVoter($accessDecisionManager, self::ROLE);

    self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
  }

  public function testItGrantsWithARoleThatInheritsTheAccessRole(): void
  {
    $accessDecisionManager = new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy(['ROLE_SUPER_ADMIN' => [self::ROLE]]))]);
    $voter = new PrivateFileVoter($accessDecisionManager, self::ROLE);

    self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(self::token('root', ['ROLE_SUPER_ADMIN']), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
    self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(self::token('user', ['ROLE_USER']), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
  }

  public function testItAbstainsWithoutTheRole(): void
  {
    $token = self::token('user', ['ROLE_USER']);
    $accessDecisionManager = $this->createMock(AccessDecisionManagerInterface::class);
    $accessDecisionManager->expects(self::once())->method('decide')->with($token, [self::ROLE])->willReturn(false);
    $voter = new PrivateFileVoter($accessDecisionManager, self::ROLE);

    self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
  }

  public function testItAbstainsWithoutUser(): void
  {
    $accessDecisionManager = $this->createMock(AccessDecisionManagerInterface::class);
    $accessDecisionManager->expects(self::never())->method('decide');
    $voter = new PrivateFileVoter($accessDecisionManager, self::ROLE);

    self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
  }

  public function testItAbstainsWithoutAccessDecisionManager(): void
  {
    $voter = new PrivateFileVoter(null, self::ROLE);

    self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(self::token('admin', [self::ROLE]), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function emptyRoles(): iterable
  {
    yield 'null' => [null];
    yield 'empty' => [''];
  }

  #[DataProvider('emptyRoles')]
  public function testItAbstainsWithoutAccessRole(?string $accessRole): void
  {
    $accessDecisionManager = $this->createMock(AccessDecisionManagerInterface::class);
    $accessDecisionManager->expects(self::never())->method('decide');
    $voter = new PrivateFileVoter($accessDecisionManager, $accessRole);

    self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(self::token('admin', [self::ROLE]), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]));
  }

  /**
   * @return iterable<string, array{mixed, list<string>}>
   */
  public static function otherVotes(): iterable
  {
    yield 'other attribute' => [self::privateFile(), ['EDIT']];
    yield 'role as attribute' => [self::privateFile(), [self::ROLE]];
    yield 'no attribute' => [self::privateFile(), []];
    yield 'other subject' => [new DocumentEntity(), [PrivateFileVoter::ATTRIBUTE]];
    yield 'no subject' => [null, [PrivateFileVoter::ATTRIBUTE]];
  }

  /**
   * @param list<string> $attributes
   */
  #[DataProvider('otherVotes')]
  public function testItAbstainsOnAnotherAttributeOrSubject(mixed $subject, array $attributes): void
  {
    $accessDecisionManager = $this->createMock(AccessDecisionManagerInterface::class);
    $accessDecisionManager->expects(self::never())->method('decide');
    $voter = new PrivateFileVoter($accessDecisionManager, self::ROLE);

    self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(self::token('admin', [self::ROLE]), $subject, $attributes));
  }

  public function testItNeverDenies(): void
  {
    $denyingManager = $this->createStub(AccessDecisionManagerInterface::class);
    $denyingManager->method('decide')->willReturn(false);
    $voter = new PrivateFileVoter($denyingManager, self::ROLE);
    $votes = [
      $voter->vote(self::token('user', []), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]),
      $voter->vote(new NullToken(), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]),
      $voter->vote(self::token('user', []), new DocumentEntity(), [PrivateFileVoter::ATTRIBUTE]),
    ];
    $voterWithoutRole = new PrivateFileVoter();
    $votes[] = $voterWithoutRole->vote(self::token('admin', [self::ROLE]), self::privateFile(), [PrivateFileVoter::ATTRIBUTE]);

    self::assertNotContains(VoterInterface::ACCESS_DENIED, $votes);
  }

  public function testTheVotersOfTheProjectCanGrantWithoutTheRole(): void
  {
    $accessDecisionManager = new AccessDecisionManager([self::defaultVoter(), new GrantingPrivateFileVoter()]);

    self::assertTrue($accessDecisionManager->decide(self::token(GrantingPrivateFileVoter::OWNER, ['ROLE_USER']), [PrivateFileVoter::ATTRIBUTE], self::privateFile()), 'Granted by the voter of the project.');
    self::assertTrue($accessDecisionManager->decide(self::token('admin', [self::ROLE]), [PrivateFileVoter::ATTRIBUTE], self::privateFile()), 'Granted by the default voter.');
    self::assertFalse($accessDecisionManager->decide(self::token('user', ['ROLE_USER']), [PrivateFileVoter::ATTRIBUTE], self::privateFile()), 'No voter grants: denied.');
    self::assertFalse($accessDecisionManager->decide(new NullToken(), [PrivateFileVoter::ATTRIBUTE], self::privateFile()), 'Anonymous: denied.');
  }

  public function testWithoutAnyVoterGrantingTheAccessIsDenied(): void
  {
    $withoutVoter = new AccessDecisionManager([]);
    $withTheDefaultVoter = new AccessDecisionManager([self::defaultVoter()]);

    self::assertFalse($withoutVoter->decide(self::token('admin', [self::ROLE]), [PrivateFileVoter::ATTRIBUTE], self::privateFile()));
    self::assertFalse($withTheDefaultVoter->decide(self::token(GrantingPrivateFileVoter::OWNER, ['ROLE_USER']), [PrivateFileVoter::ATTRIBUTE], self::privateFile()));
    self::assertTrue($withTheDefaultVoter->decide(self::token('admin', [self::ROLE]), [PrivateFileVoter::ATTRIBUTE], self::privateFile()));
  }

  public function testThePrivateFileOfADownload(): void
  {
    $privateFile = self::privateFile();

    self::assertTrue($privateFile->isDownload());
    self::assertSame('document', $privateFile->fieldname);
    self::assertNull($privateFile->mode);
    self::assertNull($privateFile->width);
    self::assertNull($privateFile->height);
  }

  public function testThePrivateFileOfAThumbnail(): void
  {
    $object = new DocumentEntity();
    $fieldFileMapping = self::fieldFileMapping();
    $privateFile = new PrivateFile($object, 'document', $fieldFileMapping, 'original', 'resize', 300, 200);

    self::assertFalse($privateFile->isDownload());
    self::assertSame($object, $privateFile->object);
    self::assertSame($fieldFileMapping, $privateFile->fieldFileMapping);
    self::assertSame('original', $privateFile->type);
    self::assertSame('resize', $privateFile->mode);
    self::assertSame(300, $privateFile->width);
    self::assertSame(200, $privateFile->height);
  }

  /**
   * Default voter with the role checked by a RoleVoter, as SecurityBundle does.
   */
  private static function defaultVoter(): PrivateFileVoter
  {
    return new PrivateFileVoter(new AccessDecisionManager([new RoleVoter()]), self::ROLE);
  }

  /**
   * @param list<string> $roles
   */
  private static function token(string $username, array $roles): TokenInterface
  {
    return new UsernamePasswordToken(new InMemoryUser($username, null, $roles), 'main', $roles);
  }

  /**
   * @return PrivateFile<object>
   */
  private static function privateFile(): PrivateFile
  {
    return new PrivateFile(new DocumentEntity(), 'document', self::fieldFileMapping());
  }

  /**
   * @return FieldFileMapping<object>
   */
  private static function fieldFileMapping(): FieldFileMapping
  {
    $uploadParameters = new UploadParameters('default_file', visibility: UploadParameters::VISIBILITY_PRIVATE);
    $uploadParameters->keyname = 'document';

    return new FieldFileMapping($uploadParameters, new Path('/var/www/storage/uploads/document_entity', '/var/www/storage/thumbnail/document_entity'));
  }
}
