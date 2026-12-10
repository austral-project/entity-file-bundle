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

namespace Austral\EntityFileBundle\Tests\File\Image;

use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The values of the URL are checked before any path is built or any entity is loaded: single path segments and
 * dimensions between 1 and ImageRender::MAX_DIMENSION.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(ImageRender::class)]
final class ImageRenderTest extends TestCase
{
  public function testTheMaximumDimension(): void
  {
    self::assertSame(4000, ImageRender::MAX_DIMENSION);
  }

  /**
   * @return iterable<string, array{int|null, int|null}>
   */
  public static function dimensionsOutOfBounds(): iterable
  {
    yield 'width too large' => [4001, null];
    yield 'height too large' => [null, 4001];
    yield 'negative width' => [-1, null];
    yield 'negative height' => [100, -1];
  }

  #[DataProvider('dimensionsOutOfBounds')]
  public function testADimensionOutOfBoundsIsRefused(?int $width, ?int $height): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('must be between 1 and 4000');

    $this->imageRender()->initRender('document_entity', '42', 'document', 'original', 'resize', $width, $height, 'photo', 'png');
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function invalidSegments(): iterable
  {
    yield 'dot' => ['value', '.'];
    yield 'dots' => ['value', '..'];
    yield 'slash' => ['value', 'a/b'];
    yield 'backslash' => ['value', 'a\\b'];
    yield 'question mark' => ['value', 'a?b'];
    yield 'percent' => ['value', 'a%2e'];
    yield 'hash' => ['value', 'a#b'];
    yield 'null byte' => ['value', "a\0b"];
    yield 'new line' => ['value', "a\nb"];
    yield 'delete' => ['value', "a\x7fb"];
    yield 'type' => ['type', '..'];
    yield 'mode' => ['mode', 'resize/x'];
    yield 'id' => ['id', '../42'];
    yield 'extension' => ['extension', "png\r"];
  }

  #[DataProvider('invalidSegments')]
  public function testAValueOfTheUrlThatIsNotASinglePathSegmentIsRefused(string $segmentName, string $segment): void
  {
    $values = ['id' => '42', 'type' => 'original', 'mode' => 'resize', 'value' => 'photo', 'extension' => 'png'];
    $values[$segmentName] = $segment;

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("Invalid {$segmentName} in the URL");

    $this->imageRender()->initRender('document_entity', $values['id'], 'document', $values['type'], $values['mode'], null, null, $values['value'], $values['extension']);
  }

  /**
   * Without file field mapped: the values of the URL are checked before the field is looked for.
   *
   * @return ImageRender<object>
   */
  private function imageRender(): ImageRender
  {
    $mapping = $this->createMock(Mapping::class);
    $mapping->expects(self::never())->method('getObject');
    $mapping->method('getFieldsMappingByFieldname')->willReturn(null);

    return new ImageRender(
      $mapping,
      $this->createStub(Image::class),
      $this->createStub(UploadsConfiguration::class),
      $this->createStub(Cropper::class),
      $this->createStub(Compression::class),
    );
  }
}
