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

namespace Austral\EntityFileBundle\Tests\Attribute;

use Austral\EntityFileBundle\Attribute\UploadParameters;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Visibility of the files of a field given by #[UploadParameters(visibility: ...)].
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(UploadParameters::class)]
final class UploadParametersTest extends TestCase
{
  public function testTheVisibilityValues(): void
  {
    self::assertSame('public', UploadParameters::VISIBILITY_PUBLIC);
    self::assertSame('private', UploadParameters::VISIBILITY_PRIVATE);
  }

  public function testWithoutVisibilityTheRuleOfTheConfigurationApplies(): void
  {
    $uploadParameters = new UploadParameters('default_file');

    self::assertNull($uploadParameters->visibility, 'Null until the mapping applies the rule of the configuration.');
    self::assertFalse($uploadParameters->isPrivate());
  }

  public function testAPrivateField(): void
  {
    $uploadParameters = new UploadParameters('default_file', visibility: 'private');

    self::assertSame(UploadParameters::VISIBILITY_PRIVATE, $uploadParameters->visibility);
    self::assertTrue($uploadParameters->isPrivate());
  }

  public function testAPublicField(): void
  {
    $uploadParameters = new UploadParameters('default_file', false, ['application/pdf'], '2M', 'name', 'public');

    self::assertSame(UploadParameters::VISIBILITY_PUBLIC, $uploadParameters->visibility);
    self::assertFalse($uploadParameters->isPrivate());
    self::assertSame(['application/pdf'], $uploadParameters->mimeTypes);
    self::assertSame('2M', $uploadParameters->sizeMax);
    self::assertSame('name', $uploadParameters->virtualNameField);
  }

  public function testTheAlternativeTextOfAPicture(): void
  {
    $uploadParameters = new UploadParameters('default_image', mimeTypes: ['image/png'], virtualNameField: 'imageReelname', altField: 'imageAlt');

    self::assertSame('imageAlt', $uploadParameters->altField);
    self::assertSame('imageReelname', $uploadParameters->virtualNameField);
    self::assertSame('picture', $uploadParameters->getTypeFile());
    self::assertNull(new UploadParameters('default_image')->altField, 'No alternative text by default.');
  }

  public function testSetVisibility(): void
  {
    $uploadParameters = new UploadParameters('default_file');

    self::assertSame($uploadParameters, $uploadParameters->setVisibility(UploadParameters::VISIBILITY_PRIVATE));
    self::assertTrue($uploadParameters->isPrivate());

    $uploadParameters->setVisibility(UploadParameters::VISIBILITY_PUBLIC);
    self::assertFalse($uploadParameters->isPrivate());
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidVisibilities(): iterable
  {
    yield 'unknown' => ['secret'];
    yield 'upper case' => ['PRIVATE'];
    yield 'empty' => [''];
  }

  #[DataProvider('invalidVisibilities')]
  public function testAnInvalidVisibilityIsRefusedByTheConstructor(string $visibility): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(\sprintf('Unknown visibility "%s" of the upload parameters "invoice"', $visibility));

    new UploadParameters('invoice', visibility: $visibility);
  }

  #[DataProvider('invalidVisibilities')]
  public function testAnInvalidVisibilityIsRefusedBySetVisibility(string $visibility): void
  {
    $uploadParameters = new UploadParameters('invoice', visibility: 'private');

    try
    {
      $uploadParameters->setVisibility($visibility);
      self::fail('An invalid visibility must be refused.');
    }
    catch (\InvalidArgumentException $exception)
    {
      self::assertStringContainsString('expected "public" or "private"', $exception->getMessage());
    }
    self::assertTrue($uploadParameters->isPrivate(), 'The visibility is not changed.');
  }
}
