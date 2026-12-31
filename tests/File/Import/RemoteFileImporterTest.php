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
use Austral\EntityFileBundle\Exception\TooManyPixelsException;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Import\RemoteFileImporter;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\Tests\Fixtures\PictureEntity;
use Austral\EntityFileBundle\Tests\Fixtures\PngHeader;
use Imagine\Gd\Imagine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Import of a picture from an HTTPS address into the field "image" of a PictureEntity, with real files in a temporary
 * folder and a MockHttpClient behind NoPrivateNetworkHttpClient. The public addresses are IP addresses, so that no DNS
 * resolution is needed.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(RemoteFileImporter::class)]
#[CoversClass(RemoteFileImportException::class)]
final class RemoteFileImporterTest extends TestCase
{
  private const string URL = 'https://93.184.215.14/photos/Mon%20Image.PNG?size=large';

  /**
   * Start of an AVIF file (box "ftyp" of brand "avif"), detected as image/avif.
   */
  private const string AVIF = "\x00\x00\x00\x1cftypavif\x00\x00\x00\x00avifmif1miaf\x00\x00\x00\x00";

  /**
   * @var string
   */
  private string $root;

  /**
   * @var AbstractLogger&object{records: list<array{string, string, array<string, mixed>}>}
   */
  private AbstractLogger $logger;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-import-'.bin2hex(random_bytes(6));
    $this->logger = new class extends AbstractLogger {
      /**
       * @var list<array{string, string, array<string, mixed>}>
       */
      public array $records = [];

      /**
       * @param array<string, mixed> $context
       */
      public function log($level, string|\Stringable $message, array $context = []): void
      {
        $this->records[] = [\is_string($level) ? $level : '', (string) $message, $context];
      }
    };
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    new Filesystem()->remove($this->root);
  }

  /**
   * The picture is stored by FileUploader (cleaned name, folder of the field, WebP copy), the former file is deleted,
   * the alternative text is written and the temporary file is removed.
   */
  public function testThePictureIsStoredWithItsAlternativeText(): void
  {
    $entity = new PictureEntity();
    $entity->setImage('old__UNIQID__a.png');
    mkdir("{$this->root}/uploads/picture/image", 0o777, true);
    file_put_contents("{$this->root}/uploads/picture/image/old__UNIQID__a.png", self::png());
    $temporaryFiles = self::temporaryFiles();
    $client = new MockHttpClient([new MockResponse(self::png(), ['response_headers' => ['content-type' => 'image/png']])]);

    $value = $this->importer($client)->import($entity, 'image', self::URL, '  A red bicycle  ');

    self::assertSame($value, $entity->getImage());
    self::assertMatchesRegularExpression('/^mon-image__UNIQID__[0-9a-f]+\.png$/', $value);
    self::assertFileExists("{$this->root}/uploads/picture/image/{$value}");
    self::assertSame('image/png', mime_content_type("{$this->root}/uploads/picture/image/{$value}"));
    self::assertFileDoesNotExist("{$this->root}/uploads/picture/image/old__UNIQID__a.png");
    self::assertSame('A red bicycle', $entity->getImageAlt());
    self::assertSame($temporaryFiles, self::temporaryFiles());
    self::assertSame(1, $client->getRequestsCount());
    self::assertSame([], $this->logger->records);
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function pictures(): iterable
  {
    yield 'JPEG' => [self::picture('imagejpeg'), 'jpg'];
    yield 'GIF' => [self::picture('imagegif'), 'gif'];
    yield 'WebP' => [self::picture('imagewebp'), 'webp'];
  }

  /**
   * The type is read from the content: an address without extension and a wrong Content-Type change nothing.
   */
  #[DataProvider('pictures')]
  public function testTheTypeIsReadFromTheContent(string $content, string $extension): void
  {
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse($content, ['response_headers' => ['content-type' => 'text/html']])]);

    $value = $this->importer($client)->import($entity, 'image', 'https://93.184.215.14/download', 'Alt');

    self::assertMatchesRegularExpression("/^download__UNIQID__[0-9a-f]+\\.{$extension}$/", $value);
  }

  /**
   * Without altField, the alternative text is optional; a name that cannot be cleaned becomes "image".
   */
  public function testWithoutAltFieldTheAlternativeTextIsOptional(): void
  {
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse(self::png())]);

    $value = $this->importer($client, altField: null)->import($entity, 'image', 'https://93.184.215.14/%E2%9C%93/');

    self::assertMatchesRegularExpression('/^image__UNIQID__[0-9a-f]+\.png$/', $value);
    self::assertNull($entity->getImageAlt());
  }

  /**
   * The port 443 can be written in the address.
   */
  public function testThePort443IsAccepted(): void
  {
    $client = new MockHttpClient([new MockResponse(self::png())]);

    $value = $this->importer($client)->import(new PictureEntity(), 'image', 'https://93.184.215.14:443/photo.png', 'Alt');

    self::assertStringStartsWith('photo__UNIQID__', $value);
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function refusedAddresses(): iterable
  {
    yield 'http' => ['http://93.184.215.14/a.png', RemoteFileImportException::HTTPS_ONLY];
    yield 'ftp' => ['ftp://93.184.215.14/a.png', RemoteFileImportException::HTTPS_ONLY];
    yield 'file' => ['file:///etc/passwd', RemoteFileImportException::INVALID_URL];
    yield 'relative' => ['/a.png', RemoteFileImportException::INVALID_URL];
    yield 'not an address' => ['a picture', RemoteFileImportException::INVALID_URL];
    yield 'space' => ['https://93.184.215.14/a b.png', RemoteFileImportException::INVALID_URL];
    yield 'backslash' => ['https://93.184.215.14\\@10.0.0.1/a.png', RemoteFileImportException::INVALID_URL];
    yield 'user' => ['https://user@93.184.215.14/a.png', RemoteFileImportException::CREDENTIALS];
    yield 'user and password' => ['https://user:secret@93.184.215.14/a.png', RemoteFileImportException::CREDENTIALS];
    yield 'another port' => ['https://93.184.215.14:8443/a.png', RemoteFileImportException::PORT];
    yield 'port 80 in HTTPS' => ['https://93.184.215.14:80/a.png', RemoteFileImportException::PORT];
    yield 'loopback' => ['https://127.0.0.1/a.png', RemoteFileImportException::BLOCKED];
    yield 'private network' => ['https://10.0.0.5/a.png', RemoteFileImportException::BLOCKED];
    yield 'private network 192.168' => ['https://192.168.1.10/a.png', RemoteFileImportException::BLOCKED];
    yield 'cloud metadata' => ['https://169.254.169.254/latest/meta-data/', RemoteFileImportException::BLOCKED];
    yield 'reserved' => ['https://0.0.0.0/a.png', RemoteFileImportException::BLOCKED];
    yield 'IPv6 loopback' => ['https://[::1]/a.png', RemoteFileImportException::BLOCKED];
    yield 'IPv4-mapped IPv6' => ['https://[::ffff:127.0.0.1]/a.png', RemoteFileImportException::BLOCKED];
  }

  /**
   * Refused before any request.
   */
  #[DataProvider('refusedAddresses')]
  public function testTheAddressIsRefused(string $url, string $messageKey): void
  {
    $client = $this->clientWithoutRequest();

    $this->assertRefused($messageKey, fn () => $this->importer($client)->import(new PictureEntity(), 'image', $url, 'Alt'));
    self::assertSame(0, $client->getRequestsCount());
  }

  /**
   * A name resolved to a private address is refused after the DNS resolution.
   */
  public function testANameResolvedToAPrivateAddressIsRefused(): void
  {
    $addresses = gethostbynamel('localhost');
    if (!$addresses || !str_starts_with($addresses[0], '127.'))
    {
      self::markTestSkipped('"localhost" is not resolved to a loopback address here.');
    }
    $client = $this->clientWithoutRequest();

    $this->assertRefused(RemoteFileImportException::BLOCKED, fn () => $this->importer($client)->import(new PictureEntity(), 'image', 'https://localhost/a.png', 'Alt'));
    self::assertSame(0, $client->getRequestsCount());
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function refusedRedirections(): iterable
  {
    yield 'to a private address' => ['https://10.0.0.5/a.png', RemoteFileImportException::BLOCKED];
    yield 'to the loopback' => ['https://127.0.0.1/a.png', RemoteFileImportException::BLOCKED];
    yield 'to another port' => ['https://93.184.215.15:8443/a.png', RemoteFileImportException::PORT];
    yield 'to http' => ['http://93.184.215.15/a.png', RemoteFileImportException::HTTPS_ONLY];
    yield 'with credentials' => ['https://user:secret@93.184.215.15/a.png', RemoteFileImportException::CREDENTIALS];
  }

  /**
   * Every redirection is checked like the first address: the target is never requested.
   */
  #[DataProvider('refusedRedirections')]
  public function testARedirectionIsRefused(string $location, string $messageKey): void
  {
    $client = new MockHttpClient([
      new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => $location]]),
      new MockResponse(self::png()),
    ]);

    $this->assertRefused($messageKey, fn () => $this->importer($client)->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame(1, $client->getRequestsCount());
  }

  /**
   * At most MAX_REDIRECTS redirections, each one in HTTPS.
   */
  public function testRedirectionsAreFollowedUpToTheLimit(): void
  {
    $redirections = [];
    for ($index = 1; $index <= RemoteFileImporter::MAX_REDIRECTS; ++$index)
    {
      $redirections[] = new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => "https://93.184.215.1{$index}/step-{$index}.png"]]);
    }
    $client = new MockHttpClient([...$redirections, new MockResponse(self::png())]);

    $value = $this->importer($client)->import(new PictureEntity(), 'image', self::URL, 'Alt');

    self::assertMatchesRegularExpression('/^mon-image__UNIQID__/', $value, 'The name comes from the address given.');
    self::assertSame(RemoteFileImporter::MAX_REDIRECTS + 1, $client->getRequestsCount());

    $redirections = [];
    for ($index = 0; $index <= RemoteFileImporter::MAX_REDIRECTS; ++$index)
    {
      $redirections[] = new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => '/next.png']]);
    }
    $client = new MockHttpClient([...$redirections, new MockResponse(self::png())]);

    $exception = $this->assertRefused(RemoteFileImportException::TOO_MANY_REDIRECTS, fn () => $this->importer($client)->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame(['%max%' => '3'], $exception->getMessageParameters());
    self::assertSame(RemoteFileImporter::MAX_REDIRECTS + 1, $client->getRequestsCount());
  }

  /**
   * A size announced above the maximum is refused before the download: the body sent is small (the Content-Encoding
   * header keeps MockResponse from comparing it with the Content-Length).
   */
  public function testAnAnnouncedSizeAboveTheMaximumIsRefused(): void
  {
    $temporaryFiles = self::temporaryFiles();
    $client = new MockHttpClient([new MockResponse(self::png(), ['response_headers' => ['content-length' => (string) (10 * 1024 * 1024 + 1), 'content-encoding' => 'identity']])]);

    $exception = $this->assertRefused(RemoteFileImportException::TOO_LARGE, fn () => $this->importer($client)->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame(['%limit%' => '10M'], $exception->getMessageParameters());
    self::assertSame($temporaryFiles, self::temporaryFiles());
  }

  /**
   * Without announced size, the download stops as soon as it goes above the maximum (here the sizeMax of the field,
   * lower than the configuration). MockResponse sends the whole body at once: the stop itself is not observed.
   */
  public function testTheDownloadStopsAboveTheMaximumSize(): void
  {
    $temporaryFiles = self::temporaryFiles();
    $client = new MockHttpClient([new MockResponse([str_repeat('a', 3000), str_repeat('b', 3000)])]);
    $entity = new PictureEntity();

    $exception = $this->assertRefused(RemoteFileImportException::TOO_LARGE, fn () => $this->importer($client, sizeMax: '4k')->import($entity, 'image', self::URL, 'Alt'));
    self::assertSame(['%limit%' => '4k'], $exception->getMessageParameters());
    self::assertSame($temporaryFiles, self::temporaryFiles());
    self::assertNull($entity->getImage());
    self::assertFalse(is_dir("{$this->root}/uploads"), 'Nothing is written in the folder of the field.');
  }

  /**
   * The maximum size of the configuration applies when the field has a higher one.
   */
  public function testTheConfigurationLimitsTheSizeOfTheField(): void
  {
    $client = new MockHttpClient([new MockResponse(str_repeat('a', 3000))]);
    $importer = new RemoteFileImporter($this->mapping('100M'), $this->uploader(), '2k', 10.0, $client);

    $this->assertRefused(RemoteFileImportException::TOO_LARGE, fn () => $importer->import(new PictureEntity(), 'image', self::URL, 'Alt'));
  }

  /**
   * @return iterable<string, array{string, list<string>, string}>
   */
  public static function refusedContents(): iterable
  {
    yield 'text named .png, the field accepts PNG only' => ['Hello, I am not a picture.', ['image/png'], RemoteFileImportException::MIME_TYPE];
    yield 'HTML' => ['<!DOCTYPE html><html><body>Not found</body></html>', [], RemoteFileImportException::REFUSED_TYPE];
    yield 'SVG' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>', [], RemoteFileImportException::SVG];
    yield 'SVG accepted by the field' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>', ['image/svg+xml', 'image/png'], RemoteFileImportException::SVG];
    yield 'JPEG, the field accepts PNG only' => [self::picture('imagejpeg'), ['image/png'], RemoteFileImportException::MIME_TYPE];
    yield 'AVIF (not handled by Austral)' => [self::AVIF, [], RemoteFileImportException::MIME_TYPE];
    yield 'AVIF accepted by the field' => [self::AVIF, ['image/avif', 'image/png'], RemoteFileImportException::MIME_TYPE];
    yield 'PDF, the field accepts PNG only' => ["%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF", ['image/png'], RemoteFileImportException::MIME_TYPE];
  }

  /**
   * The type is read from the content: never from the extension of the address or from the Content-Type.
   *
   * @param list<string> $mimeTypes MIME types of the field
   */
  #[DataProvider('refusedContents')]
  public function testTheContentIsRefused(string $content, array $mimeTypes, string $messageKey): void
  {
    $temporaryFiles = self::temporaryFiles();
    $client = new MockHttpClient([new MockResponse($content, ['response_headers' => ['content-type' => 'image/png']])]);
    $entity = new PictureEntity();

    $this->assertRefused($messageKey, fn () => $this->importer($client, mimeTypes: $mimeTypes)->import($entity, 'image', 'https://93.184.215.14/a.png', 'Alt'));
    self::assertNull($entity->getImage());
    self::assertNull($entity->getImageAlt());
    self::assertFalse(is_dir("{$this->root}/uploads"), 'Nothing is written in the folder of the field.');
    self::assertSame($temporaryFiles, self::temporaryFiles());
  }

  /**
   * @return iterable<string, array{list<string>, list<string>}>
   */
  public static function fieldMimeTypes(): iterable
  {
    yield 'no MIME type' => [[], RemoteFileImporter::DEFAULT_MIME_TYPES];
    yield 'default_image' => [['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg', 'image/svg+xml'], ['image/jpeg', 'image/png', 'image/gif']];
    yield 'image/jpg only' => [['image/jpg'], ['image/jpeg']];
    yield 'every image' => [['image/*'], ['image/*']];
    yield 'every type' => [['*/*'], ['*/*']];
    yield 'PDF only' => [['Application/PDF'], ['application/pdf']];
    yield 'AVIF only' => [['image/avif'], []];
    yield 'types always refused only' => [['text/html', 'application/xhtml+xml', 'text/x-php', 'application/x-httpd-php', 'application/rss+xml'], []];
  }

  /**
   * @param list<string> $mimeTypes
   * @param list<string> $expected
   */
  #[DataProvider('fieldMimeTypes')]
  public function testTheAcceptedMimeTypesOfAField(array $mimeTypes, array $expected): void
  {
    $fieldFileMapping = new FieldFileMapping(new UploadParameters('default_image', mimeTypes: $mimeTypes), new Path());

    self::assertSame($expected, $this->importer($this->clientWithoutRequest())->acceptedMimeTypes($fieldFileMapping));
  }

  /**
   * A field that accepts nothing that can be imported is refused before any request.
   */
  public function testAFieldWithoutAcceptedTypeIsRefused(): void
  {
    $client = $this->clientWithoutRequest();

    $exception = $this->assertRefused(RemoteFileImportException::NO_ACCEPTED_TYPE, fn () => $this->importer($client, mimeTypes: ['text/html', 'image/avif'])->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame('text/html, image/avif', $exception->getMessageParameters()['%accepted%']);
    self::assertSame('image', $exception->getMessageParameters()['%field%']);
    self::assertSame(0, $client->getRequestsCount());
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function missingAlternativeTexts(): iterable
  {
    yield 'null' => [null];
    yield 'empty' => [''];
    yield 'spaces' => ['   '];
  }

  /**
   * With an altField, the alternative text of a picture is required: refused before any request when the field accepts
   * pictures only.
   */
  #[DataProvider('missingAlternativeTexts')]
  public function testTheAlternativeTextIsRequiredWithAnAltField(?string $alt): void
  {
    $client = $this->clientWithoutRequest();
    $entity = new PictureEntity();

    $exception = $this->assertRefused(RemoteFileImportException::ALT_REQUIRED, fn () => $this->importer($client, mimeTypes: ['image/jpeg', 'image/png'])->import($entity, 'image', self::URL, $alt));
    self::assertSame(['%field%' => 'image'], $exception->getMessageParameters());
    self::assertSame(0, $client->getRequestsCount());
    self::assertNull($entity->getImage());
  }

  /**
   * A field that accepts other files too: the picture downloaded without alternative text is refused, nothing is
   * stored.
   */
  #[DataProvider('missingAlternativeTexts')]
  public function testThePictureWithoutAlternativeTextIsRefusedAfterTheDownload(?string $alt): void
  {
    $client = new MockHttpClient([new MockResponse(self::png())]);
    $entity = new PictureEntity();

    $this->assertRefused(RemoteFileImportException::ALT_REQUIRED, fn () => $this->importer($client)->import($entity, 'image', self::URL, $alt));
    self::assertSame(1, $client->getRequestsCount());
    self::assertNull($entity->getImage());
    self::assertFalse(is_dir("{$this->root}/uploads"), 'Nothing is written in the folder of the field.');
  }

  /**
   * An unknown field is refused before any request.
   */
  public function testAnUnknownFieldIsRefused(): void
  {
    $client = $this->clientWithoutRequest();

    $exception = $this->assertRefused(RemoteFileImportException::UNKNOWN_FIELD, fn () => $this->importer($client)->import(new PictureEntity(), 'imageAlt', self::URL, 'Alt'));
    self::assertSame(['%field%' => 'imageAlt'], $exception->getMessageParameters());
  }

  /**
   * @return iterable<string, array{MockResponse, string, array<string, string>}>
   */
  public static function failedDownloads(): iterable
  {
    yield 'not found' => [new MockResponse('Not found', ['http_code' => 404]), RemoteFileImportException::HTTP_STATUS, ['%status%' => '404']];
    yield 'server error' => [new MockResponse('Error', ['http_code' => 500]), RemoteFileImportException::HTTP_STATUS, ['%status%' => '500']];
    yield 'redirection without location' => [new MockResponse('', ['http_code' => 302]), RemoteFileImportException::HTTP_STATUS, ['%status%' => '302']];
    yield 'empty' => [new MockResponse(''), RemoteFileImportException::EMPTY_FILE, []];
    yield 'transport error' => [new MockResponse('', ['error' => 'Connection refused for "https://93.184.215.14/".']), RemoteFileImportException::UNREACHABLE, []];
  }

  /**
   * The public message holds no internal detail: the cause is kept as previous exception, for the logs only.
   *
   * @param array<string, string> $parameters
   */
  #[DataProvider('failedDownloads')]
  public function testAFailedDownloadIsRefused(MockResponse $response, string $messageKey, array $parameters): void
  {
    $temporaryFiles = self::temporaryFiles();

    $exception = $this->assertRefused($messageKey, fn () => $this->importer(new MockHttpClient([$response]))->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame($parameters, $exception->getMessageParameters());
    self::assertStringNotContainsString('93.184.215.14', $exception->getMessage());
    self::assertSame($temporaryFiles, self::temporaryFiles());
  }

  /**
   * A refusal is logged with its reason and the host, never with the path or the query of the address.
   */
  public function testARefusalIsLoggedWithoutTheAddress(): void
  {
    $this->assertRefused(RemoteFileImportException::BLOCKED, fn () => $this->importer($this->clientWithoutRequest())->import(new PictureEntity(), 'image', 'https://10.0.0.5/secret/path.png?token=abc', 'Alt'));

    self::assertCount(1, $this->logger->records);
    [$level, $message, $context] = $this->logger->records[0];
    self::assertSame('notice', $level);
    self::assertSame('Import of a remote file refused: {reason}.', $message);
    self::assertSame(RemoteFileImportException::BLOCKED, $context['reason']);
    self::assertSame('10.0.0.5', $context['host']);
    self::assertSame('image', $context['field']);
    self::assertStringNotContainsString('token', (string) json_encode($context));
    self::assertStringNotContainsString('secret', (string) json_encode($context));
  }

  /**
   * One deadline (3 times the timeout) for the whole download: each request receives the remaining time, and a
   * redirection after the deadline is refused without being requested.
   */
  public function testOneDeadlineBoundsTheWholeDownload(): void
  {
    $maxDurations = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$maxDurations): MockResponse {
      $maxDurations[] = $options['max_duration'];

      return \count($maxDurations) < 3
        ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => '/next-'.\count($maxDurations).'.png']])
        : new MockResponse(self::png());
    });

    $this->importer($client)->import(new PictureEntity(), 'image', self::URL, 'Alt');

    self::assertCount(3, $maxDurations);
    self::assertLessThanOrEqual(30.0, $maxDurations[0]);
    self::assertGreaterThan(29.0, $maxDurations[0]);
    self::assertLessThanOrEqual($maxDurations[0], $maxDurations[1]);
    self::assertLessThanOrEqual($maxDurations[1], $maxDurations[2]);

    $slowClient = new MockHttpClient(static function (): MockResponse {
      usleep(20000);

      return new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => '/next.png']]);
    });
    $importer = new RemoteFileImporter($this->mapping(), $this->uploader(), '10M', 0.005, $slowClient);

    $exception = $this->assertRefused(RemoteFileImportException::TIMEOUT, fn () => $importer->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame(['%seconds%' => '0'], $exception->getMessageParameters());
    self::assertSame(1, $slowClient->getRequestsCount());
  }

  /**
   * The max_duration reached by the client is a refusal for the duration.
   */
  public function testAMaxDurationReachedIsATimeout(): void
  {
    $client = new MockHttpClient([new MockResponse('', ['error' => 'Max duration was reached for "https://93.184.215.14/".'])]);

    $exception = $this->assertRefused(RemoteFileImportException::TIMEOUT, fn () => $this->importer($client)->import(new PictureEntity(), 'image', self::URL, 'Alt'));
    self::assertSame(['%seconds%' => '30'], $exception->getMessageParameters());
  }

  /**
   * A PNG of 30000 x 30000 pixels in a few bytes (pixel flood): refused from its header, never decoded.
   */
  public function testAPictureAboveTheMaximumNumberOfPixelsIsRefused(): void
  {
    $temporaryFiles = self::temporaryFiles();
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse(PngHeader::content(30000, 30000))]);

    $exception = $this->assertRefused(RemoteFileImportException::TOO_MANY_PIXELS, fn () => $this->importer($client)->import($entity, 'image', self::URL, 'Alt'));

    self::assertSame(['%width%' => '30000', '%height%' => '30000', '%maxPixels%' => '40000000'], $exception->getMessageParameters());
    self::assertInstanceOf(TooManyPixelsException::class, $exception->getPrevious());
    self::assertFalse(is_dir("{$this->root}/uploads"), 'Nothing is written in the folder of the field.');
    self::assertNull($entity->getImage());
    self::assertNull($entity->getImageAlt());
    self::assertSame($temporaryFiles, self::temporaryFiles());
  }

  /**
   * @return iterable<string, array{string, bool}>
   */
  public static function invalidPictures(): iterable
  {
    yield 'PNG with a truncated header' => ["\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00", false];
    yield 'PNG of 0 x 0 pixels' => [PngHeader::content(0, 0), false];
    yield 'PNG header with data GD cannot decode' => [PngHeader::content(10, 10), true];
  }

  /**
   * A picture that cannot be read or processed leaves no file in the folder of the field, and the message holds no
   * path.
   */
  #[DataProvider('invalidPictures')]
  public function testAPictureThatCannotBeProcessedIsRefused(string $content, bool $withPrevious): void
  {
    $temporaryFiles = self::temporaryFiles();
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse($content)]);

    $exception = $this->assertRefused(RemoteFileImportException::INVALID_IMAGE, fn () => $this->importer($client)->import($entity, 'image', self::URL, 'Alt'));

    self::assertSame($withPrevious, null !== $exception->getPrevious());
    self::assertSame(RemoteFileImportException::INVALID_IMAGE, $exception->getMessage());
    self::assertSame([], is_dir("{$this->root}/uploads/picture/image") ? array_values(array_diff((array) scandir("{$this->root}/uploads/picture/image"), ['.', '..'])) : []);
    self::assertNull($entity->getImage());
    self::assertSame($temporaryFiles, self::temporaryFiles());
  }

  /**
   * The alternative text is written without control characters (nor bidirectional controls), spaces collapsed.
   */
  public function testTheAlternativeTextIsCleaned(): void
  {
    $entity = new PictureEntity();
    $client = new MockHttpClient([new MockResponse(self::png()), new MockResponse(self::png())]);

    $this->importer($client)->import($entity, 'image', self::URL, " A\x00red\t\tbike\u{202E}\nin  Nantes\x7f\u{200B}\u{200E}\u{FEFF}\u{061C}2026 ");
    self::assertSame('A red bike in Nantes 2026', $entity->getImageAlt(), 'Cc and Cf (U+202E, U+200B, U+200E, U+FEFF, U+061C) removed.');

    $alt = str_repeat('é', RemoteFileImporter::ALT_MAX_LENGTH);
    $this->importer($client)->import($entity, 'image', self::URL, $alt);
    self::assertSame($alt, $entity->getImageAlt(), 'The maximum length is counted in characters.');
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function invalidAlternativeTexts(): iterable
  {
    yield 'too long' => [str_repeat('a', RemoteFileImporter::ALT_MAX_LENGTH + 1), RemoteFileImportException::ALT_INVALID];
    yield 'invalid UTF-8' => ["A red \xff bike", RemoteFileImportException::ALT_INVALID];
    yield 'control characters only' => ["\x00\x01\u{202E}", RemoteFileImportException::ALT_REQUIRED];
  }

  /**
   * Refused before any request (a text reduced to nothing is missing: required by a field that accepts pictures only).
   */
  #[DataProvider('invalidAlternativeTexts')]
  public function testAnInvalidAlternativeTextIsRefused(string $alt, string $messageKey): void
  {
    $client = $this->clientWithoutRequest();
    $entity = new PictureEntity();

    $this->assertRefused($messageKey, fn () => $this->importer($client, mimeTypes: ['image/jpeg', 'image/png'])->import($entity, 'image', self::URL, $alt));
    self::assertSame(0, $client->getRequestsCount());
    self::assertNull($entity->getImageAlt());
  }

  /**
   * The dedicated client never uses a proxy, not even the one of the environment (HTTPS_PROXY): a proxy would resolve
   * the names itself.
   */
  public function testTheDedicatedClientNeverUsesAProxy(): void
  {
    $defaultOptions = self::dedicatedClientOptions(new RemoteFileImporter($this->mapping(), $this->uploader()));

    self::assertSame('*', $defaultOptions['no_proxy']);
    self::assertNull($defaultOptions['proxy']);
  }

  /**
   * @return iterable<string, array{int|string, float}>
   */
  public static function invalidSettings(): iterable
  {
    yield 'size 0' => [0, 10.0];
    yield 'size not readable' => ['ten megabytes', 10.0];
    yield 'timeout 0' => ['10M', 0.0];
    yield 'negative timeout' => ['10M', -1.0];
  }

  #[DataProvider('invalidSettings')]
  public function testInvalidSettingsAreRefused(int|string $maxSize, float $timeout): void
  {
    $this->expectException(\InvalidArgumentException::class);

    new RemoteFileImporter($this->mapping(), $this->uploader(), $maxSize, $timeout, $this->clientWithoutRequest());
  }

  /**
   * The reset of the importer between two requests of a worker reaches the client of the downloads: the decorator that
   * refuses the private networks, then the client it decorates.
   */
  public function testResetReachesTheClientOfTheDownloads(): void
  {
    $mock = new MockHttpClient([new MockResponse(self::png())]);
    $importer = $this->importer($mock);
    $importer->import(new PictureEntity(), 'image', self::URL, 'Alt');

    $client = new \ReflectionProperty(RemoteFileImporter::class, 'client')->getValue($importer);
    self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);
    self::assertSame(1, $mock->getRequestsCount());
    $importer->reset();
    self::assertSame(0, $mock->getRequestsCount());
  }

  /**
   * Runs an import that must be refused with a translation key.
   *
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
      self::assertSame('austral', $exception->getTranslationDomain());

      return $exception;
    }
    self::fail("A RemoteFileImportException {$messageKey} was expected.");
  }

  /**
   * Default options of the client created by the importer, behind NoPrivateNetworkHttpClient.
   *
   * @param RemoteFileImporter<object> $importer
   *
   * @return array<string, mixed>
   */
  private static function dedicatedClientOptions(RemoteFileImporter $importer): array
  {
    $client = new \ReflectionMethod($importer, 'client')->invoke($importer);
    self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);
    $decorated = new \ReflectionProperty($client, 'client')->getValue($client);
    self::assertIsObject($decorated);
    $options = new \ReflectionProperty($decorated, 'defaultOptions')->getValue($decorated);
    self::assertIsArray($options);

    return $options;
  }

  /**
   * A client that fails the test when it sends a request.
   *
   * @return MockHttpClient
   */
  private function clientWithoutRequest(): MockHttpClient
  {
    return new MockHttpClient(static function (string $method, string $url): ResponseInterface {
      self::fail("No request was expected, {$method} {$url} sent.");
    });
  }

  /**
   * @param MockHttpClient $client
   * @param string|null    $altField
   * @param list<string>   $mimeTypes
   * @param string|null    $sizeMax
   *
   * @return RemoteFileImporter<object>
   */
  private function importer(MockHttpClient $client, ?string $altField = 'imageAlt', array $mimeTypes = [], ?string $sizeMax = null): RemoteFileImporter
  {
    return new RemoteFileImporter($this->mapping($sizeMax, $altField, $mimeTypes), $this->uploader(), '10M', 10.0, $client, $this->logger);
  }

  /**
   * Maps the field "image" of PictureEntity in the temporary folder.
   *
   * @param string|null  $sizeMax
   * @param string|null  $altField
   * @param list<string> $mimeTypes
   *
   * @return Mapping<object>
   */
  private function mapping(?string $sizeMax = null, ?string $altField = 'imageAlt', array $mimeTypes = []): Mapping
  {
    $uploadParameters = new UploadParameters('default_image', mimeTypes: $mimeTypes, sizeMax: $sizeMax, altField: $altField);
    $uploadParameters->keyname = 'image';
    $entityMapping = new EntityMapping(PictureEntity::class, 'picture');
    /** @var FieldFileMapping<PictureEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$this->root}/uploads/picture", "{$this->root}/thumbnail/picture"));
    $entityMapping->addFieldMapping('image', $fieldFileMapping);
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getFieldsMappingByFieldname')->willReturnCallback(static fn (string $class, string $mappingClass, string $fieldname): mixed => $entityMapping->getFieldsMappingByFieldname($mappingClass, $fieldname));
    $mapping->method('getFieldsMappingByClass')->willReturnCallback(static fn (string $class, string $mappingClass): array => $entityMapping->getFieldsMappingByClass($mappingClass));

    return $mapping;
  }

  /**
   * @return FileUploader<object>
   */
  private function uploader(): FileUploader
  {
    $image = new Image(Imagine::class, new Compression(new CompressionConfiguration([])));

    return new FileUploader($this->createStub(Mapping::class), $this->createStub(Cropper::class), $this->createStub(CropperConfiguration::class), $image);
  }

  /**
   * @return string
   */
  private static function png(): string
  {
    return self::picture('imagepng');
  }

  /**
   * A small picture written by a GD function (imagepng, imagejpeg, imagegif, imagewebp).
   *
   * @param callable(\GdImage, null): bool $write
   *
   * @return string
   */
  private static function picture(callable $write): string
  {
    ob_start();
    $write(imagecreatetruecolor(12, 10), null);

    return (string) ob_get_clean();
  }

  /**
   * Temporary files of the importer, sorted.
   *
   * @return list<string>
   */
  private static function temporaryFiles(): array
  {
    $files = glob(sys_get_temp_dir().'/austral-import-*') ?: [];
    sort($files);

    return $files;
  }
}
