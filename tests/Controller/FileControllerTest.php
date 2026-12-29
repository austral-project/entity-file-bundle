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

namespace Austral\EntityFileBundle\Tests\Controller;

use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\Path;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\Controller\FileController;
use Austral\EntityFileBundle\File\Compression\Compression;
use Austral\EntityFileBundle\File\Cropper\Cropper;
use Austral\EntityFileBundle\File\Download\FileDownloader;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Image\ImageRender;
use Austral\EntityFileBundle\File\Link\ThumbnailSigner;
use Austral\EntityFileBundle\File\Mapping\FieldFileMapping;
use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Security\PrivateFileVoter;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Thumbnails and downloads of the public and private fields, with real files in a temporary folder: vote before
 * any file is read, private cache, X-Accel-Redirect, 404 without any path, public cache and 304. A new thumbnail is
 * rendered only for a signed address.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(FileController::class)]
final class FileControllerTest extends TestCase
{
  private const string ID = '42';

  private const string PDF_VALUE = 'contract__UNIQID__abc.pdf';

  private const string PNG_VALUE = 'photo__UNIQID__abc.png';

  /**
   * 1x1 PNG image.
   */
  private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

  /**
   * Access role of the private files.
   */
  private const string ROLE = 'ROLE_ADMIN_ACCESS';

  /**
   * Secret of the signature of the thumbnails.
   */
  private const string SECRET = 'test-secret';

  /**
   * @var string
   */
  private string $root;

  /**
   * Number of entities loaded by the mapping.
   *
   * @var int
   */
  private int $objectLoads = 0;

  protected function setUp(): void
  {
    $this->root = sys_get_temp_dir().'/austral-entity-file-controller-'.bin2hex(random_bytes(6));
    foreach (['public', 'storage'] as $storage)
    {
      mkdir("{$this->root}/{$storage}/uploads/document_entity/document", 0o777, true);
      file_put_contents("{$this->root}/{$storage}/uploads/document_entity/document/".self::PDF_VALUE, "%PDF-1.4\n%Austral test\n");
      file_put_contents("{$this->root}/{$storage}/uploads/document_entity/document/".self::PNG_VALUE, (string) base64_decode(self::PNG, true));
    }
  }

  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->root);
  }

  // Private: access control

  public function testAPrivateDownloadIsRefusedWhenNoVoterGrants(): void
  {
    $checker = $this->createMock(AuthorizationCheckerInterface::class);
    $checker->expects(self::once())->method('isGranted')->willReturn(false);
    $controller = $this->controller('private', self::PDF_VALUE, $checker);

    try
    {
      $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');
      self::fail('The access must be denied.');
    }
    catch (\Throwable $exception)
    {
      self::assertInstanceOf(AccessDeniedException::class, $exception);
      self::assertSame([PrivateFileVoter::ATTRIBUTE], $exception->getAttributes());
      self::assertInstanceOf(PrivateFile::class, $exception->getSubject());
      self::assertStringNotContainsString($this->root, $exception->getMessage());
    }
  }

  public function testAPrivateThumbnailIsRefusedWhenNoVoterGrants(): void
  {
    $checker = $this->createStub(AuthorizationCheckerInterface::class);
    $checker->method('isGranted')->willReturn(false);
    $controller = $this->controller('private', self::PNG_VALUE, $checker);

    $this->expectException(AccessDeniedException::class);

    $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document');
  }

  public function testTheAccessIsRefusedBeforeTheFileIsLookedFor(): void
  {
    $checker = $this->createStub(AuthorizationCheckerInterface::class);
    $checker->method('isGranted')->willReturn(false);
    $controller = $this->controller('private', 'missing__UNIQID__abc.pdf', $checker);

    $this->expectException(AccessDeniedException::class);

    $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'missing');
  }

  public function testAPrivateDownloadIsRefusedWithoutTheSecurityComponent(): void
  {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())->method('warning');
    $controller = $this->controller('private', self::PDF_VALUE, null, $logger);

    $this->expectException(AccessDeniedHttpException::class);

    $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');
  }

  public function testAPrivateThumbnailIsRefusedWithoutTheSecurityComponent(): void
  {
    $controller = $this->controller('private', self::PNG_VALUE, null);

    $this->expectException(AccessDeniedHttpException::class);

    $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document');
  }

  public function testThePrivateFileOfTheVoteForADownload(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PDF_VALUE, $this->grantingChecker($subjects));

    $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');

    self::assertCount(1, $subjects);
    self::assertTrue($subjects[0]->isDownload());
    self::assertSame('document', $subjects[0]->fieldname);
    self::assertSame(self::ID, $subjects[0]->object->getId());
    self::assertTrue($subjects[0]->fieldFileMapping->isPrivate());
  }

  public function testThePrivateFileOfTheVoteForAThumbnail(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PNG_VALUE, $this->grantingChecker($subjects));

    $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document', 'original', 'resize');

    self::assertCount(1, $subjects);
    self::assertFalse($subjects[0]->isDownload());
    self::assertSame('original', $subjects[0]->type);
    self::assertSame('resize', $subjects[0]->mode);
    self::assertNull($subjects[0]->width);
    self::assertNull($subjects[0]->height);
  }

  // Private: responses

  public function testAGrantedPrivateDownloadIsSentByPhp(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PDF_VALUE, $this->grantingChecker($subjects));

    $response = $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');

    self::assertInstanceOf(BinaryFileResponse::class, $response);
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame(realpath("{$this->root}/storage/uploads/document_entity/document/".self::PDF_VALUE), $response->getFile()->getRealPath());
    self::assertPrivateHeaders($response);
    self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    self::assertStringContainsString('contract.pdf', (string) $response->headers->get('Content-Disposition'));
    self::assertSame('application/pdf', $response->headers->get('Content-Type'));
    self::assertSame('File Transfer', $response->headers->get('Content-Description'));
    self::assertFalse($response->headers->has('X-Accel-Redirect'));
  }

  public function testAGrantedPrivateThumbnailIsSentInline(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PNG_VALUE, $this->grantingChecker($subjects));

    $response = $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document');

    self::assertInstanceOf(BinaryFileResponse::class, $response);
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertPrivateHeaders($response);
    self::assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
    self::assertSame('image/png', $response->headers->get('Content-Type'));
    self::assertSame('Generate', $response->headers->get('Austral'));
    $realPath = (string) $response->getFile()->getRealPath();
    self::assertTrue(FieldFileMapping::isPathInside($realPath, (string) realpath("{$this->root}/storage")), 'A private thumbnail stays in the private folder.');
  }

  public function testAGrantedPrivateDownloadIsSentByNginxWithXAccelRedirect(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PDF_VALUE, $this->grantingChecker($subjects), xAccelRedirectEnabled: true);

    $response = $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');

    self::assertNotInstanceOf(BinaryFileResponse::class, $response);
    self::assertSame('', $response->getContent());
    self::assertSame('/protected-uploads/uploads/document_entity/document/'.self::PDF_VALUE, $response->headers->get('X-Accel-Redirect'));
    self::assertPrivateHeaders($response);
    self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    self::assertSame('application/pdf', $response->headers->get('Content-Type'));
  }

  public function testAGrantedPrivateThumbnailIsSentByNginxWithXAccelRedirect(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PNG_VALUE, $this->grantingChecker($subjects), xAccelRedirectEnabled: true, xAccelRedirectPrefix: '/internal/');

    $response = $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document');

    self::assertSame('', $response->getContent());
    self::assertStringStartsWith('/internal/', (string) $response->headers->get('X-Accel-Redirect'));
    self::assertStringNotContainsString('//', (string) $response->headers->get('X-Accel-Redirect'));
    self::assertStringNotContainsString($this->root, (string) $response->headers->get('X-Accel-Redirect'), 'A path relative to the private folder.');
    self::assertPrivateHeaders($response);
    self::assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
  }

  public function testEachSegmentOfTheXAccelRedirectPathIsUrlEncoded(): void
  {
    $value = 'my contract?#%__UNIQID__abc.pdf';
    file_put_contents("{$this->root}/storage/uploads/document_entity/document/{$value}", "%PDF-1.4\n");
    $subjects = [];
    $controller = $this->controller('private', $value, $this->grantingChecker($subjects), xAccelRedirectEnabled: true);

    $response = $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'my contract');

    self::assertSame('/protected-uploads/uploads/document_entity/document/'.rawurlencode($value), $response->headers->get('X-Accel-Redirect'));
    self::assertSame('/protected-uploads/uploads/document_entity/document/my%20contract%3F%23%25__UNIQID__abc.pdf', $response->headers->get('X-Accel-Redirect'));
  }

  public function testAPrivateFileOutsideOfThePrivateFolderIsSentByPhp(): void
  {
    $subjects = [];
    $controller = $this->controller('private', self::PDF_VALUE, $this->grantingChecker($subjects), xAccelRedirectEnabled: true, privatePath: "{$this->root}/other-storage");

    $response = $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');

    self::assertInstanceOf(BinaryFileResponse::class, $response);
    self::assertFalse($response->headers->has('X-Accel-Redirect'));
    self::assertPrivateHeaders($response);
  }

  // Private: not found, answered as a refusal without the access role (the ids cannot be enumerated)

  /**
   * @return iterable<string, array{string, string|null, bool}>
   */
  public static function privateFilesNotFound(): iterable
  {
    foreach (['thumbnail', 'download'] as $action)
    {
      yield "{$action}, unknown entity" => [$action, self::PDF_VALUE, false];
      yield "{$action}, empty field" => [$action, null, true];
    }
  }

  #[DataProvider('privateFilesNotFound')]
  public function testAPrivateFileNotFoundIsARefusalWithoutTheAccessRole(string $action, ?string $value, bool $withObject): void
  {
    $attributes = [];
    $subjects = [];
    $controller = $this->controller('private', $value, $this->checker(true, false, $attributes, $subjects), withObject: $withObject);

    $exception = self::thrown(self::action($action), $controller);

    self::assertInstanceOf(AccessDeniedException::class, $exception);
    self::assertSame([PrivateFileVoter::ATTRIBUTE], $exception->getAttributes());
    self::assertNull($exception->getSubject());
    self::assertSame([], $subjects, 'AUSTRAL_FILE_ACCESS is never voted.');
    self::assertNotContains(PrivateFileVoter::ATTRIBUTE, $attributes);
    self::assertContains(self::ROLE, $attributes);
  }

  #[DataProvider('privateFilesNotFound')]
  public function testAPrivateFileNotFoundIsA404WithTheAccessRole(string $action, ?string $value, bool $withObject): void
  {
    $attributes = [];
    $subjects = [];
    $controller = $this->controller('private', $value, $this->checker(true, true, $attributes, $subjects), withObject: $withObject);

    $this->assertNotFoundWithoutPath(self::action($action), $controller);
    self::assertSame([], $subjects, 'AUSTRAL_FILE_ACCESS is never voted.');
    self::assertNotContains(PrivateFileVoter::ATTRIBUTE, $attributes);
  }

  #[DataProvider('privateFilesNotFound')]
  public function testAPrivateFileNotFoundIsARefusalWithoutTheSecurityComponent(string $action, ?string $value, bool $withObject): void
  {
    $controller = $this->controller('private', $value, null, withObject: $withObject);

    self::assertInstanceOf(AccessDeniedHttpException::class, self::thrown(self::action($action), $controller));
  }

  /**
   * @return iterable<string, array{string, string|null, bool, string|null}>
   */
  public static function privateFilesNotFoundWithoutAccessRole(): iterable
  {
    foreach (self::privateFilesNotFound() as $name => $case)
    {
      yield "{$name}, null role" => [...$case, null];
      yield "{$name}, empty role" => [...$case, ''];
    }
  }

  #[DataProvider('privateFilesNotFoundWithoutAccessRole')]
  public function testWithoutAccessRoleConfiguredAPrivateFileNotFoundIsAlwaysARefusal(string $action, ?string $value, bool $withObject, ?string $accessRole): void
  {
    $attributes = [];
    $subjects = [];
    // the checker grants the role: without access role configured, it is never asked
    $controller = $this->controller('private', $value, $this->checker(true, true, $attributes, $subjects), withObject: $withObject, accessRole: $accessRole);

    self::assertInstanceOf(AccessDeniedException::class, self::thrown(self::action($action), $controller));
    self::assertSame([], $attributes);
  }

  public function testAMissingPrivateFileIsA404WithALogForTheAccessRole(): void
  {
    $attributes = [];
    $subjects = [];
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())->method('log')->with(LogLevel::ERROR, self::stringContains('missing from the private folder'), self::anything());
    $controller = $this->controller('private', 'missing__UNIQID__abc.pdf', $this->checker(true, true, $attributes, $subjects), $logger);

    $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'missing'), $controller);
    self::assertCount(1, $subjects, 'Voted before looking for the file.');
  }

  public function testAMissingPrivateFileIsARefusalWithoutTheAccessRole(): void
  {
    $subjects = [];
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())->method('log')->with(LogLevel::ERROR, self::stringContains('Answered as a refusal.'), self::anything());
    $controller = $this->controller('private', 'missing__UNIQID__abc.pdf', $this->grantingChecker($subjects), $logger);

    $exception = self::thrown(static fn (FileController $controller) => $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'missing'), $controller);

    self::assertInstanceOf(AccessDeniedException::class, $exception);
  }

  public function testAPrivateFileStillInThePublicFolderIsA404ForTheAccessRole(): void
  {
    $attributes = [];
    $subjects = [];
    $controller = $this->controller('private', self::PNG_VALUE, $this->checker(true, true, $attributes, $subjects));
    $filesystem = new Filesystem();
    $filesystem->remove("{$this->root}/storage/uploads/document_entity/document/".self::PNG_VALUE);

    $this->assertNotFoundWithoutPath(self::action('thumbnail'), $controller);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function visibilities(): iterable
  {
    yield 'public' => ['public'];
    yield 'private' => ['private'];
  }

  #[DataProvider('visibilities')]
  public function testAnUnknownFieldIsA404(string $visibility): void
  {
    $attributes = [];
    $subjects = [];
    $controller = $this->controller($visibility, self::PNG_VALUE, $this->checker(true, false, $attributes, $subjects), withField: false);

    $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'unknown'), $controller);
    $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->download(Request::create('/download'), 'document_entity', 'unknown', self::ID, 'contract'), $controller);
    self::assertSame([], $attributes, 'Nothing is voted.');
  }

  public function testAnUnknownEntityOfAPublicFieldIsA404(): void
  {
    $controller = $this->controller('public', self::PNG_VALUE, null, withObject: false);

    $this->assertNotFoundWithoutPath(self::action('thumbnail'), $controller);
    $this->assertNotFoundWithoutPath(self::action('download'), $controller);
  }

  // Thumbnail: ?force and bounds

  /**
   * @return iterable<string, array{bool, bool, bool}>
   */
  public static function forces(): iterable
  {
    yield 'ignored without debug nor role' => [false, false, false];
    yield 'honoured in debug' => [true, false, true];
    yield 'honoured with the access role' => [false, true, true];
    yield 'honoured in debug with the access role' => [true, true, true];
  }

  #[DataProvider('forces')]
  public function testForceRegeneratesOnlyInDebugOrWithTheAccessRole(bool $debug, bool $hasRole, bool $regenerated): void
  {
    $thumbnailFolder = "{$this->root}/public/thumbnail/document_entity/".self::ID.'/document/original/resize-ratio/x';
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", 'stale thumbnail');
    touch("{$thumbnailFolder}/photo.png", 1700000000);
    $attributes = [];
    $subjects = [];
    $controller = $this->controller('public', self::PNG_VALUE, $this->checker(false, $hasRole, $attributes, $subjects), debug: $debug);

    $response = $controller->thumbnail(self::signedRequest(['force' => '1']), 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame($regenerated ? (string) base64_decode(self::PNG, true) : 'stale thumbnail', $response->getContent());
  }

  public function testWithoutForceTheThumbnailIsNotRegeneratedNorTheRoleAsked(): void
  {
    $thumbnailFolder = "{$this->root}/public/thumbnail/document_entity/".self::ID.'/document/original/resize-ratio/x';
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", 'stale thumbnail');
    $attributes = [];
    $subjects = [];
    $controller = $this->controller('public', self::PNG_VALUE, $this->checker(false, true, $attributes, $subjects), debug: true);

    $response = $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    self::assertSame('stale thumbnail', $response->getContent());
    self::assertSame([], $attributes);
  }

  /**
   * @return iterable<string, array{string, string, string}>
   */
  public static function dimensionsOutOfBounds(): iterable
  {
    foreach (['public', 'private'] as $visibility)
    {
      yield "{$visibility}, width too large" => [$visibility, '4001', ''];
      yield "{$visibility}, height too large" => [$visibility, '', '4001'];
      yield "{$visibility}, negative width" => [$visibility, '-1', ''];
      yield "{$visibility}, negative height" => [$visibility, '300', '-20'];
      yield "{$visibility}, width not a number" => [$visibility, 'abc', ''];
      yield "{$visibility}, height with a unit" => [$visibility, '300', '200px'];
    }
  }

  #[DataProvider('dimensionsOutOfBounds')]
  public function testADimensionOutOfBoundsIsA404BeforeAnyVoteOrLoading(string $visibility, string $width, string $height): void
  {
    $checker = $this->createMock(AuthorizationCheckerInterface::class);
    $checker->expects(self::never())->method('isGranted');
    $controller = $this->controller($visibility, self::PNG_VALUE, $checker);

    $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->thumbnail(self::signedRequest(['force' => '1']), 'document_entity', self::ID, 'document', 'original', 'resize', $width, $height), $controller);
    self::assertSame(0, $this->objectLoads, 'The entity is not loaded.');
  }

  /**
   * The segments of the URL "{width}x{height}" (empty when not given, e.g. "160x"), the dimensions given to the vote.
   *
   * @return iterable<string, array{string, string, string, int|null, int|null}>
   */
  public static function dimensionsInBounds(): iterable
  {
    yield 'maximum width, height empty' => ['4000', '', '4000x', 4000, null];
    yield 'width empty, height' => ['', '300', 'x300', null, 300];
    yield 'minimum width, maximum height' => ['1', '4000', '1x4000', 1, 4000];
    yield 'zero: not given' => ['0', '0', 'x', null, null];
    yield 'empty: not given' => ['', '', 'x', null, null];
  }

  #[DataProvider('dimensionsInBounds')]
  public function testADimensionInBoundsIsAccepted(string $width, string $height, string $sizeFolder, ?int $expectedWidth, ?int $expectedHeight): void
  {
    $thumbnailFolder = "{$this->root}/public/thumbnail/document_entity/".self::ID."/document/original/resize-ratio/{$sizeFolder}";
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", (string) base64_decode(self::PNG, true));
    $controller = $this->controller('public', self::PNG_VALUE, null);

    $response = $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document', 'original', 'resize', $width, $height, 'photo', 'png');

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame((string) base64_decode(self::PNG, true), $response->getContent());
  }

  /**
   * testAThumbnailWithOneDimensionIsServedFromItsRoute
   * The segments of the route "{width}x{height}" (an empty one for a dimension not given, e.g. "160x") are given to the
   * controller as Symfony gives them: strings.
   *
   * @return void
   */
  public function testAThumbnailWithOneDimensionIsServedFromItsRoute(): void
  {
    $routes = new YamlFileLoader(new FileLocator(\dirname(__DIR__, 2).'/config'))->load('routes.yaml');
    $parameters = new UrlMatcher($routes, new RequestContext())->match('/thumbnail/document_entity/'.self::ID.'/document/original/resize/160x/photo.png');
    self::assertSame('160', $parameters['width']);
    self::assertSame('', $parameters['height']);
    $request = self::signedRequest();
    $request->attributes->add($parameters);
    $thumbnailFolder = "{$this->root}/public/thumbnail/document_entity/".self::ID.'/document/original/resize-ratio/160x';
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", (string) base64_decode(self::PNG, true));
    $controller = $this->controller('public', self::PNG_VALUE, null);

    $response = $controller->thumbnail(...new ArgumentResolver()->getArguments($request, $controller->thumbnail(...)));

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  #[DataProvider('dimensionsInBounds')]
  public function testThePrivateFileOfTheVoteHasTheDimensionsGiven(string $width, string $height, string $sizeFolder, ?int $expectedWidth, ?int $expectedHeight): void
  {
    $subjects = [];
    $thumbnailFolder = "{$this->root}/storage/thumbnail/document_entity/".self::ID."/document/original/resize-ratio/{$sizeFolder}";
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", (string) base64_decode(self::PNG, true));
    $controller = $this->controller('private', self::PNG_VALUE, $this->grantingChecker($subjects));

    $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document', 'original', 'resize', $width, $height, 'photo', 'png');

    self::assertCount(1, $subjects);
    self::assertSame($expectedWidth, $subjects[0]->width);
    self::assertSame($expectedHeight, $subjects[0]->height);
  }

  // Thumbnail: signature of the address

  /**
   * Addresses without valid signature: the query of a request on /thumbnail.
   *
   * @return iterable<string, array{string}>
   */
  public static function unsignedQueries(): iterable
  {
    $signature = self::signature('/thumbnail');

    yield 'no signature' => [''];
    yield 'empty signature' => ['?sig='];
    yield 'wrong signature' => ['?sig='.str_repeat('0', ThumbnailSigner::SIGNATURE_LENGTH)];
    yield 'truncated signature' => ['?sig='.substr($signature, 0, 31)];
    yield 'signature in an array' => ["?sig[]={$signature}"];
    yield 'text in an array' => ['?sig[]=x'];
    yield 'signature of another address' => ['?sig='.self::signature('/thumbnail/other')];
    yield 'signature of another secret' => ['?sig='.self::signature('/thumbnail', 'other-secret')];
  }

  #[DataProvider('unsignedQueries')]
  public function testWithoutSignatureNoThumbnailIsWritten(string $query): void
  {
    $before = $this->files();
    // with the access role: ?force does not open the rendering
    $attributes = [];
    $subjects = [];
    $controller = $this->controller('public', self::PNG_VALUE, $this->checker(true, true, $attributes, $subjects));
    $requests = ["/thumbnail{$query}", '/thumbnail'.('' === $query ? '?' : "{$query}&").'force=1'];

    foreach ($requests as $url)
    {
      // without size, with a size, with a crop, without the name of the file, in another format
      foreach ([['original', '', '', 'photo', 'png'], ['original', '300', '', 'photo', 'png'], ['desktop', '300', '200', 'photo', 'png'], ['original', '', '', null, null], ['original', '', '', 'photo', 'webp'], ['original', '', '', 'other', 'png']] as [$type, $width, $height, $value, $extension])
      {
        $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->thumbnail(Request::create($url), 'document_entity', self::ID, 'document', $type, 'resize', $width, $height, $value, $extension), $controller);
      }
    }
    self::assertSame($before, $this->files(), 'Nothing is written.');
    self::assertSame([], $attributes, 'The access role is not asked.');
  }

  public function testTheSameThumbnailIsWrittenWithTheSignature(): void
  {
    $before = $this->files();
    $controller = $this->controller('public', self::PNG_VALUE, null);

    $response = $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame(['public/thumbnail/document_entity/'.self::ID.'/document/original/resize-ratio/x/photo.png'], array_values(array_diff($this->files(), $before)));
  }

  public function testWithoutSignerNoThumbnailIsWritten(): void
  {
    $before = $this->files();
    $controller = $this->controller('public', self::PNG_VALUE, null, thumbnailSigner: null);

    $this->assertNotFoundWithoutPath(self::action('thumbnail'), $controller);
    self::assertSame($before, $this->files());
  }

  /**
   * Without kernel.secret: 404 as without signature and an error in the log, never a 500.
   */
  #[TestWith([''])]
  #[TestWith([null])]
  public function testWithoutSecretNoThumbnailIsWritten(?string $secret): void
  {
    $before = $this->files();
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::exactly(2))->method('error')->with(self::stringContains('kernel.secret is empty'), self::anything());
    $controller = $this->controller('public', self::PNG_VALUE, null, $logger, debug: true, thumbnailSigner: new ThumbnailSigner($secret));

    foreach (['', '?sig=', '?sig[]=x', '?sig='.self::signature('/thumbnail'), '?sig=x&force=1'] as $query)
    {
      $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->thumbnail(Request::create("/thumbnail{$query}"), 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png'), $controller);
    }
    self::assertSame($before, $this->files());
  }

  #[DataProvider('unsignedQueries')]
  public function testAThumbnailOnTheDiskIsServedWithoutSignature(string $query): void
  {
    $thumbnailFolder = "{$this->root}/public/thumbnail/document_entity/".self::ID.'/document/original/resize-ratio/300x';
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", 'stale thumbnail');
    $before = $this->files();
    $controller = $this->controller('public', self::PNG_VALUE, null, debug: true);

    foreach (["/thumbnail{$query}", '/thumbnail'.('' === $query ? '?' : "{$query}&").'force=1'] as $url)
    {
      $response = $controller->thumbnail(Request::create($url), 'document_entity', self::ID, 'document', 'original', 'resize', '300', '', 'photo', 'png');

      self::assertSame(Response::HTTP_OK, $response->getStatusCode());
      self::assertSame('stale thumbnail', $response->getContent(), 'Never regenerated without signature.');
      self::assertPublicThumbnailHeaders($response);
    }
    self::assertSame($before, $this->files());
  }

  /**
   * The path is signed as the browser sends it, with the base URL of a site in a subfolder.
   */
  public function testTheBaseUrlOfTheRequestIsSigned(): void
  {
    $server = ['SCRIPT_NAME' => '/site/index.php', 'SCRIPT_FILENAME' => '/var/www/site/index.php', 'PHP_SELF' => '/site/index.php'];
    $controller = $this->controller('public', self::PNG_VALUE, null);
    $render = static fn (string $signature): \Closure => static fn (FileController $controller): Response => $controller->thumbnail(Request::create("/site/thumbnail?sig={$signature}", server: $server), 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    $this->assertNotFoundWithoutPath($render(self::signature('/thumbnail')), $controller);
    self::assertSame(Response::HTTP_OK, $render(self::signature('/site/thumbnail'))($controller)->getStatusCode());
  }

  /**
   * The vote comes first: a refused user gets the same answer whatever the signature.
   */
  #[DataProvider('unsignedQueries')]
  public function testAPrivateThumbnailIsRefusedWithTheSameAnswerWithoutSignature(string $query): void
  {
    $before = $this->files();
    foreach (['refused' => [self::PNG_VALUE, true], 'unknown entity' => [self::PNG_VALUE, false], 'empty field' => [null, true]] as $name => [$value, $withObject])
    {
      $exceptions = [];
      foreach ([Request::create("/thumbnail{$query}"), self::signedRequest()] as $request)
      {
        $attributes = [];
        $subjects = [];
        $controller = $this->controller('private', $value, $this->checker(false, false, $attributes, $subjects), withObject: $withObject);
        $exception = self::thrown(static fn (FileController $controller) => $controller->thumbnail($request, 'document_entity', self::ID, 'document', 'original', 'resize', '300', '', 'photo', 'png'), $controller);
        self::assertInstanceOf(AccessDeniedException::class, $exception, $name);
        $exceptions[] = [$exception->getMessage(), $exception->getCode(), $exception->getAttributes(), \count($subjects), $attributes];
      }
      self::assertSame($exceptions[1], $exceptions[0], $name);

      $controller = $this->controller('private', $value, null, withObject: $withObject);
      self::assertInstanceOf(AccessDeniedHttpException::class, self::thrown(static fn (FileController $controller) => $controller->thumbnail(Request::create("/thumbnail{$query}"), 'document_entity', self::ID, 'document'), $controller), $name);
    }
    self::assertSame($before, $this->files());
  }

  /**
   * A granted user: 404 without signature, after the vote, then the thumbnail once it is on the disk.
   */
  public function testAGrantedPrivateThumbnailIsRenderedOnlyWithASignature(): void
  {
    $before = $this->files();
    $subjects = [];
    $controller = $this->controller('private', self::PNG_VALUE, $this->grantingChecker($subjects));
    $thumbnail = static fn (Request $request): \Closure => static fn (FileController $controller): Response => $controller->thumbnail($request, 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    $this->assertNotFoundWithoutPath($thumbnail(Request::create('/thumbnail')), $controller);
    self::assertCount(1, $subjects, 'Voted before the signature.');
    self::assertSame($before, $this->files());

    self::assertPrivateHeaders($thumbnail(self::signedRequest())($controller));
    $response = $thumbnail(Request::create('/thumbnail'))($controller);
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertPrivateHeaders($response);
  }

  // Public

  public function testAPublicThumbnailKeepsItsPublicCache(): void
  {
    $controller = $this->controller('public', self::PNG_VALUE, null);

    $response = $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document');

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame((string) base64_decode(self::PNG, true), $response->getContent());
    self::assertTrue($response->headers->hasCacheControlDirective('public'));
    self::assertFalse($response->headers->hasCacheControlDirective('private'));
    self::assertSame(31536000, $response->getMaxAge());
    self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
    self::assertNotNull($response->getEtag());
    self::assertNotNull($response->getLastModified());
    self::assertSame('image/png', $response->headers->get('Content-Type'));
    self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    self::assertNotNull($response->headers->get('Access-Control-Expose-Headers'));
    self::assertSame('Generate', $response->headers->get('Austral'));
    self::assertFalse($response->headers->has('X-Accel-Redirect'));
    self::assertPublicThumbnailHeaders($response);
  }

  public function testAPublicThumbnailNotModifiedIsA304(): void
  {
    $lastModified = 1700000000;
    $thumbnailFolder = "{$this->root}/public/thumbnail/document_entity/".self::ID.'/document/original/resize-ratio/x';
    mkdir($thumbnailFolder, 0o777, true);
    file_put_contents("{$thumbnailFolder}/photo.png", (string) base64_decode(self::PNG, true));
    touch("{$thumbnailFolder}/photo.png", $lastModified);
    $etag = 'W/"'.md5((string) $lastModified).'"';
    $controller = $this->controller('public', self::PNG_VALUE, null);

    $request = self::signedRequest();
    $request->headers->set('If-None-Match', $etag);
    $response = $controller->thumbnail($request, 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    self::assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
    self::assertEmpty($response->getContent());
    self::assertSame($etag, $response->getEtag());
    self::assertPublicThumbnailHeaders($response);

    $request = self::signedRequest();
    $request->headers->set('If-None-Match', 'W/"other"');
    $response = $controller->thumbnail($request, 'document_entity', self::ID, 'document', 'original', 'resize', '', '', 'photo', 'png');

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame((string) base64_decode(self::PNG, true), $response->getContent());
    self::assertPublicThumbnailHeaders($response);
  }

  public function testAPublicDownload(): void
  {
    $controller = $this->controller('public', self::PDF_VALUE, null);

    $response = $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');

    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame("%PDF-1.4\n%Austral test\n", $response->getContent());
    self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    self::assertStringContainsString('contract.pdf', (string) $response->headers->get('Content-Disposition'));
    self::assertSame('File Transfer', $response->headers->get('Content-Description'));
    self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
    self::assertSecurityHeaders($response);
    self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
  }

  public function testAMissingPublicFileIsA404(): void
  {
    $controller = $this->controller('public', 'missing__UNIQID__abc.pdf', null);

    $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'missing'), $controller);
  }

  /**
   * @return iterable<string, array{string, string, string, string}>
   */
  public static function valuesLeavingTheFolder(): iterable
  {
    yield 'value ..' => ['original', 'resize', '..', 'png'];
    yield 'value with a slash' => ['original', 'resize', '../../../uploads/document_entity/document/photo__UNIQID__abc', 'png'];
    yield 'value with a backslash' => ['original', 'resize', '..\\photo', 'png'];
    yield 'extension with a slash' => ['original', 'resize', 'photo', 'png/../../x'];
    yield 'type ..' => ['..', 'resize', 'photo', 'png'];
    yield 'mode with a slash' => ['original', 'resize/../..', 'photo', 'png'];
    yield 'value .' => ['original', 'resize', '.', 'png'];
    yield 'value with a question mark' => ['original', 'resize', 'photo?x', 'png'];
    yield 'value with a percent' => ['original', 'resize', 'photo%2F..', 'png'];
    yield 'value with a hash' => ['original', 'resize', 'photo#x', 'png'];
    yield 'value with a null byte' => ['original', 'resize', "photo\0", 'png'];
    yield 'value with a new line' => ['original', 'resize', "photo\nx", 'png'];
    yield 'value with a delete character' => ['original', 'resize', "photo\x7f", 'png'];
    yield 'extension with a control character' => ['original', 'resize', 'photo', "png\t"];
  }

  #[DataProvider('valuesLeavingTheFolder')]
  public function testAValueOfTheUrlNeverBuildsAPathOutsideOfTheFolder(string $type, string $mode, string $value, string $extension): void
  {
    $controller = $this->controller('public', self::PNG_VALUE, null);

    $this->assertNotFoundWithoutPath(static fn (FileController $controller) => $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document', $type, $mode, '', '', $value, $extension), $controller);
  }

  /**
   * Cache-Control private (never public), no MIME sniffing, restrictive Content-Security-Policy, no CORS.
   */
  private static function assertPrivateHeaders(Response $response): void
  {
    self::assertSecurityHeaders($response);
    self::assertTrue($response->headers->hasCacheControlDirective('private'));
    self::assertFalse($response->headers->hasCacheControlDirective('public'));
    self::assertFalse($response->headers->hasCacheControlDirective('max-age'));
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    self::assertFalse($response->headers->has('Access-Control-Expose-Headers'));
  }

  /**
   * No MIME sniffing and the restrictive Content-Security-Policy of the controller, on every file sent.
   */
  private static function assertSecurityHeaders(Response $response): void
  {
    $contentSecurityPolicy = new \ReflectionClassConstant(FileController::class, 'CONTENT_SECURITY_POLICY');
    self::assertSame($contentSecurityPolicy->getValue(), $response->headers->get('Content-Security-Policy'));
    self::assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
    self::assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
  }

  /**
   * Public cache and CORS of a public thumbnail.
   */
  private static function assertPublicThumbnailHeaders(Response $response): void
  {
    self::assertSecurityHeaders($response);
    self::assertTrue($response->headers->hasCacheControlDirective('public'));
    self::assertFalse($response->headers->hasCacheControlDirective('private'));
    self::assertSame(31536000, $response->getMaxAge());
    self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
    self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    self::assertNotNull($response->headers->get('Access-Control-Expose-Headers'));
  }

  /**
   * Signature of a path.
   */
  private static function signature(string $path, string $secret = self::SECRET): string
  {
    parse_str((string) parse_url(new ThumbnailSigner($secret)->sign($path), PHP_URL_QUERY), $query);
    self::assertIsString($query[ThumbnailSigner::PARAMETER] ?? null);

    return $query[ThumbnailSigner::PARAMETER];
  }

  /**
   * Request of a thumbnail with a signed address.
   *
   * @param array<string, string> $query
   */
  private static function signedRequest(array $query = []): Request
  {
    return Request::create('/thumbnail', 'GET', $query + [ThumbnailSigner::PARAMETER => self::signature('/thumbnail')]);
  }

  /**
   * Relative paths of every file of the test, sorted.
   *
   * @return list<string>
   */
  private function files(): array
  {
    $files = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file)
    {
      $files[] = substr((string) $file, \strlen($this->root) + 1);
    }
    sort($files);

    return $files;
  }

  /**
   * Thumbnail or download of the field "document" of the entity 42.
   *
   * @return \Closure(FileController<object>): Response
   */
  private static function action(string $action): \Closure
  {
    if ('thumbnail' === $action)
    {
      return static fn (FileController $controller): Response => $controller->thumbnail(self::signedRequest(), 'document_entity', self::ID, 'document');
    }

    return static fn (FileController $controller): Response => $controller->download(Request::create('/download'), 'document_entity', 'document', self::ID, 'contract');
  }

  /**
   * The exception thrown by an action of the controller.
   *
   * @param \Closure(FileController<object>): Response $action
   * @param FileController<object>                     $controller
   */
  private static function thrown(\Closure $action, FileController $controller): \Throwable
  {
    try
    {
      $action($controller);
    }
    catch (\Throwable $exception)
    {
      return $exception;
    }
    self::fail('An exception is expected.');
  }

  /**
   * @param \Closure(FileController<object>): Response $action
   * @param FileController<object>                     $controller
   */
  private function assertNotFoundWithoutPath(\Closure $action, FileController $controller): void
  {
    try
    {
      $action($controller);
      self::fail('A 404 is expected.');
    }
    catch (NotFoundHttpException $exception)
    {
      self::assertSame('File not found.', $exception->getMessage());
      self::assertStringNotContainsString($this->root, $exception->getMessage());
    }
  }

  /**
   * Authorization checker that grants AUSTRAL_FILE_ACCESS, without the access role, and keeps the subjects of the votes.
   *
   * @param list<PrivateFile<object>> $subjects
   */
  private function grantingChecker(array &$subjects): AuthorizationCheckerInterface
  {
    $attributes = [];

    return $this->checker(true, false, $attributes, $subjects);
  }

  /**
   * Authorization checker: AUSTRAL_FILE_ACCESS on a PrivateFile granted or not, the access role (self::ROLE)
   * granted or not; keeps the attributes asked and the subjects of the votes on AUSTRAL_FILE_ACCESS.
   *
   * @param list<mixed>               $attributes
   * @param list<PrivateFile<object>> $subjects
   */
  private function checker(bool $grantsFile, bool $hasRole, array &$attributes, array &$subjects): AuthorizationCheckerInterface
  {
    $checker = $this->createStub(AuthorizationCheckerInterface::class);
    $checker->method('isGranted')->willReturnCallback(static function (mixed $attribute, mixed $subject = null) use ($grantsFile, $hasRole, &$attributes, &$subjects): bool {
      $attributes[] = $attribute;
      if (PrivateFileVoter::ATTRIBUTE === $attribute && $subject instanceof PrivateFile)
      {
        $subjects[] = $subject;

        return $grantsFile;
      }

      return self::ROLE === $attribute && null === $subject && $hasRole;
    });

    return $checker;
  }

  /**
   * Controller with a real ImageRender and FileDownloader on the field "document" of the entity 42.
   *
   * @param string               $visibility      public: files in public/, private: files in storage/
   * @param string|null          $value           Stored file name of the field
   * @param bool                 $withObject      Whether the entity 42 exists
   * @param bool                 $withField       Whether the field is mapped
   * @param string|null          $privatePath     Private folder, storage/ when null
   * @param bool                 $debug           kernel.debug
   * @param string|null          $accessRole      austral_entity_file.private.access_role
   * @param ThumbnailSigner|null $thumbnailSigner null: no address is signed
   *
   * @return FileController<object>
   */
  private function controller(
    string $visibility,
    ?string $value,
    ?AuthorizationCheckerInterface $authorizationChecker,
    ?LoggerInterface $logger = null,
    bool $xAccelRedirectEnabled = false,
    string $xAccelRedirectPrefix = '/protected-uploads',
    bool $withObject = true,
    bool $withField = true,
    ?string $privatePath = null,
    bool $debug = false,
    ?string $accessRole = self::ROLE,
    ?ThumbnailSigner $thumbnailSigner = new ThumbnailSigner(self::SECRET),
  ): FileController {
    $storage = 'private' === $visibility ? "{$this->root}/storage" : "{$this->root}/public";
    $uploadParameters = new UploadParameters('default_file', false, [], null, null, $visibility);
    $uploadParameters->keyname = 'document';
    /** @var FieldFileMapping<DocumentEntity> $fieldFileMapping */
    $fieldFileMapping = new FieldFileMapping($uploadParameters, new Path("{$storage}/uploads/document_entity", "{$storage}/thumbnail/document_entity"));
    $entityMapping = new EntityMapping(DocumentEntity::class, 'document_entity');
    $entityMapping->addFieldMapping('document', $fieldFileMapping);

    $object = new DocumentEntity();
    $object->setId(self::ID);
    $object->setDocument($value);

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getObject')->willReturnCallback(function () use ($withObject, $object): ?DocumentEntity {
      ++$this->objectLoads;

      return $withObject ? $object : null;
    });
    $mapping->method('getFieldsMappingByFieldname')->willReturn($withField ? $fieldFileMapping : null);

    $imageRender = new ImageRender(
      $mapping,
      $this->createStub(Image::class),
      $this->createStub(UploadsConfiguration::class),
      $this->createStub(Cropper::class),
      $this->createStub(Compression::class),
    );

    return new FileController(
      $imageRender,
      new FileDownloader($mapping),
      $authorizationChecker,
      $logger,
      $privatePath ?? "{$this->root}/storage",
      $xAccelRedirectEnabled,
      $xAccelRedirectPrefix,
      $debug,
      $accessRole,
      $thumbnailSigner,
    );
  }
}
