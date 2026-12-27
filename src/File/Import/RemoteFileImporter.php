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
use Symfony\Component\Mime\FileinfoMimeTypeGuesser;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Imports a picture from a public HTTPS address into a file field of an entity, by the same path as a file sent by
 * the administration (FileUploader::uploadFile(): name, folder, processing of the picture, deletion of the former
 * file and of its thumbnails). The entity is not saved: the caller persists and flushes it.
 *
 * Protections: HTTPS on port 443 only (every redirection too, at most MAX_REDIRECTS), no credentials in the address,
 * private, local and reserved networks refused after the DNS resolution (NoPrivateNetworkHttpClient; the import always
 * connects directly, never through a proxy), one deadline for the whole download (3 times the timeout, redirections
 * included; the DNS resolution made by NoPrivateNetworkHttpClient is not part of it, it cannot be bounded), download
 * streamed to a temporary file and stopped above the maximum size, type read from the content (never from the
 * extension or the Content-Type header), SVG refused, dimensions read from the header and limited by max_pixels
 * before any decoding, nothing left in the folder of the field when the picture cannot be processed.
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
   * Types that can be imported, read from the content of the file.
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
   * Downloads the picture of an HTTPS address and stores it in a file field of the entity, with its alternative text.
   *
   * @param FileInterface<T> $object
   * @param string           $fieldname Name of the file field (FieldFileMapping)
   * @param string           $url       Public HTTPS address of the picture
   * @param string|null      $alt       Alternative text, required when the field declares an altField
   *
   * @return string Stored name of the file (value of the field)
   *
   * @throws RemoteFileImportException when the import is refused: unknown field, language without translation,
   *                                   alternative text, address, network, duration, size, type, dimensions, or a
   *                                   picture that cannot be processed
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
        throw new RemoteFileImportException(RemoteFileImportException::NO_ACCEPTED_TYPE, ['%field%' => $fieldname, '%accepted%' => $this->mimeTypesLabel(self::ACCEPTED_MIME_TYPES)]);
      }
      $altField = $fieldFileMapping->uploadParameters->altField;
      $alt = $altField ? $this->cleanAlt($alt, $fieldname) : null;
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
      $this->download($url, $temporaryPath, $this->maxSize($fieldFileMapping));
      $mimeType = $this->checkMimeType($temporaryPath, $acceptedMimeTypes);
      $size = @getimagesize($temporaryPath);
      if (!\is_array($size) || $size[0] <= 0 || $size[1] <= 0)
      {
        throw new RemoteFileImportException(RemoteFileImportException::INVALID_IMAGE);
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
        throw new RemoteFileImportException(RemoteFileImportException::INVALID_IMAGE, [], $exception);
      }
      if ($altField)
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
   * Types that a field accepts by import: ACCEPTED_MIME_TYPES, restricted to the MIME types of the field when it
   * declares some ("image/jpg" read as "image/jpeg", "image/*" and "*\/*" accepted).
   *
   * @param FieldFileMapping<T> $fieldFileMapping
   *
   * @return list<string>
   */
  public function acceptedMimeTypes(FieldFileMapping $fieldFileMapping): array
  {
    $fieldMimeTypes = [];
    foreach ($fieldFileMapping->uploadParameters->mimeTypes as $mimeType)
    {
      $mimeType = strtolower(trim($mimeType));
      $fieldMimeTypes[] = self::MIME_TYPE_ALIASES[$mimeType] ?? $mimeType;
    }
    if (!$fieldMimeTypes || \in_array('*/*', $fieldMimeTypes, true) || \in_array('image/*', $fieldMimeTypes, true))
    {
      return self::ACCEPTED_MIME_TYPES;
    }

    return array_values(array_intersect(self::ACCEPTED_MIME_TYPES, $fieldMimeTypes));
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
   *
   * @return string
   *
   * @throws RemoteFileImportException when the text is missing, is not valid UTF-8 or is longer than ALT_MAX_LENGTH
   */
  protected function cleanAlt(?string $alt, string $fieldname): string
  {
    $cleaned = preg_replace(['/[\p{Cc}\p{Cf}]+/u', '/\s+/u'], ' ', $alt ?? '');
    if (null === $cleaned)
    {
      throw new RemoteFileImportException(RemoteFileImportException::ALT_INVALID, ['%field%' => $fieldname, '%max%' => (string) self::ALT_MAX_LENGTH]);
    }
    $cleaned = trim($cleaned);
    if ('' === $cleaned)
    {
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
   * @param string $url
   * @param string $path    Local file, overwritten
   * @param int    $maxSize In bytes
   *
   * @return void
   *
   * @throws RemoteFileImportException when the address is refused or cannot be reached, when the deadline is
   *                                   passed, or when the file is too large or empty
   * @throws \RuntimeException         when the local file cannot be written
   */
  protected function download(string $url, string $path, int $maxSize): void
  {
    $client = $this->client();
    $deadline = microtime(true) + $this->maxDuration();
    $options = [
      'max_redirects' => 0,
      'timeout' => $this->timeout,
      'headers' => ['Accept' => implode(', ', self::ACCEPTED_MIME_TYPES)],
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
   * The type read from the content of the file, one of the accepted ones.
   *
   * @param string       $path
   * @param list<string> $acceptedMimeTypes
   *
   * @return string
   *
   * @throws RemoteFileImportException when the file is an SVG or its type is not accepted
   */
  protected function checkMimeType(string $path, array $acceptedMimeTypes): string
  {
    $mimeType = new FileinfoMimeTypeGuesser()->guessMimeType($path) ?? 'application/octet-stream';
    if (str_starts_with($mimeType, 'image/svg'))
    {
      throw new RemoteFileImportException(RemoteFileImportException::SVG);
    }
    if (!\in_array($mimeType, $acceptedMimeTypes, true))
    {
      throw new RemoteFileImportException(RemoteFileImportException::MIME_TYPE, ['%mimeType%' => $mimeType, '%accepted%' => $this->mimeTypesLabel($acceptedMimeTypes)]);
    }

    return $mimeType;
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

    return ('' !== $name ? $name : 'image').'.'.$extension;
  }

  /**
   * @param list<string> $mimeTypes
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
