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

namespace Austral\EntityFileBundle\File\Import;

use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Exception\RemoteFileImportException;
use Austral\EntityFileBundle\Exception\TooManyPixelsException;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\ToolsBundle\AustralTools;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Imports a file (a picture, a PDF, a document…) from a public HTTPS address into a file field of an entity, by the
 * same path as a file sent by the administration (FileUploader::uploadFile(): name, folder, processing of the picture,
 * deletion of the former file and of its thumbnails). The entity is not saved: the caller persists and flushes it. The
 * former file is deleted after that flush; the imported file is removed at the end of the request if the entity is
 * never saved.
 *
 * Types: read from the content (never from the extension or the Content-Type header), accepted when the field accepts
 * them (its mimeTypes, DEFAULT_MIME_TYPES when it declares none). Pictures: JPEG, PNG, WebP or GIF only
 * (ACCEPTED_MIME_TYPES). Always refused, whatever the field accepts: SVG, web pages, XML, scripts and programs
 * (REFUSED_MIME_TYPES, REFUSED_MIME_TYPE_PATTERNS), and a file whose beginning holds a script, a web page or the
 * signature of a program (polyglot). The extension of the stored file comes from the type read.
 *
 * Protections: HTTPS on port 443 only (every redirection too, at most MAX_REDIRECTS), no credentials in the address,
 * private, local and reserved networks refused after the DNS resolution (NoPrivateNetworkHttpClient; the import always
 * connects directly, never through a proxy), one deadline for the whole download (3 times the timeout, redirections
 * included; the DNS resolution made by NoPrivateNetworkHttpClient is not part of it, it cannot be bounded), download
 * streamed to a temporary file and stopped above the maximum size, type read from the content, dimensions of a picture
 * read from the header and limited by max_pixels before any decoding, nothing left in the folder of the field when the
 * file cannot be stored.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class RemoteFileImporter implements ResetInterface
{
  /**
   * Maximum number of redirections followed, each one in HTTPS.
   */
  public const int MAX_REDIRECTS = 3;

  /**
   * Pictures that can be imported, read from the content of the file: another picture type (SVG, AVIF, BMP…) is
   * refused, whatever the field accepts.
   *
   * @var list<string>
   */
  public const array ACCEPTED_MIME_TYPES = [
    'image/jpeg',
    'image/png',
    'image/webp',
    'image/gif',
  ];

  /**
   * Types accepted by a field that declares no MIME type: the pictures of ACCEPTED_MIME_TYPES, PDF, the documents of
   * LibreOffice (odt, ods, odp) and of Microsoft Office (docx, xlsx, pptx, doc, xls, ppt), plain text, CSV, RTF and ZIP
   * (stored as it is, never extracted).
   *
   * @var list<string>
   */
  public const array DEFAULT_MIME_TYPES = [
    ...self::ACCEPTED_MIME_TYPES,
    'application/pdf',
    'application/vnd.oasis.opendocument.text',
    'application/vnd.oasis.opendocument.spreadsheet',
    'application/vnd.oasis.opendocument.presentation',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/msword',
    'application/vnd.ms-excel',
    'application/vnd.ms-powerpoint',
    'text/plain',
    'text/csv',
    'application/rtf',
    'text/rtf',
    'application/zip',
  ];

  /**
   * Types always refused, even by a field that accepts every type ("*\/*"): web pages, SVG, XML, JavaScript, PHP and
   * scripts, programs and binaries. REFUSED_MIME_TYPE_PATTERNS completes them.
   *
   * @var list<string>
   */
  public const array REFUSED_MIME_TYPES = [
    'text/html',
    'application/xhtml+xml',
    'image/svg+xml',
    'image/svg',
    'text/xml',
    'application/xml',
    'text/javascript',
    'application/javascript',
    'application/x-javascript',
    'text/ecmascript',
    'application/ecmascript',
    'text/x-php',
    'application/x-php',
    'text/x-shellscript',
    'application/x-shellscript',
    'application/x-sh',
    'text/x-sh',
    'application/x-csh',
    'text/x-python',
    'text/x-perl',
    'application/x-perl',
    'text/x-ruby',
    'application/x-ruby',
    'text/x-lua',
    'text/x-tcl',
    'text/x-msdos-batch',
    'application/x-bat',
    'application/x-executable',
    'application/x-sharedlib',
    'application/x-pie-executable',
    'application/x-object',
    'application/x-elf',
    'application/x-coff',
    'application/x-mach-binary',
    'application/x-dosexec',
    'application/vnd.microsoft.portable-executable',
    'application/x-msdownload',
    'application/x-msi',
    'application/java-archive',
    'application/x-java-archive',
    'application/java-vm',
    'application/x-java-applet',
    'application/vnd.android.package-archive',
  ];

  /**
   * Patterns of the types always refused: every XML type ("+xml"), every type of a script language, the types
   * handled by a web server (application/x-httpd-*) and the messages (message/*: e-mails, MHTML).
   *
   * @var list<string>
   */
  public const array REFUSED_MIME_TYPE_PATTERNS = [
    '#\+xml$#',
    '#^message/#',
    '#^application/x-httpd-#',
    '#^text/x-script#',
    '#(javascript|ecmascript|php|shellscript|python|perl|ruby)#',
  ];

  /**
   * Extensions always refused for the stored file (the extension of the type read): a type that a browser or a server
   * could open as a page, a script, a program or a message, whatever its MIME type.
   *
   * @var list<string>
   */
  public const array REFUSED_EXTENSIONS = [
    'html', 'htm', 'shtml', 'xht', 'xhtml', 'svg', 'svgz', 'xml', 'xsl', 'js', 'mjs', 'cjs',
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'swf', 'wasm', 'hta', 'htc',
    'eml', 'mht', 'mhtml', 'exe', 'dll', 'bat', 'cmd', 'vbs', 'ps1', 'asp', 'aspx', 'jsp', 'jar',
    'appcache', 'sh', 'py', 'pl', 'cgi',
  ];

  /**
   * Beginnings of the content always refused (case insensitive, after spaces and a byte order mark): scripts, web pages
   * and XML, even inside a file of an accepted type (polyglot).
   *
   * @var list<string>
   */
  protected const array REFUSED_BEGINNINGS = ['<?php', '<?=', '<script', '<html', '<!doctype html', '<svg', '<?xml'];

  /**
   * Signatures always refused at the very start of the content (exact bytes): script with an interpreter ("#!"),
   * programs ELF, PE ("MZ"), Mach-O and Java classes.
   *
   * @var list<string>
   */
  protected const array REFUSED_SIGNATURES = ['#!', "\x7fELF", 'MZ', "\xfe\xed\xfa\xce", "\xfe\xed\xfa\xcf", "\xce\xfa\xed\xfe", "\xcf\xfa\xed\xfe", "\xca\xfe\xba\xbe"];

  /**
   * Markers refused in a file that is not a picture (case insensitive): in its first POLYGLOT_HEAD bytes, in the
   * whole file for a text (TEXT_MIME_TYPES). Some of them ("<a ", "<!--") can be found in a legitimate text that
   * speaks of HTML: such a text is refused, a compromise accepted for the security.
   *
   * @var list<string>
   */
  protected const array REFUSED_MARKERS = [
    '<?php', '<?=', '<script', '<html', '<!doctype html', '<iframe', '<svg', '<body', '<img', '<object', '<embed',
    '<meta', '<base', '<form', '<style', '<a ', '<!--', 'javascript:', '<hta:',
  ];

  /**
   * Number of bytes read at the beginning of a file that is not a picture to look for a script or a web page (read
   * with POLYGLOT_OVERLAP more bytes, so that a marker across the limit is found).
   */
  protected const int POLYGLOT_HEAD = 1024;

  /**
   * Bytes read after POLYGLOT_HEAD: the length of the longest marker, with a margin.
   */
  protected const int POLYGLOT_OVERLAP = 32;

  /**
   * Types whose whole content is searched for the markers (at most TEXT_SCAN_MAX_SIZE bytes).
   *
   * @var list<string>
   */
  protected const array TEXT_MIME_TYPES = ['text/plain', 'text/csv'];

  /**
   * Maximum number of bytes of a text searched for the markers.
   */
  protected const int TEXT_SCAN_MAX_SIZE = 10 * 1024 * 1024;

  /**
   * Maximum length of the alternative text, in characters.
   */
  public const int ALT_MAX_LENGTH = 255;

  /**
   * Other names of an accepted type, in the MIME types of a field.
   *
   * @var array<string, string>
   */
  protected const array MIME_TYPE_ALIASES = [
    'image/jpg' => 'image/jpeg',
    'image/pjpeg' => 'image/jpeg',
    'image/x-png' => 'image/png',
  ];

  /**
   * @var HttpClientInterface|null
   */
  protected ?HttpClientInterface $client = null;

  /**
   * @var int
   */
  protected int $maxSize;

  /**
   * @var AsciiSlugger
   */
  protected AsciiSlugger $slugger;

  /**
   * RemoteFileImporter constructor.
   *
   * @param Mapping<T>               $mapping
   * @param FileUploader<T>          $fileUploader
   * @param int|string               $maxSize      Maximum size in bytes, or "10M", "512k"…; the field can lower it
   * @param float                    $timeout      Idle timeout of each request in seconds; the whole download,
   *                                               redirections included, is bounded to 3 times this value
   * @param HttpClientInterface|null $httpClient   Client decorated by NoPrivateNetworkHttpClient (a dedicated client
   *                                               by default, never the one of the application)
   * @param LoggerInterface|null     $logger
   *
   * @throws \InvalidArgumentException when the maximum size or the timeout is not positive
   */
  public function __construct(
    protected Mapping $mapping,
    protected FileUploader $fileUploader,
    int|string $maxSize = '10M',
    protected float $timeout = 10.0,
    protected ?HttpClientInterface $httpClient = null,
    protected ?LoggerInterface $logger = null,
  ) {
    $this->maxSize = \is_int($maxSize) ? $maxSize : AustralTools::unHumanizeSize($maxSize);
    if ($this->maxSize <= 0)
    {
      throw new \InvalidArgumentException(\sprintf('The maximum size of the remote import must be positive, "%s" given.', $maxSize));
    }
    if ($this->timeout <= 0)
    {
      throw new \InvalidArgumentException(\sprintf('The timeout of the remote import must be positive, "%s" given.', $this->timeout));
    }
    $this->slugger = new AsciiSlugger();
  }

  /**
   * Downloads the file of an HTTPS address and stores it in a file field of the entity, with its alternative text.
   *
   * @param FileInterface<T> $object
   * @param string           $fieldname Name of the file field (FieldFileMapping)
   * @param string           $url       Public HTTPS address of the file
   * @param string|null      $alt       Alternative text, written in the altField of the field: required for a
   *                                    picture, optional for another file
   *
   * @return string Stored name of the file (value of the field)
   *
   * @throws RemoteFileImportException when the import is refused: unknown field, language without translation,
   *                                   alternative text, address, network, duration, size, type (not accepted by the
   *                                   field, or always refused), dimensions, or a file that cannot be stored
   * @throws \RuntimeException         when the temporary file cannot be created
   * @throws \Exception
   */
  public function import(FileInterface $object, string $fieldname, string $url, ?string $alt = null): string
  {
    $host = \is_string($host = parse_url($url, \PHP_URL_HOST)) ? $host : null;
    $temporaryPath = null;
    try
    {
      $fieldFileMapping = $this->fieldFileMapping($object, $fieldname);
      $acceptedMimeTypes = $this->acceptedMimeTypes($fieldFileMapping);
      if (!$acceptedMimeTypes)
      {
        throw new RemoteFileImportException(RemoteFileImportException::NO_ACCEPTED_TYPE, ['%field%' => $fieldname, '%accepted%' => $this->mimeTypesLabel($fieldFileMapping->uploadParameters->mimeTypes)]);
      }
      $altField = $fieldFileMapping->uploadParameters->altField;
      // required for a picture: refused before the download when the field accepts pictures only, after it otherwise
      $alt = $altField ? $this->cleanAlt($alt, $fieldname, $this->acceptsPicturesOnly($acceptedMimeTypes)) : null;
      $url = $this->checkUrl($url);
      try
      {
        $this->fileUploader->checkCurrentTranslation($fieldFileMapping, $object);
      }
      catch (\LogicException $exception)
      {
        throw new RemoteFileImportException(RemoteFileImportException::NO_TRANSLATION, [], $exception);
      }

      $temporaryPath = tempnam(sys_get_temp_dir(), 'austral-import-');
      if (false === $temporaryPath)
      {
        throw new \RuntimeException('The temporary file of the remote import cannot be created.');
      }
      $this->download($url, $temporaryPath, $this->maxSize($fieldFileMapping), $acceptedMimeTypes);
      $mimeType = $this->checkMimeType($temporaryPath, $acceptedMimeTypes);
      $isPicture = \in_array($mimeType, self::ACCEPTED_MIME_TYPES, true);
      if ($isPicture && $altField && null === $alt)
      {
        throw new RemoteFileImportException(RemoteFileImportException::ALT_REQUIRED, ['%field%' => $fieldname]);
      }
      if ($isPicture)
      {
        $size = @getimagesize($temporaryPath);
        if (!\is_array($size) || $size[0] <= 0 || $size[1] <= 0)
        {
          throw new RemoteFileImportException(RemoteFileImportException::INVALID_IMAGE);
        }
      }

      try
      {
        // FileUploader refuses a picture above max_pixels before moving it, and deletes the moved file when the
        // picture cannot be processed
        $this->fileUploader->uploadFile($fieldFileMapping, $object, new UploadedFile($temporaryPath, $this->clientFilename($url, $mimeType), $mimeType, \UPLOAD_ERR_OK, true));
      }
      catch (TooManyPixelsException $exception)
      {
        throw new RemoteFileImportException(RemoteFileImportException::TOO_MANY_PIXELS, ['%width%' => (string) $exception->getWidth(), '%height%' => (string) $exception->getHeight(), '%maxPixels%' => (string) $exception->getMaxPixels()], $exception);
      }
      catch (\Throwable $exception)
      {
        throw new RemoteFileImportException($isPicture ? RemoteFileImportException::INVALID_IMAGE : RemoteFileImportException::INVALID_FILE, [], $exception);
      }
      if ($altField && null !== $alt)
      {
        $fieldFileMapping->setObjectValue($object, $altField, $alt);
      }
      $value = $fieldFileMapping->getObjectValue($object);

      return \is_string($value) ? $value : '';
    }
    catch (RemoteFileImportException $exception)
    {
      $this->logger?->notice('Import of a remote file refused: {reason}.', [
        'reason' => $exception->getMessageKey(),
        'host' => $host,
        'field' => $fieldname,
        'cause' => $exception->getPrevious() ? $exception->getPrevious()::class : null,
      ]);

      throw $exception;
    }
    finally
    {
      if ($temporaryPath && is_file($temporaryPath))
      {
        unlink($temporaryPath);
      }
    }
  }

  /**
   * Types that a field accepts by import: its MIME types (lowercase, "image/jpg" read as "image/jpeg", "type/*" and
   * "*\/*" kept as patterns), DEFAULT_MIME_TYPES when it declares none. The types always refused and the pictures that
   * are not in ACCEPTED_MIME_TYPES are removed: an empty list means that the field accepts nothing that can be imported.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   *
   * @return list<string>
   */
  public function acceptedMimeTypes(FieldFileMapping $fieldFileMapping): array
  {
    if (!$fieldFileMapping->uploadParameters->mimeTypes)
    {
      return self::DEFAULT_MIME_TYPES;
    }
    $accepted = [];
    foreach ($fieldFileMapping->uploadParameters->mimeTypes as $mimeType)
    {
      $mimeType = strtolower(trim($mimeType));
      $mimeType = self::MIME_TYPE_ALIASES[$mimeType] ?? $mimeType;
      if ('' === $mimeType || $this->isRefused($mimeType) || (str_starts_with($mimeType, 'image/') && 'image/*' !== $mimeType && !\in_array($mimeType, self::ACCEPTED_MIME_TYPES, true)))
      {
        continue;
      }
      $accepted[] = $mimeType;
    }

    return array_values(array_unique($accepted));
  }

  /**
   * Whether a type matches the accepted types: the same type, "type/*" for every subtype of a type (as the File
   * constraint of the administration), "*\/*" for every type.
   *
   * @param string       $mimeType
   * @param list<string> $acceptedMimeTypes
   *
   * @return bool
   */
  public function isAccepted(string $mimeType, array $acceptedMimeTypes): bool
  {
    foreach ($acceptedMimeTypes as $acceptedMimeType)
    {
      if ('*/*' === $acceptedMimeType || $acceptedMimeType === $mimeType)
      {
        return true;
      }
      if (str_ends_with($acceptedMimeType, '/*') && strstr($mimeType, '/', true) === strstr($acceptedMimeType, '/', true))
      {
        return true;
      }
    }

    return false;
  }

  /**
   * Whether the accepted types are pictures only (ACCEPTED_MIME_TYPES, "image/*"): the alternative text of a field
   * that declares an altField is then required before the download.
   *
   * @param list<string> $acceptedMimeTypes
   *
   * @return bool
   */
  protected function acceptsPicturesOnly(array $acceptedMimeTypes): bool
  {
    foreach ($acceptedMimeTypes as $mimeType)
    {
      if ('image/*' !== $mimeType && !\in_array($mimeType, self::ACCEPTED_MIME_TYPES, true))
      {
        return false;
      }
    }

    return [] !== $acceptedMimeTypes;
  }

  /**
   * Whether a type is always refused (REFUSED_MIME_TYPES, REFUSED_MIME_TYPE_PATTERNS).
   *
   * @param string $mimeType
   *
   * @return bool
   */
  public function isRefused(string $mimeType): bool
  {
    $mimeType = strtolower(trim($mimeType));
    if (\in_array($mimeType, self::REFUSED_MIME_TYPES, true))
    {
      return true;
    }
    foreach (self::REFUSED_MIME_TYPE_PATTERNS as $pattern)
    {
      if (preg_match($pattern, $mimeType))
      {
        return true;
      }
    }

    return false;
  }

  /**
   * Forgets the DNS resolutions of the client (between two requests of a worker, kernel.reset).
   *
   * @return void
   */
  public function reset(): void
  {
    if ($this->client instanceof ResetInterface)
    {
      $this->client->reset();
    }
  }

  /**
   * The client used for the downloads: private, local and reserved networks refused. The dedicated client never uses a
   * proxy, not even the one of the environment (HTTPS_PROXY…): a proxy would resolve the names itself.
   *
   * @return HttpClientInterface
   */
  protected function client(): HttpClientInterface
  {
    return $this->client ??= new NoPrivateNetworkHttpClient($this->httpClient ?? HttpClient::create(['no_proxy' => '*']));
  }

  /**
   * The alternative text without control and format characters (Cc, Cf: bidirectional controls, zero width…), spaces
   * collapsed.
   *
   * @param string|null $alt
   * @param string      $fieldname
   * @param bool        $required  False when the file may not be a picture: an empty text gives null
   *
   * @return string|null
   *
   * @throws RemoteFileImportException when the text is missing (required), is not valid UTF-8 or is longer than
   *                                   ALT_MAX_LENGTH
   */
  protected function cleanAlt(?string $alt, string $fieldname, bool $required = true): ?string
  {
    $cleaned = preg_replace(['/[\p{Cc}\p{Cf}]+/u', '/\s+/u'], ' ', $alt ?? '');
    if (null === $cleaned)
    {
      throw new RemoteFileImportException(RemoteFileImportException::ALT_INVALID, ['%field%' => $fieldname, '%max%' => (string) self::ALT_MAX_LENGTH]);
    }
    $cleaned = trim($cleaned);
    if ('' === $cleaned)
    {
      if (!$required)
      {
        return null;
      }
      throw new RemoteFileImportException(RemoteFileImportException::ALT_REQUIRED, ['%field%' => $fieldname]);
    }
    if (mb_strlen($cleaned) > self::ALT_MAX_LENGTH)
    {
      throw new RemoteFileImportException(RemoteFileImportException::ALT_INVALID, ['%field%' => $fieldname, '%max%' => (string) self::ALT_MAX_LENGTH]);
    }

    return $cleaned;
  }

  /**
   * @param FileInterface<T> $object
   * @param string           $fieldname
   *
   * @return FieldFileMapping<T>
   *
   * @throws RemoteFileImportException when the field is not a file field of the entity
   * @throws \Throwable
   */
  protected function fieldFileMapping(FileInterface $object, string $fieldname): FieldFileMapping
  {
    /** @var FieldFileMapping<T>|null $fieldFileMapping */
    $fieldFileMapping = $this->mapping->getFieldsMappingByFieldname($object->getClassnameForMapping(), FieldFileMapping::class, $fieldname);
    if (!$fieldFileMapping instanceof FieldFileMapping)
    {
      throw new RemoteFileImportException(RemoteFileImportException::UNKNOWN_FIELD, ['%field%' => $fieldname]);
    }

    return $fieldFileMapping;
  }

  /**
   * An absolute HTTPS address on the port 443, without credentials.
   *
   * @param string $url
   *
   * @return string
   *
   * @throws RemoteFileImportException when the address is not valid, not in HTTPS, holds credentials or another port
   */
  protected function checkUrl(string $url): string
  {
    $url = trim($url);
    $parts = parse_url($url);
    if (false === $parts || !isset($parts['scheme'], $parts['host']) || '' === $parts['host'] || preg_match('/[\x00-\x20\x7f\\\\]/', $url))
    {
      throw new RemoteFileImportException(RemoteFileImportException::INVALID_URL);
    }
    if ('https' !== strtolower($parts['scheme']))
    {
      throw new RemoteFileImportException(RemoteFileImportException::HTTPS_ONLY);
    }
    if (isset($parts['user']) || isset($parts['pass']))
    {
      throw new RemoteFileImportException(RemoteFileImportException::CREDENTIALS);
    }
    if (isset($parts['port']) && 443 !== $parts['port'])
    {
      throw new RemoteFileImportException(RemoteFileImportException::PORT);
    }

    return $url;
  }

  /**
   * Maximum size of the import for a field: the one of the configuration, lowered by the sizeMax of the field.
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   *
   * @return int
   */
  protected function maxSize(FieldFileMapping $fieldFileMapping): int
  {
    $fieldMaxSize = AustralTools::unHumanizeSize($fieldFileMapping->uploadParameters->sizeMax);

    return $fieldMaxSize > 0 ? min($this->maxSize, $fieldMaxSize) : $this->maxSize;
  }

  /**
   * Streams the file of the address into a local file, following at most MAX_REDIRECTS redirections in HTTPS. One
   * deadline (3 times the timeout) bounds the whole download: each request receives the remaining time as
   * max_duration. The DNS resolution made by NoPrivateNetworkHttpClient before each request is not bounded by it.
   *
   * @param string       $url
   * @param string       $path              Local file, overwritten
   * @param int          $maxSize           In bytes
   * @param list<string> $acceptedMimeTypes Sent in the Accept header
   *
   * @return void
   *
   * @throws RemoteFileImportException when the address is refused or cannot be reached, when the deadline is
   *                                   passed, or when the file is too large or empty
   * @throws \RuntimeException         when the local file cannot be written
   */
  protected function download(string $url, string $path, int $maxSize, array $acceptedMimeTypes = self::ACCEPTED_MIME_TYPES): void
  {
    $client = $this->client();
    $deadline = microtime(true) + $this->maxDuration();
    $options = [
      'max_redirects' => 0,
      'timeout' => $this->timeout,
      'headers' => ['Accept' => implode(', ', $acceptedMimeTypes)],
    ];
    try
    {
      $redirects = 0;
      $response = $client->request('GET', $url, ['max_duration' => $this->remainingTime($deadline)] + $options);
      $statusCode = $response->getStatusCode();
      while ($statusCode >= 300 && $statusCode < 400 && \is_string($location = $response->getInfo('redirect_url')))
      {
        $response->cancel();
        if (++$redirects > self::MAX_REDIRECTS)
        {
          throw new RemoteFileImportException(RemoteFileImportException::TOO_MANY_REDIRECTS, ['%max%' => (string) self::MAX_REDIRECTS]);
        }
        $response = $client->request('GET', $this->checkUrl($location), ['max_duration' => $this->remainingTime($deadline)] + $options);
        $statusCode = $response->getStatusCode();
      }
      if ($statusCode < 200 || $statusCode >= 300)
      {
        $response->cancel();
        throw new RemoteFileImportException(RemoteFileImportException::HTTP_STATUS, ['%status%' => (string) $statusCode]);
      }

      $contentLength = $response->getHeaders(false)['content-length'][0] ?? null;
      if (null !== $contentLength && is_numeric($contentLength) && (int) $contentLength > $maxSize)
      {
        $response->cancel();
        throw new RemoteFileImportException(RemoteFileImportException::TOO_LARGE, ['%limit%' => $this->sizeLabel($maxSize)]);
      }

      $handle = fopen($path, 'wb');
      if (false === $handle)
      {
        $response->cancel();
        throw new \RuntimeException('The temporary file of the remote import cannot be written.');
      }
      $size = 0;
      try
      {
        foreach ($client->stream($response) as $chunk)
        {
          $content = $chunk->getContent();
          $size += \strlen($content);
          if ($size > $maxSize)
          {
            $response->cancel();
            throw new RemoteFileImportException(RemoteFileImportException::TOO_LARGE, ['%limit%' => $this->sizeLabel($maxSize)]);
          }
          fwrite($handle, $content);
        }
      }
      finally
      {
        fclose($handle);
      }
      if (0 === $size)
      {
        throw new RemoteFileImportException(RemoteFileImportException::EMPTY_FILE);
      }
    }
    catch (TransportExceptionInterface $exception)
    {
      // NoPrivateNetworkHttpClient: "Host "…" is blocked for "…"." or "IP "…" is blocked for "…"."
      if (str_contains($exception->getMessage(), ' is blocked for '))
      {
        throw new RemoteFileImportException(RemoteFileImportException::BLOCKED, [], $exception);
      }
      // max_duration of the request (the remaining time before the deadline): "Max duration was reached for "…"."
      // (NativeHttpClient), "Operation timed out after … milliseconds…" (curl)
      if (str_contains($exception->getMessage(), 'Max duration was reached') || str_contains($exception->getMessage(), 'Operation timed out'))
      {
        throw new RemoteFileImportException(RemoteFileImportException::TIMEOUT, ['%seconds%' => $this->secondsLabel($this->maxDuration())], $exception);
      }
      throw new RemoteFileImportException(RemoteFileImportException::UNREACHABLE, [], $exception);
    }
  }

  /**
   * Whole duration of a download, redirections included, in seconds.
   *
   * @return float
   */
  protected function maxDuration(): float
  {
    return 3 * $this->timeout;
  }

  /**
   * Time left before the deadline of the download, in seconds.
   *
   * @param float $deadline microtime(true) of the deadline
   *
   * @return float
   *
   * @throws RemoteFileImportException when the deadline is passed
   */
  protected function remainingTime(float $deadline): float
  {
    $remaining = $deadline - microtime(true);
    if ($remaining <= 0)
    {
      throw new RemoteFileImportException(RemoteFileImportException::TIMEOUT, ['%seconds%' => $this->secondsLabel($this->maxDuration())]);
    }

    return $remaining;
  }

  /**
   * The type read from the content of the file (as the File constraint of the administration: MimeTypes, fileinfo),
   * one of the accepted ones.
   *
   * @param string       $path
   * @param list<string> $acceptedMimeTypes
   *
   * @return string
   *
   * @throws RemoteFileImportException when the file is an SVG, a type always refused, a polyglot, a picture that is not
   *                                   JPEG, PNG, WebP or GIF, a type whose extension is refused (REFUSED_EXTENSIONS),
   *                                   not accepted by the field or without extension
   */
  protected function checkMimeType(string $path, array $acceptedMimeTypes): string
  {
    $mimeType = strtolower(trim(explode(';', MimeTypes::getDefault()->guessMimeType($path) ?? 'application/octet-stream')[0]));
    if (str_starts_with($mimeType, 'image/svg'))
    {
      throw new RemoteFileImportException(RemoteFileImportException::SVG);
    }
    if ($this->isRefused($mimeType))
    {
      throw new RemoteFileImportException(RemoteFileImportException::REFUSED_TYPE, ['%mimeType%' => $mimeType]);
    }
    $isPicture = str_starts_with($mimeType, 'image/');
    if ($isPicture && !\in_array($mimeType, self::ACCEPTED_MIME_TYPES, true))
    {
      throw new RemoteFileImportException(RemoteFileImportException::MIME_TYPE, ['%mimeType%' => $mimeType, '%accepted%' => $this->mimeTypesLabel($acceptedMimeTypes)]);
    }
    if (!$isPicture && $this->isPolyglot($path, $mimeType))
    {
      throw new RemoteFileImportException(RemoteFileImportException::REFUSED_TYPE, ['%mimeType%' => $mimeType]);
    }
    // the extension given by FileUploader (UploadedFile::guessExtension(): the first one of the type read)
    $extension = MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? null;
    if (null !== $extension && \in_array(strtolower($extension), self::REFUSED_EXTENSIONS, true))
    {
      throw new RemoteFileImportException(RemoteFileImportException::REFUSED_TYPE, ['%mimeType%' => $mimeType]);
    }
    if (!$this->isAccepted($mimeType, $acceptedMimeTypes) || null === $extension)
    {
      throw new RemoteFileImportException(RemoteFileImportException::MIME_TYPE, ['%mimeType%' => $mimeType, '%accepted%' => $this->mimeTypesLabel($acceptedMimeTypes)]);
    }

    return $mimeType;
  }

  /**
   * Whether a file holds a script, a web page or the signature of a program: REFUSED_SIGNATURES (and Flash, WebAssembly)
   * at the very start, REFUSED_BEGINNINGS at the start (after spaces and a byte order mark), REFUSED_MARKERS in the
   * first POLYGLOT_HEAD bytes (with POLYGLOT_OVERLAP more), or in the whole file for a text (TEXT_MIME_TYPES, at most
   * TEXT_SCAN_MAX_SIZE bytes).
   *
   * @param string $path
   * @param string $mimeType Type read from the content
   *
   * @return bool
   */
  protected function isPolyglot(string $path, string $mimeType = ''): bool
  {
    $length = \in_array($mimeType, self::TEXT_MIME_TYPES, true) ? self::TEXT_SCAN_MAX_SIZE : self::POLYGLOT_HEAD + self::POLYGLOT_OVERLAP;
    $content = file_get_contents($path, false, null, 0, $length);
    if (false === $content)
    {
      return true;
    }
    foreach (self::REFUSED_SIGNATURES as $signature)
    {
      if (str_starts_with($content, $signature))
      {
        return true;
      }
    }
    // Flash (FWS, CWS, ZWS and a version byte), WebAssembly
    if (preg_match('/^[FCZ]WS[\x01-\x2f]/', $content) || str_starts_with($content, "\0asm"))
    {
      return true;
    }
    $start = ltrim(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content);
    foreach (self::REFUSED_BEGINNINGS as $beginning)
    {
      if (0 === strncasecmp($start, $beginning, \strlen($beginning)))
      {
        return true;
      }
    }
    foreach (self::REFUSED_MARKERS as $marker)
    {
      if (false !== stripos($content, $marker))
      {
        return true;
      }
    }

    return false;
  }

  /**
   * Name given to the file: the last segment of the path of the address, cleaned, with the extension of its type.
   *
   * @param string $url
   * @param string $mimeType
   *
   * @return string
   */
  protected function clientFilename(string $url, string $mimeType): string
  {
    $path = parse_url($url, \PHP_URL_PATH);
    $name = pathinfo(rawurldecode(\is_string($path) ? $path : ''), \PATHINFO_FILENAME);
    $name = trim($this->slugger->slug($name)->lower()->truncate(100)->toString(), '-');
    $extension = MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? 'bin';

    return ('' !== $name ? $name : (str_starts_with($mimeType, 'image/') ? 'image' : 'file')).'.'.$extension;
  }

  /**
   * @param array<int, string> $mimeTypes
   *
   * @return string
   */
  protected function mimeTypesLabel(array $mimeTypes): string
  {
    return implode(', ', $mimeTypes);
  }

  /**
   * A duration in seconds, with one decimal at most ("30", "1.5").
   *
   * @param float $seconds
   *
   * @return string
   */
  protected function secondsLabel(float $seconds): string
  {
    return rtrim(rtrim(number_format($seconds, 1, '.', ''), '0'), '.');
  }

  /**
   * A size in the notation of the configuration: "10M", "1.5M", "512k" or "800B".
   *
   * @param int $bytes
   *
   * @return string
   */
  protected function sizeLabel(int $bytes): string
  {
    foreach (['G' => 1024 ** 3, 'M' => 1024 ** 2, 'k' => 1024] as $unit => $unitSize)
    {
      if ($bytes >= $unitSize)
      {
        return rtrim(rtrim(number_format($bytes / $unitSize, 1, '.', ''), '0'), '.').$unit;
      }
    }

    return "{$bytes}B";
  }
}
