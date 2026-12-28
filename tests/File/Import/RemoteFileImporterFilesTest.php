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

namespace Austral\EntityFileBundle\Tests\File\Import;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CompressionConfiguration;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Exception\RemoteFileImportException;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Import\RemoteFileImporter;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\PictureEntity;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\MimeTypes;

/**
 * Import of files that are not pictures: the type read from the content, accepted by the field (its mimeTypes, or
 * DEFAULT_MIME_TYPES), web pages, SVG, XML, scripts, programs and polyglots always refused, the extension from the type
 * read. Real files in a temporary folder, MockHttpClient.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(RemoteFileImporter::class)]
final class RemoteFileImporterFilesTest extends TestCase
{
  private const string PDF = "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF";

  private const string HTML = '<!DOCTYPE html><html><body>Hello</body></html>';

  private const string SVG = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>';

  private const string PHP = "<?php echo 'hello';";

  private const string SHELL = "#!/bin/sh\necho hello\n";

  /**
   * @var string
   */
  private string $root;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-import-files-'.bin2hex(random_bytes(6));
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->root);
  }

  /**
   * @return iterable<string, array{string, list<string>, string}>
   */
  public static function acceptedFiles(): iterable
  {
    yield 'PDF accepted by the field' => [self::PDF, ['application/pdf'], 'pdf'];
    yield 'PDF, every application type' => [self::PDF, ['application/*'], 'pdf'];
    yield 'PDF, every type' => [self::PDF, ['*/*'], 'pdf'];
    yield 'PDF, no MIME type declared' => [self::PDF, [], 'pdf'];
    yield 'text, no MIME type declared' => ["Hello world\nsecond line\n", [], 'txt'];
    yield 'CSV, no MIME type declared' => ["a,b,c\n1,2,3\n4,5,6\n", [], 'csv'];
    yield 'RTF, no MIME type declared' => ['{\\rtf1\\ansi hello}', [], 'rtf'];
    yield 'ZIP, no MIME type declared' => ["PK\x05\x06".str_repeat("\0", 18), [], 'zip'];
  }

  /**
   * The file is stored with the extension of the type read, never the one of the address: no WebP copy.
   *
   * @param list<string> $mimeTypes
   */
  #[DataProvider('acceptedFiles')]
  public function testAFileAcceptedByTheFieldIsStored(string $content, array $mimeTypes, string $extension): void
  {
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse($content, ['response_headers' => ['content-type' => 'image/png']])]);

    $value = $this->importer($client, $mimeTypes)->import($entity, 'image', 'https://93.184.215.14/files/Report.png');

    self::assertMatchesRegularExpression("/^report__UNIQID__[0-9a-f]+\\.{$extension}$/", $value);
    self::assertSame($value, $entity->getImage());
    self::assertSame($content, file_get_contents("{$this->root}/uploads/picture/image/{$value}"));
    self::assertSame([$value], $this->storedFiles());
  }

  /**
   * An address without name gives "file" for a file that is not a picture.
   */
  public function testAFileWithoutNameIsCalledFile(): void
  {
    $client = new MockHttpClient([new MockResponse(self::PDF)]);

    $value = $this->importer($client, ['application/pdf'])->import(new PictureEntity(), 'image', 'https://93.184.215.14/');

    self::assertMatchesRegularExpression('/^file__UNIQID__[0-9a-f]+\.pdf$/', $value);
  }

  /**
   * @return iterable<string, array{string, list<string>, string}>
   */
  public static function refusedFiles(): iterable
  {
    yield 'PDF, the field accepts pictures only' => [self::PDF, ['image/jpeg', 'image/png'], RemoteFileImportException::MIME_TYPE];
    yield 'PDF, the field accepts every text' => [self::PDF, ['text/*'], RemoteFileImportException::MIME_TYPE];
    yield 'HTML, no MIME type declared' => [self::HTML, [], RemoteFileImportException::REFUSED_TYPE];
    yield 'SVG, no MIME type declared' => [self::SVG, [], RemoteFileImportException::SVG];
    yield 'HTML, every type' => [self::HTML, ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'HTML, every text' => [self::HTML, ['text/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'SVG, every type' => [self::SVG, ['*/*'], RemoteFileImportException::SVG];
    yield 'XML, every type' => ['<?xml version="1.0"?><root><item>1</item></root>', ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PHP, every type' => [self::PHP, ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'shell script, every type' => [self::SHELL, ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'ELF program, every type' => ["\x7fELF\x02\x01\x01".str_repeat("\0", 60), ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PE program, every type' => ['MZ'.str_repeat("\0", 200), ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'Mach-O program, every type' => ["\xcf\xfa\xed\xfe".str_repeat("\0", 60), ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PDF that starts with PHP' => ["<?php echo 1; ?>\n".self::PDF, ['application/pdf'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PDF that holds PHP' => ["%PDF-1.4\n<?php system(\$_GET['c']); ?>\n%%EOF", ['application/pdf'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PDF that holds a web page' => ["%PDF-1.4\n<html><script>alert(1)</script></html>\n%%EOF", ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'text that holds a script' => ["Hello\n<script>alert(1)</script>\n", [], RemoteFileImportException::REFUSED_TYPE];
    yield 'text that starts with a byte order mark and PHP' => ["\xEF\xBB\xBF  <?php echo 1;", ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'Flash (FWS), every type' => ["FWS\x0a\x20\x00\x00\x00\x78\x00\x05\x5f\x00\x00\x0f\xa0\x00\x00\x18\x01\x00".str_repeat("\0", 20), ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'Flash (CWS), every type' => ["CWS\x0a".str_repeat("\x78", 40), ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'WebAssembly, every type' => ["\0asm\x01\0\0\0".str_repeat("\0", 20), ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'e-mail, every type' => ["Received: from mail.example.com\r\nFrom: a@example.com\r\nTo: b@example.com\r\nSubject: Hello\r\n\r\nBody\r\n", ['*/*'], RemoteFileImportException::REFUSED_TYPE];
    yield 'marker across the limit of the head' => ["%PDF-1.4\n".str_repeat('A', 1012).'<script>alert(1)</script>', ['application/pdf'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PDF that holds <body onload>' => ["%PDF-1.4\n<body onload=alert(1)>\n%%EOF", ['application/pdf'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PDF that holds <img onerror>' => ["%PDF-1.4\n<img src=x onerror=alert(1)>\n%%EOF", ['application/pdf'], RemoteFileImportException::REFUSED_TYPE];
    yield 'PDF that holds <?= further' => ["%PDF-1.4\n".str_repeat("1 0 obj << >> endobj\n", 20).'<?= $x ?>'."\n%%EOF", ['application/pdf'], RemoteFileImportException::REFUSED_TYPE];
    yield 'text with a marker after 1024 bytes' => ["Hello\n".str_repeat("A line of plain text.\n", 200).'<a href="javascript:alert(1)">x</a>', [], RemoteFileImportException::REFUSED_TYPE];
    yield 'CSV with a marker after 1024 bytes' => ["a,b,c\n".str_repeat("1,2,3\n", 400).'4,"<img src=x onerror=alert(1)>",6'."\n", [], RemoteFileImportException::REFUSED_TYPE];
  }

  /**
   * Nothing is written in the folder of the field.
   *
   * @param list<string> $mimeTypes
   */
  #[DataProvider('refusedFiles')]
  public function testAFileIsRefused(string $content, array $mimeTypes, string $messageKey): void
  {
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse($content, ['response_headers' => ['content-type' => 'application/pdf']])]);

    $this->assertRefused($messageKey, fn () => $this->importer($client, $mimeTypes)->import($entity, 'image', 'https://93.184.215.14/report.pdf'));
    self::assertNull($entity->getImage());
    self::assertSame([], $this->storedFiles());
  }

  /**
   * A field with an altField: the alternative text of a file that is not a picture is optional, cleaned and written
   * when it is given, not written when it is missing; a text too long is refused.
   */
  public function testTheAlternativeTextOfAFileIsOptional(): void
  {
    $entity = new PictureEntity();
    $entity->setImageAlt('Former text');
    $client = new MockHttpClient([new MockResponse(self::PDF)]);

    $value = $this->importer($client, [], altField: 'imageAlt')->import($entity, 'image', 'https://93.184.215.14/report.pdf');

    self::assertStringEndsWith('.pdf', $value);
    self::assertSame('Former text', $entity->getImageAlt(), 'Nothing is written without text.');

    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse(self::PDF), new MockResponse(self::PDF)]);
    $this->importer($client, [], altField: 'imageAlt')->import($entity, 'image', 'https://93.184.215.14/report.pdf', "  Annual\u{200B} report \n 2026 ");
    self::assertSame('Annual report 2026', $entity->getImageAlt());

    $this->assertRefused(RemoteFileImportException::ALT_INVALID, fn () => $this->importer($client, [], altField: 'imageAlt')->import(new PictureEntity(), 'image', 'https://93.184.215.14/report.pdf', str_repeat('a', 256)));
  }

  /**
   * The detected type and the accepted ones are given to the message.
   */
  public function testTheRefusalGivesTheTypes(): void
  {
    $client = new MockHttpClient([new MockResponse(self::PDF)]);

    $exception = $this->assertRefused(RemoteFileImportException::MIME_TYPE, fn () => $this->importer($client, ['image/jpg', 'image/png'])->import(new PictureEntity(), 'image', 'https://93.184.215.14/a.pdf'));

    self::assertSame(['%mimeType%' => 'application/pdf', '%accepted%' => 'image/jpeg, image/png'], $exception->getMessageParameters());
  }

  /**
   * The size is limited by the sizeMax of the field, as for a picture.
   */
  public function testTheSizeOfAFileIsLimited(): void
  {
    $client = new MockHttpClient([new MockResponse(self::PDF.str_repeat(' ', 5000))]);

    $exception = $this->assertRefused(RemoteFileImportException::TOO_LARGE, fn () => $this->importer($client, ['application/pdf'], '4k')->import(new PictureEntity(), 'image', 'https://93.184.215.14/a.pdf'));

    self::assertSame(['%limit%' => '4k'], $exception->getMessageParameters());
    self::assertSame([], $this->storedFiles());
  }

  /**
   * Pictures are still imported with a field that accepts every type, and still limited to JPEG, PNG, WebP and GIF.
   */
  public function testPicturesAreUnchanged(): void
  {
    ob_start();
    imagepng(imagecreatetruecolor(12, 10));
    $png = (string) ob_get_clean();
    $client = new MockHttpClient([new MockResponse($png)]);

    $value = $this->importer($client, ['*/*'])->import(new PictureEntity(), 'image', 'https://93.184.215.14/photo');

    self::assertMatchesRegularExpression('/^photo__UNIQID__[0-9a-f]+\.png$/', $value);

    $avif = "\x00\x00\x00\x1cftypavif\x00\x00\x00\x00avifmif1miaf\x00\x00\x00\x00";
    $client = new MockHttpClient([new MockResponse($avif)]);
    $this->assertRefused(RemoteFileImportException::MIME_TYPE, fn () => $this->importer($client, ['*/*'])->import(new PictureEntity(), 'image', 'https://93.184.215.14/photo.avif'));
  }

  /**
   * @return iterable<string, array{string, bool}>
   */
  public static function mimeTypes(): iterable
  {
    foreach (['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml', 'application/atom+xml', 'text/javascript', 'application/javascript', 'application/x-javascript', 'text/x-php', 'application/x-php', 'application/x-httpd-php', 'application/x-httpd-php-source', 'application/x-httpd-cgi', 'text/x-shellscript', 'application/x-sh', 'text/x-python', 'text/x-script.python', 'text/x-perl', 'text/x-ruby', 'application/x-executable', 'application/x-sharedlib', 'application/x-mach-binary', 'application/x-dosexec', 'application/vnd.microsoft.portable-executable', 'application/java-archive'] as $mimeType)
    {
      yield $mimeType => [$mimeType, true];
    }
    foreach (RemoteFileImporter::DEFAULT_MIME_TYPES as $mimeType)
    {
      yield $mimeType => [$mimeType, false];
    }
  }

  /**
   * The types always refused, and none of the default list.
   */
  #[DataProvider('mimeTypes')]
  public function testTheTypesAlwaysRefused(string $mimeType, bool $refused): void
  {
    self::assertSame($refused, $this->importer(new MockHttpClient([]), [])->isRefused($mimeType));
  }

  /**
   * Every type whose extension is refused (REFUSED_EXTENSIONS) is refused: by its type, or by the extension that
   * FileUploader would give it (the first one of the type).
   */
  public function testEveryTypeOfARefusedExtensionIsRefused(): void
  {
    $importer = $this->importer(new MockHttpClient([]), []);
    foreach (RemoteFileImporter::REFUSED_EXTENSIONS as $extension)
    {
      foreach (MimeTypes::getDefault()->getMimeTypes($extension) as $mimeType)
      {
        $firstExtension = MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? null;
        self::assertTrue($importer->isRefused($mimeType) || \in_array($firstExtension, RemoteFileImporter::REFUSED_EXTENSIONS, true) || \in_array($firstExtension, ['txt', 'bin'], true) || str_starts_with($mimeType, 'image/'), "{$mimeType} ({$extension}, stored as {$firstExtension})");
      }
    }
    self::assertTrue($importer->isRefused('message/rfc822'));
  }

  /**
   * Same matching as the File constraint of the administration: the same type, "type/*", and "*\/*" for every type.
   */
  public function testTheMatchingOfTheTypes(): void
  {
    $importer = $this->importer(new MockHttpClient([]), []);

    self::assertTrue($importer->isAccepted('application/pdf', ['application/pdf']));
    self::assertTrue($importer->isAccepted('application/pdf', ['application/*']));
    self::assertTrue($importer->isAccepted('application/pdf', ['*/*']));
    self::assertFalse($importer->isAccepted('application/pdf', ['text/*', 'image/png']));
    self::assertFalse($importer->isAccepted('application/pdfx', ['application/pdf']));
  }

  /**
   * Every type of the default list has an extension.
   */
  public function testEveryDefaultTypeHasAnExtension(): void
  {
    foreach (RemoteFileImporter::DEFAULT_MIME_TYPES as $mimeType)
    {
      self::assertNotSame([], MimeTypes::getDefault()->getExtensions($mimeType), $mimeType);
    }
  }

  /**
   * @param string   $messageKey
   * @param callable $import
   *
   * @return RemoteFileImportException
   */
  private function assertRefused(string $messageKey, callable $import): RemoteFileImportException
  {
    try
    {
      $import();
    }
    catch (RemoteFileImportException $exception)
    {
      self::assertSame($messageKey, $exception->getMessageKey());

      return $exception;
    }
    self::fail("A RemoteFileImportException {$messageKey} was expected.");
  }

  /**
   * Files stored in the folder of the field.
   *
   * @return list<string>
   */
  private function storedFiles(): array
  {
    $folder = "{$this->root}/uploads/picture/image";

    $entries = is_dir($folder) ? scandir($folder) : false;

    return false === $entries ? [] : array_values(array_diff($entries, ['.', '..']));
  }

  /**
   * The field "image" of PictureEntity, with the MIME types given (and an altField when given).
   *
   * @param MockHttpClient $client
   * @param list<string>   $mimeTypes
   * @param string|null    $sizeMax
   * @param string|null    $altField
   *
   * @return RemoteFileImporter<object>
   */
  private function importer(MockHttpClient $client, array $mimeTypes, ?string $sizeMax = null, ?string $altField = null): RemoteFileImporter
  {
    $uploadParameters = new UploadParameters('default_file', mimeTypes: $mimeTypes, sizeMax: $sizeMax, altField: $altField);
    $uploadParameters->keyname = 'image';
    $entityMapping = new EntityMapping(PictureEntity::class, 'picture');
    /** @var FieldFileMapping<PictureEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/picture", "{$this->root}/thumbnail/picture"));
    $entityMapping->addFieldMapping('image', $fieldFileMapping);
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturnCallback(static fn (string $class, string $mappingClass, string $fieldname): mixed => class_exists($mappingClass) ? $entityMapping->getFieldsMappingByFieldname($mappingClass, $fieldname) : null);
    $uploader = new FileUploader($this->createStub(Mapping::class), $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), new Image(Imagine::class, new Compression(new CompressionConfiguration([]))));

    return new RemoteFileImporter($mapping, $uploader, '10M', 10.0, $client);
  }
}
