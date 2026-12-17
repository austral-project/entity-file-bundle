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

namespace Austral\EntityFileBundle\Tests\Event;

use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Event\FileOwnerEvent;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The event asking the other bundles which objects own a private file: the owners, once each, and the ones given as
 * public (an owner without page, whose file is open to everyone).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FileOwnerEvent::class)]
final class FileOwnerEventTest extends TestCase
{
  public function testTheNameOfTheEvent(): void
  {
    self::assertSame('austral.entity_file.file_owner', FileOwnerEvent::NAME);
  }

  public function testThePrivateFile(): void
  {
    $privateFile = self::privateFile();

    $event = new FileOwnerEvent($privateFile);

    self::assertSame($privateFile, $event->getPrivateFile());
    self::assertSame([], $event->getOwners());
  }

  public function testTheOwnersAreNotPublicByDefault(): void
  {
    $event = new FileOwnerEvent(self::privateFile());
    $page = new \stdClass();
    $library = new \stdClass();

    $event->addOwner($page)->addOwner($library, true);

    self::assertSame([$page, $library], $event->getOwners());
    self::assertFalse($event->isPublicOwner($page));
    self::assertTrue($event->isPublicOwner($library));
  }

  /**
   * An owner given twice is kept once; given once as public, it stays public.
   */
  public function testAnOwnerGivenTwice(): void
  {
    $event = new FileOwnerEvent(self::privateFile());
    $library = new \stdClass();
    $page = new \stdClass();

    $event->addOwner($library, true)->addOwner($library)->addOwner($page)->addOwner($page, true);

    self::assertSame([$library, $page], $event->getOwners());
    self::assertTrue($event->isPublicOwner($library), 'Public once, public for good.');
    self::assertTrue($event->isPublicOwner($page));
  }

  /**
   * An object never given is not a public owner, even an equal object (owners are compared by identity).
   */
  public function testAnObjectNeverGiven(): void
  {
    $event = new FileOwnerEvent(self::privateFile());
    $library = new \stdClass();
    $event->addOwner($library, true);

    self::assertFalse($event->isPublicOwner(new \stdClass()));
    self::assertFalse($event->isPublicOwner(new DocumentEntity()));
  }

  /**
   * @return PrivateFile<object>
   */
  private static function privateFile(): PrivateFile
  {
    $uploadParameters = new UploadParameters('default_file', visibility: UploadParameters::VISIBILITY_PRIVATE);
    $uploadParameters->keyname = 'document';

    return new PrivateFile(new DocumentEntity(), 'document', new FieldFileMapping($uploadParameters, new Path('/var/www/storage/uploads/document_entity', '/var/www/storage/thumbnail/document_entity')));
  }
}
