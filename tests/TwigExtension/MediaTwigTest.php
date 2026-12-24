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

namespace Austral\EntityFileBundle\Tests\TwigExtension;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Link\Generator;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use Austral\EntityFileBundle\TwigExtension\MediaTwig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The templates never get the disk path of a private file; the informations computed from it stay available.
 * Every function can be called in a template.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(MediaTwig::class)]
final class MediaTwigTest extends TestCase
{
  private const string VALUE = 'contract__UNIQID__abc.pdf';

  private const string CONTENT = "%PDF-1.4\n%Austral test\n";

  /**
   * @var string
   */
  private string $root;

  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-twig-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/uploads/document_entity/document", 0o777, true);
    file_put_contents("{$this->root}/uploads/document_entity/document/".self::VALUE, self::CONTENT);
  }

  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  public function testThePathOfAPublicFile(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PUBLIC);
    $object = $this->object();

    self::assertSame($this->filePath(), $twig->filePath($object, 'document'));
    self::assertSame($this->filePath(), $twig->parameters($object, 'document')['file']['path']['absolute']);
  }

  public function testThePathOfAPrivateFileIsNeverGiven(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PRIVATE);
    $object = $this->object();

    self::assertNull($twig->filePath($object, 'document'));
    $parameters = $twig->parameters($object, 'document');
    self::assertNull($parameters['file']['path']['absolute']);
    self::assertStringNotContainsString($this->root, (string) json_encode($parameters));
  }

  public function testTheInformationsOfAPrivateFileStayAvailable(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PRIVATE);
    $object = $this->object();

    self::assertTrue($twig->fileExist($object, 'document'));
    self::assertSame(\strlen(self::CONTENT), $twig->fileSize($object, 'document'));
    self::assertSame('application/pdf', $twig->fileMimeType($object, 'document'));
    self::assertFalse($twig->isImage($object, 'document'));

    $parameters = $twig->parameters($object, 'document');
    self::assertSame('contract.pdf', $parameters['file']['reelFilename']);
    self::assertSame(\strlen(self::CONTENT), $parameters['infos']['size']);
  }

  public function testAMissingPrivateFile(): void
  {
    $twig = $this->mediaTwig(UploadParameters::VISIBILITY_PRIVATE);
    $object = $this->object();
    $object->setDocument('missing.pdf');

    self::assertNull($twig->filePath($object, 'document'));
    self::assertFalse($twig->fileExist($object, 'document'));
    self::assertSame(0, $twig->fileSize($object, 'document'));
  }

  /**
   * Template and its result with a picture of 40 x 20 pixels ("{root}": temporary folder of the test).
   *
   * @return iterable<string, array{string, string}>
   */
  public static function templates(): iterable
  {
    yield 'download' => ["{{ download(object, 'document') }}", '/download/photo.png'];
    yield 'image' => ["{{ image(object, 'document', 'original', 'o', 30, 10) }}", '/image/original/o/30x10'];
    yield 'exist' => ["{{ austral_entity_file_exist(object, 'document') ? 'yes' : 'no' }}", 'yes'];
    yield 'size' => ["{{ austral_entity_file_size(object, 'document') > 0 ? 'yes' : 'no' }}", 'yes'];
    yield 'mime_type' => ["{{ austral_entity_file_mime_type(object, 'document') }}", 'image/png'];
    yield 'is_image' => ["{{ austral_entity_file_is_image(object, 'document') ? 'yes' : 'no' }}", 'yes'];
    yield 'image_size' => ["{{ austral_entity_file_image_size(object, 'document').width }}", '40'];
    yield 'path' => ["{{ austral_entity_file_path(object, 'document') }}", '{root}/uploads/document_entity/document/photo.png'];
    yield 'image_ratio' => ["{{ austral_entity_file_image_ratio(object, 'document') }}", '2'];
    yield 'parameters' => ["{{ austral_entity_file_parameters(object, 'document').infos.imageSize }}", '40 x 20'];
  }

  /**
   * @param string $template
   * @param string $expected
   *
   * @return void
   */
  #[DataProvider('templates')]
  public function testTheFunctionsAreCalledInATemplate(string $template, string $expected): void
  {
    imagepng(imagecreatetruecolor(40, 20), "{$this->root}/uploads/document_entity/document/photo.png");
    $object = $this->object();
    $object->setDocument('photo.png');
    $generator = $this->createStub(Generator::class);
    $generator->method('download')->willReturn('/download/photo.png');
    $generator->method('image')->willReturnCallback(static fn (object $object, string $fieldname, ?string $type, ?string $mode, ?int $width, ?int $height): string => "/image/{$type}/{$mode}/{$width}x{$height}");
    $twig = new Environment(new ArrayLoader(['template' => $template]), ['strict_variables' => true]);
    $twig->addExtension($this->mediaTwig(UploadParameters::VISIBILITY_PUBLIC, $generator));

    self::assertSame(str_replace('{root}', $this->root, $expected), $twig->render('template', ['object' => $object]));
  }

  private function filePath(): string
  {
    return "{$this->root}/uploads/document_entity/document/".self::VALUE;
  }

  private function object(): DocumentEntity
  {
    $object = new DocumentEntity();
    $object->setId('42');
    $object->setDocument(self::VALUE);

    return $object;
  }

  /**
   * @param string                 $visibility
   * @param Generator<object>|null $generator
   *
   * @return MediaTwig<object>
   */
  private function mediaTwig(string $visibility, ?Generator $generator = null): MediaTwig
  {
    $uploadParameters = new UploadParameters('default_file', visibility: $visibility);
    $uploadParameters->keyname = 'document';
    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/document_entity", "{$this->root}/thumbnail/document_entity"));
    $entityMapping = new EntityMapping(DocumentEntity::class, 'document_entity');
    $entityMapping->addFieldMapping('document', $fieldFileMapping);

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturn($fieldFileMapping);

    return new MediaTwig($generator ?? $this->createStub(Generator::class), $mapping);
  }
}
