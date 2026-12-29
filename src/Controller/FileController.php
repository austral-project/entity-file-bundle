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

namespace Austral\EntityFileBundle\Controller;

use Austral\Contracts\File\FileInterface;
use Austral\EntityFileBundle\File\Download\FileDownloader;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Link\ThumbnailSigner;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Security\PrivateFileVoter;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Austral File Controller.
 *
 * Thumbnails (austral_entity_file_thumbnail) and downloads (austral_entity_file_download) of the files.
 * A public field is sent with a long public cache. A private field is sent only after a vote on
 * PrivateFileVoter::ATTRIBUTE (AUSTRAL_FILE_ACCESS) with a PrivateFile subject, with a private cache, by nginx
 * (X-Accel-Redirect) or by PHP. A missing entity, field or file is a 404, never a 500, and the paths of the files
 * never reach the client (except the internal X-Accel-Redirect path, read by nginx). A thumbnail is rendered only for
 * an address signed by the site (ThumbnailSigner), a thumbnail already on the disk is sent without signature.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class FileController
{
  /**
   * Headers exposed to the cross-origin requests of the public thumbnails.
   */
  protected const string EXPOSE_HEADERS = 'Content-Type, Content-Range, Content-Disposition, Content-Description, Content-Length, Cache-Control';

  /**
   * Lifetime of the cache of the public thumbnails, in seconds.
   */
  protected const int PUBLIC_MAX_AGE = 31536000;

  /**
   * Content-Security-Policy of the files sent by the controller, public and private, inline (thumbnail) or as
   * attachment (download): an SVG or an HTML file opened from its URL can run no script and load nothing.
   */
  protected const string CONTENT_SECURITY_POLICY = "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox";

  /**
   * FileController constructor
   *
   * @param ImageRender<object>                $imageRender
   * @param FileDownloader<object>             $fileDownloader
   * @param AuthorizationCheckerInterface|null $authorizationChecker  null without SecurityBundle: private files are refused
   * @param LoggerInterface|null               $logger
   * @param string|null                        $privatePath           austral_entity_file.private.path
   * @param bool                               $xAccelRedirectEnabled austral_entity_file.private.x_accel_redirect.enabled
   * @param string                             $xAccelRedirectPrefix  austral_entity_file.private.x_accel_redirect.prefix
   * @param bool                               $debug                 kernel.debug: ?force is always honoured
   * @param string|null                        $accessRole            austral_entity_file.private.access_role
   * @param ThumbnailSigner|null               $thumbnailSigner       null: no new thumbnail is rendered
   */
  public function __construct(
    protected ImageRender $imageRender,
    protected FileDownloader $fileDownloader,
    protected ?AuthorizationCheckerInterface $authorizationChecker = null,
    protected ?LoggerInterface $logger = null,
    protected ?string $privatePath = null,
    protected bool $xAccelRedirectEnabled = false,
    protected string $xAccelRedirectPrefix = '/protected-uploads',
    protected bool $debug = false,
    protected ?string $accessRole = null,
    protected ?ThumbnailSigner $thumbnailSigner = null,
  ) {
  }

  /**
   * Thumbnail (or original) of an image.
   *
   * @param Request     $request
   * @param string      $entityKey
   * @param string      $id
   * @param string      $fieldname
   * @param string      $type
   * @param string      $mode
   * @param string      $width     segment of the URL: a number of pixels, empty or "0" when not given
   * @param string      $height    segment of the URL: a number of pixels, empty or "0" when not given
   * @param string|null $value
   * @param string|null $extension
   *
   * @return Response
   *
   * @throws NotFoundHttpException when the field is unknown, the size asked is not a number or out of bounds, the
   *                               thumbnail is not on the disk and the address is not signed, or the thumbnail cannot
   *                               be rendered or read
   */
  public function thumbnail(
    Request $request,
    string $entityKey,
    string $id,
    string $fieldname,
    string $type = 'original',
    string $mode = 'resize',
    string $width = '',
    string $height = '',
    ?string $value = null,
    ?string $extension = null
  ): Response {
    $context = ['entityKey' => $entityKey, 'id' => $id, 'fieldname' => $fieldname, 'type' => $type, 'mode' => $mode];

    $fieldFileMapping = $this->imageRender->getFieldFileMapping($entityKey, $fieldname);
    if (!$fieldFileMapping)
    {
      throw $this->notFound('EntityFileBundle: thumbnail of an unknown file field.', $context);
    }

    $dimensions = [];
    foreach (['width' => $width, 'height' => $height] as $dimensionName => $segment)
    {
      if ('' !== $segment && 1 !== preg_match('/^\d{1,9}\z/', $segment))
      {
        throw $this->notFound("EntityFileBundle: thumbnail {$dimensionName} is not a number.", $context + [$dimensionName => $segment]);
      }
      $dimension = (int) $segment ?: null;
      if (null !== $dimension && $dimension > ImageRender::MAX_DIMENSION)
      {
        throw $this->notFound("EntityFileBundle: thumbnail {$dimensionName} out of bounds.", $context + [$dimensionName => $dimension]);
      }
      $dimensions[$dimensionName] = $dimension;
    }
    ['width' => $width, 'height' => $height] = $dimensions;

    $object = null;
    if ($fieldFileMapping->isPrivate())
    {
      $object = $this->findPrivateObject($this->imageRender->getObject($entityKey, $id, $fieldname), $fieldFileMapping, $context);
      $this->denyAccessUnlessGranted(new PrivateFile($object, $fieldname, $fieldFileMapping, $type, $mode, $width, $height));
      $this->checkPrivateFileExists($object, $fieldFileMapping, $context);
    }

    $signed = $this->isSigned($request);
    // forced regeneration only for a signed address, in debug or for the users with the access role, ignored otherwise
    $force = $signed && $request->query->has('force') && ($this->debug || $this->hasAccessRole());

    try
    {
      $imagePath = $this->imageRender->initRender(
        $entityKey,
        $id,
        $fieldname,
        $type,
        $mode,
        $width,
        $height,
        $value,
        $extension,
        $force,
        $object,
        $signed
      );
    }
    catch (\InvalidArgumentException $exception)
    {
      throw $this->notFound('EntityFileBundle: the thumbnail cannot be rendered.', $context + ['exception' => $exception], LogLevel::NOTICE, $exception);
    }
    if (!is_file($imagePath))
    {
      throw $this->notFound('EntityFileBundle: the rendered thumbnail is not a file.', $context + ['path' => $imagePath], LogLevel::ERROR);
    }

    if ($fieldFileMapping->isPrivate())
    {
      $response = $this->privateFileResponse($request, $imagePath, ResponseHeaderBag::DISPOSITION_INLINE, basename($imagePath));
      $response->headers->set('Austral', 'Generate');

      return $response;
    }

    return $this->publicThumbnailResponse($request, $imagePath, $context);
  }

  /**
   * Download of the original file.
   *
   * @param Request $request
   * @param string  $entityKey Slugger (or class name) of the entity
   * @param string  $fieldname
   * @param string  $id
   * @param string  $value
   *
   * @return Response
   *
   * @throws NotFoundHttpException     when the field is not found, the entity of a public field is not found, or the
   *                                   public file is missing or empty
   * @throws AccessDeniedException     when the entity of a private field is not found, for a user without the access role
   * @throws AccessDeniedHttpException in the same case, without the security component
   */
  public function download(Request $request, string $entityKey, string $fieldname, string $id, string $value): Response
  {
    $context = ['entityKey' => $entityKey, 'id' => $id, 'fieldname' => $fieldname];

    try
    {
      $this->fileDownloader->init(
        $entityKey,
        $fieldname,
        $id
      );
    }
    catch (\InvalidArgumentException $exception)
    {
      throw $this->notFound('EntityFileBundle: the file cannot be downloaded.', $context + ['exception' => $exception], LogLevel::NOTICE, $exception);
    }

    $object = $this->fileDownloader->getObject();
    $fieldFileMapping = $this->fileDownloader->getFieldFileMapping();
    if (!$object || !$fieldFileMapping)
    {
      // a missing entity of a private field answers like a refusal: the ids cannot be enumerated
      $entityFieldFileMapping = $this->imageRender->getFieldFileMapping($entityKey, $fieldname);
      if ($entityFieldFileMapping?->isPrivate())
      {
        throw $this->privateNotFound('EntityFileBundle: private file of an unknown entity.', $context);
      }

      throw $this->notFound('EntityFileBundle: download of an unknown entity.', $context);
    }
    $filename = $this->fileDownloader->getName($fieldname) ?? $fieldname;

    if ($fieldFileMapping->isPrivate())
    {
      $object = $this->findPrivateObject($object, $fieldFileMapping, $context);
      $this->denyAccessUnlessGranted(new PrivateFile($object, $fieldname, $fieldFileMapping));
      $filePath = $this->checkPrivateFileExists($object, $fieldFileMapping, $context);

      $response = $this->privateFileResponse($request, $filePath, ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
      $response->headers->set('Content-Description', 'File Transfer');

      return $response;
    }

    $filePath = $this->fileDownloader->getObjectFilePath();
    $downloadContent = $filePath ? file_get_contents($filePath) : false;
    if (false === $downloadContent || '' === $downloadContent)
    {
      throw $this->notFound('EntityFileBundle: the file to download is missing or empty.', $context + ['path' => $filePath], $filePath ? LogLevel::ERROR : LogLevel::NOTICE);
    }

    $response = new Response();
    $response->headers->set('Content-Description', 'File Transfer');
    $response->headers->set('Content-Type', 'application/force-download');
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $this->safeFilename($filename), $this->asciiFilename($filename)));
    $response->headers->set('Content-Length', "{$this->fileDownloader->getSize()}");
    $response->headers->set('Expires', '0');
    $response->headers->set('Cache-Control', 'must-revalidate');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);
    $response->setContent($downloadContent);

    return $response;
  }

  /**
   * Whether the address of the thumbnail is signed by the site. The host and the other parameters are not signed.
   * Without kernel.secret, no address is signed (error in the log).
   *
   * @param Request $request
   *
   * @return bool
   */
  protected function isSigned(Request $request): bool
  {
    $signature = $request->query->all()[ThumbnailSigner::PARAMETER] ?? null;

    if (!$this->thumbnailSigner || !\is_string($signature))
    {
      return false;
    }

    try
    {
      return $this->thumbnailSigner->verify($request->getBaseUrl().$request->getPathInfo(), $signature);
    }
    catch (\InvalidArgumentException $exception)
    {
      $this->logger?->error('EntityFileBundle: the signature of a thumbnail cannot be checked, kernel.secret is empty.', ['exception' => $exception]);

      return false;
    }
  }

  /**
   * Response of a public thumbnail: long public cache, ETag and Last-Modified (304 when not modified), CORS, no MIME
   * sniffing, restrictive Content-Security-Policy.
   *
   * @param Request              $request
   * @param string               $imagePath
   * @param array<string, mixed> $context
   *
   * @return Response
   *
   * @throws NotFoundHttpException when the thumbnail cannot be read
   */
  protected function publicThumbnailResponse(Request $request, string $imagePath, array $context): Response
  {
    $lastModifiedTime = (int) filemtime($imagePath);

    $response = new Response();
    $response->headers->set('Access-Control-Allow-Origin', '*');
    $response->headers->set('Austral', 'Generate');
    $response->headers->set('Access-Control-Expose-Headers', self::EXPOSE_HEADERS);
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);
    $response->setLastModified(new \DateTimeImmutable('@'.$lastModifiedTime));
    $response->setEtag(md5((string) $lastModifiedTime), true);
    $response->setPublic();
    $response->setMaxAge(self::PUBLIC_MAX_AGE);
    $response->headers->addCacheControlDirective('must-revalidate');

    if ($response->isNotModified($request))
    {
      return $response;
    }

    $imageContent = file_get_contents($imagePath);
    if (false === $imageContent || '' === $imageContent)
    {
      throw $this->notFound('EntityFileBundle: the thumbnail is empty or cannot be read.', $context + ['path' => $imagePath], LogLevel::ERROR);
    }
    $response->setContent($imageContent);
    if ($mimeType = $this->mimeType($imagePath))
    {
      $response->headers->set('Content-Type', $mimeType);
    }
    $response->headers->set('Content-Length', (string) \strlen($imageContent));

    return $response;
  }

  /**
   * Response of a private file: private cache, no MIME sniffing, restrictive Content-Security-Policy, no CORS, sent by nginx (X-Accel-Redirect) when it
   * is enabled and the file is in the private folder, by PHP otherwise.
   *
   * @param Request $request
   * @param string  $filePath
   * @param string  $disposition ResponseHeaderBag::DISPOSITION_INLINE or ResponseHeaderBag::DISPOSITION_ATTACHMENT
   * @param string  $filename
   *
   * @return Response
   */
  protected function privateFileResponse(Request $request, string $filePath, string $disposition, string $filename): Response
  {
    $xAccelRedirectPath = $this->xAccelRedirectEnabled ? $this->xAccelRedirectPath($filePath) : null;
    if (null !== $xAccelRedirectPath)
    {
      $response = new Response();
      $response->headers->set('X-Accel-Redirect', $xAccelRedirectPath);
    }
    else
    {
      $response = new BinaryFileResponse($filePath, Response::HTTP_OK, [], false, null, false, true);
    }

    $response->headers->set('Content-Disposition', $response->headers->makeDisposition($disposition, $this->safeFilename($filename), $this->asciiFilename($filename)));
    $response->headers->set('Content-Type', $this->mimeType($filePath) ?? 'application/octet-stream');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-cache');

    if ($response instanceof BinaryFileResponse)
    {
      $response->isNotModified($request);
    }

    return $response;
  }

  /**
   * Internal path of a private file for nginx: the prefix followed by the path relative to the private folder (each
   * segment URL-encoded), null when the file is not in the private folder (a #[Path] outside of it), then sent by PHP.
   *
   * @param string $filePath
   *
   * @return string|null
   */
  protected function xAccelRedirectPath(string $filePath): ?string
  {
    if (null === $this->privatePath || '' === $this->privatePath)
    {
      return null;
    }
    $privatePath = realpath($this->privatePath) ?: $this->privatePath;
    $realFilePath = realpath($filePath) ?: $filePath;
    if (!FieldFileMapping::isPathInside($realFilePath, $privatePath))
    {
      $this->logger?->notice('EntityFileBundle: private file outside of the private folder, sent without X-Accel-Redirect.', ['path' => $filePath]);

      return null;
    }

    $relativePath = Path::makeRelative(Path::canonicalize($realFilePath), Path::canonicalize($privatePath));

    return rtrim($this->xAccelRedirectPrefix, '/').'/'.implode('/', array_map(rawurlencode(...), explode('/', $relativePath)));
  }

  /**
   * The entity of a private file, with a value in the field.
   *
   * @param FileInterface<object>|null $object
   * @param FieldFileMapping<object>   $fieldFileMapping
   * @param array<string, mixed>       $context
   *
   * @return FileInterface<object>
   *
   * @throws NotFoundHttpException     when the entity is not found or its field is empty, for a user with the access role
   * @throws AccessDeniedException     in the same cases, for the other users
   * @throws AccessDeniedHttpException in the same cases, without the security component
   */
  protected function findPrivateObject(?FileInterface $object, FieldFileMapping $fieldFileMapping, array $context): FileInterface
  {
    if (!$object)
    {
      throw $this->privateNotFound('EntityFileBundle: private file of an unknown entity.', $context);
    }
    if (!$fieldFileMapping->getFilename($object, true))
    {
      throw $this->privateNotFound('EntityFileBundle: private file field without file.', $context);
    }

    return $object;
  }

  /**
   * The original private file, in the storage expected by the configuration of the field.
   *
   * @param FileInterface<object>    $object
   * @param FieldFileMapping<object> $fieldFileMapping
   * @param array<string, mixed>     $context
   *
   * @return string
   *
   * @throws NotFoundHttpException     when the file is not in the expected storage (visibility changed without
   *                                   austral:entity-file:visibility, file removed), for a user with the access role
   * @throws AccessDeniedException     in the same case, for the other users
   * @throws AccessDeniedHttpException in the same case, without the security component
   */
  protected function checkPrivateFileExists(FileInterface $object, FieldFileMapping $fieldFileMapping, array $context): string
  {
    $filePath = $fieldFileMapping->getObjectFilePath($object);
    if (!$filePath)
    {
      throw $this->privateNotFound('EntityFileBundle: the private file is missing from the private folder (visibility changed without running austral:entity-file:visibility?).', $context + ['folder' => $fieldFileMapping->getFilePathDir()], LogLevel::ERROR);
    }

    return $filePath;
  }

  /**
   * Refuses the access to a private file unless a voter grants AUSTRAL_FILE_ACCESS on it.
   *
   * @param PrivateFile<object> $privateFile
   *
   * @return void
   *
   * @throws AccessDeniedException     when no voter grants the access (login for an anonymous user, 403 otherwise)
   * @throws AccessDeniedHttpException without the security component (no authorization checker): closed by default
   */
  protected function denyAccessUnlessGranted(PrivateFile $privateFile): void
  {
    if (!$this->authorizationChecker)
    {
      $this->logger?->warning('EntityFileBundle: private file refused, the security component is not enabled (security.authorization_checker).', ['fieldname' => $privateFile->fieldname]);

      throw new AccessDeniedHttpException('Access denied.');
    }
    if (!$this->authorizationChecker->isGranted(PrivateFileVoter::ATTRIBUTE, $privateFile))
    {
      $exception = new AccessDeniedException('Access denied.');
      $exception->setAttributes([PrivateFileVoter::ATTRIBUTE]);
      $exception->setSubject($privateFile);

      throw $exception;
    }
  }

  /**
   * Logs why a private file is not found and returns the exception to throw: the 404 only for a user with the access
   * role (austral_entity_file.private.access_role), a refusal otherwise (AccessDeniedException, or
   * AccessDeniedHttpException without the security component), so that the ids of a private field cannot be
   * enumerated.
   *
   * @param string               $logMessage
   * @param array<string, mixed> $context
   * @param string               $level      LogLevel::*
   *
   * @return NotFoundHttpException|AccessDeniedException|AccessDeniedHttpException
   */
  protected function privateNotFound(string $logMessage, array $context, string $level = LogLevel::NOTICE): NotFoundHttpException|AccessDeniedException|AccessDeniedHttpException
  {
    if ($this->hasAccessRole())
    {
      return $this->notFound($logMessage, $context, $level);
    }
    $this->logger?->log($level, $logMessage.' Answered as a refusal.', $context);

    if (!$this->authorizationChecker)
    {
      return new AccessDeniedHttpException('Access denied.');
    }
    $exception = new AccessDeniedException('Access denied.');
    $exception->setAttributes([PrivateFileVoter::ATTRIBUTE]);

    return $exception;
  }

  /**
   * Whether the current user has the access role of the private files (austral_entity_file.private.access_role),
   * false without role configured or without the security component.
   *
   * @return bool
   */
  protected function hasAccessRole(): bool
  {
    return null !== $this->authorizationChecker
      && null !== $this->accessRole
      && '' !== $this->accessRole
      && $this->authorizationChecker->isGranted($this->accessRole);
  }

  /**
   * Logs why a file is not found and returns the 404 to throw, with a message without any path.
   *
   * @param string               $logMessage
   * @param array<string, mixed> $context
   * @param string               $level      LogLevel::*
   * @param \Throwable|null      $previous
   *
   * @return NotFoundHttpException
   */
  protected function notFound(string $logMessage, array $context, string $level = LogLevel::NOTICE, ?\Throwable $previous = null): NotFoundHttpException
  {
    $this->logger?->log($level, $logMessage, $context);

    return new NotFoundHttpException('File not found.', $previous);
  }

  /**
   * MIME type of a file, "image/svg" corrected to "image/svg+xml".
   *
   * @param string $filePath
   *
   * @return string|null
   */
  protected function mimeType(string $filePath): ?string
  {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? finfo_file($finfo, $filePath) : false;
    if (!$mimeType)
    {
      return null;
    }
    if (!str_contains($mimeType, 'svg+xml'))
    {
      $mimeType = str_replace('svg', 'svg+xml', $mimeType);
    }

    return $mimeType;
  }

  /**
   * File name usable in Content-Disposition (no folder separator).
   *
   * @param string $filename
   *
   * @return string
   */
  protected function safeFilename(string $filename): string
  {
    $filename = str_replace(['/', '\\', "\0", "\r", "\n"], '_', $filename);

    return '' !== $filename ? $filename : 'file';
  }

  /**
   * ASCII fallback of a file name in Content-Disposition.
   *
   * @param string $filename
   *
   * @return string
   */
  protected function asciiFilename(string $filename): string
  {
    $ascii = preg_replace('/[^\x20-\x7e]|[%\/\\\\"]/', '_', $this->safeFilename($filename));

    return \is_string($ascii) && '' !== $ascii ? $ascii : 'file';
  }
}
