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

namespace Austral\EntityFileBundle\Tests\DependencyInjection;

use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Bridge\Admin\Listener\ConfigurationCheckListener;
use Austral\EntityFileBundle\Bridge\Form\Listener\UploadFormListener;
use Austral\EntityFileBundle\Command\CompressCommand;
use Austral\EntityFileBundle\Command\VisibilityCommand;
use Austral\EntityFileBundle\Controller\FileController;
use Austral\EntityFileBundle\DependencyInjection\AustralEntityFileExtension;
use Austral\EntityFileBundle\File\Download\FileDownloader;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\EntityFileBundle\File\Import\RemoteFileImporter;
use Austral\EntityFileBundle\File\Link\Generator;
use Austral\EntityFileBundle\File\Link\ThumbnailSigner;
use Austral\EntityFileBundle\File\Upload\FileUploader;
use Austral\EntityFileBundle\File\Upload\PendingFileRegistry;
use Austral\EntityFileBundle\Listener\DoctrineListener;
use Austral\EntityFileBundle\Security\PrivateFileVoter;
use Austral\EntityFileBundle\TwigExtension\MediaTwig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The services are defined explicitly: a missing or misnamed argument only shows up when the container
 * is compiled or the service is created. This test loads the extension, with and without the bridges,
 * compiles the container and creates every service of the bundle.
 */
final class ContainerTest extends TestCase
{
  /**
   * Bundles whose bridges are loaded when they are registered.
   */
  private const array BRIDGED_BUNDLES = [
    'AustralFormBundle' => 'Austral\\FormBundle\\AustralFormBundle',
    'AustralAdminBundle' => 'Austral\\AdminBundle\\AustralAdminBundle',
  ];

  /**
   * Public aliases: the supported way to get a service from the container.
   * Listeners are called by the dispatchers, never fetched: their aliases stay private.
   */
  private const array PUBLIC_ALIASES = [
    'austral.entity_file.compression',
    'austral.entity_file.compression.config',
    'austral.entity_file.cropper',
    'austral.entity_file.cropper.config',
    'austral.entity_file.downloader',
    'austral.entity_file.image',
    'austral.entity_file.image.render',
    'austral.entity_file.image_size.config',
    'austral.entity_file.link.generator',
    'austral.entity_file.remote_file_importer',
    'austral.entity_file.uploader',
    'austral.entity_file.uploads.config',
  ];

  /**
   * Names available in Twig templates.
   */
  private const array TWIG_FILTERS = [
    'austral_entity_file_download_url', 'austral_entity_file_exist', 'austral_entity_file_image_ratio',
    'austral_entity_file_image_size', 'austral_entity_file_image_url', 'austral_entity_file_is_image',
    'austral_entity_file_mime_type', 'austral_entity_file_parameters', 'austral_entity_file_path',
    'austral_entity_file_size',
  ];

  private const array TWIG_FUNCTIONS = [
    'austral_entity_file_exist', 'austral_entity_file_image_ratio', 'austral_entity_file_image_size',
    'austral_entity_file_is_image', 'austral_entity_file_mime_type', 'austral_entity_file_parameters',
    'austral_entity_file_path', 'austral_entity_file_size', 'download', 'image',
  ];

  /**
   * @return iterable<string, array{string, class-string, bool}>
   */
  public static function serviceIds(): iterable
  {
    foreach ([false, true] as $withBridges)
    {
      foreach (self::serviceClasses($withBridges) as $id => $class)
      {
        yield ($withBridges ? 'with bridges: ' : '').$id => [$id, $class, $withBridges];
      }
    }
  }

  /**
   * @param class-string $class
   */
  #[DataProvider('serviceIds')]
  public function testEveryServiceCanBeCreated(string $id, string $class, bool $withBridges): void
  {
    $container = $this->compiledContainer(publicServices: true, withBridges: $withBridges);

    self::assertInstanceOf($class, $container->get($id));
  }

  public function testTheBridgesAreLoadedOnlyWhenTheirBundleIsRegistered(): void
  {
    $withoutBridges = self::loadExtension(withBridges: false);
    $withBridges = self::loadExtension(withBridges: true);

    self::assertFalse($withoutBridges->hasDefinition(UploadFormListener::class));
    self::assertFalse($withoutBridges->hasDefinition(ConfigurationCheckListener::class));
    self::assertTrue($withBridges->hasDefinition(UploadFormListener::class));
    self::assertTrue($withBridges->hasDefinition(ConfigurationCheckListener::class));
    self::assertSame(
      [['event' => 'austral.admin.configuration_check', 'method' => 'configurationCheck']],
      $withBridges->getDefinition(ConfigurationCheckListener::class)->getTag('kernel.event_listener')
    );
  }

  public function testOnlyTheAustralAliasesArePublic(): void
  {
    $container = self::loadExtension(withBridges: true);

    foreach ($container->getDefinitions() as $id => $definition)
    {
      if (self::isServiceOfTheBundle($id))
      {
        self::assertFalse($definition->isPublic(), sprintf('The service "%s" must be private.', $id));
      }
    }
    $publicAliases = [];
    foreach ($container->getAliases() as $id => $alias)
    {
      if ($alias->isPublic())
      {
        $publicAliases[] = $id;
      }
    }
    sort($publicAliases);
    self::assertSame(self::PUBLIC_ALIASES, $publicAliases);
  }

  public function testPublicAliasesCanBeFetched(): void
  {
    $classes = self::aliasClasses();
    $container = $this->compiledContainer(publicServices: false, withBridges: false);

    foreach (self::PUBLIC_ALIASES as $alias)
    {
      self::assertTrue($container->has($alias), sprintf('The alias "%s" must be public.', $alias));
      self::assertInstanceOf($classes[$alias], $container->get($alias));
    }
  }

  public function testTheControllerIsRegisteredForItsRoutes(): void
  {
    $container = $this->compiledContainer(publicServices: true, withBridges: false);

    self::assertArrayHasKey(FileController::class, $container->findTaggedServiceIds('controller.service_arguments'));
  }

  public function testTheCommandIsRegisteredWithItsNameAndTheEventDispatcher(): void
  {
    $container = $this->compiledContainer(publicServices: true, withBridges: false);

    $tags = $container->findTaggedServiceIds('console.command');
    self::assertArrayHasKey('austral.file.compress.command', $tags);
    self::assertSame('austral:file:compress', $tags['austral.file.compress.command'][0]['command'] ?? null);

    $command = $container->get('austral.file.compress.command');
    self::assertInstanceOf(CompressCommand::class, $command);
    $dispatcher = new \ReflectionProperty($command, 'eventDispatcher')->getValue($command);
    self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
  }

  public function testTheVisibilityCommandIsRegisteredWithItsNameAndTheStorages(): void
  {
    $definition = self::loadExtension(withBridges: false)->getDefinition('austral.entity_file.visibility.command');
    self::assertSame(VisibilityCommand::class, $definition->getClass());
    self::assertSame('%kernel.project_dir%/%austral.file.public.path%', $definition->getArgument('$publicPath'));
    self::assertSame('%austral_entity_file.private.path%', $definition->getArgument('$privatePath'));

    $container = $this->compiledContainer(publicServices: true, withBridges: false);
    $tags = $container->findTaggedServiceIds('console.command');
    self::assertArrayHasKey('austral.entity_file.visibility.command', $tags);
    self::assertSame('austral:entity-file:visibility', $tags['austral.entity_file.visibility.command'][0]['command'] ?? null);

    $command = $container->get('austral.entity_file.visibility.command');
    self::assertInstanceOf(VisibilityCommand::class, $command);
    self::assertSame(sys_get_temp_dir().'/public', self::propertyValue($command, 'publicPath'));
    self::assertSame(sys_get_temp_dir().'/storage', self::propertyValue($command, 'privatePath'));
    self::assertInstanceOf(EventDispatcherInterface::class, self::propertyValue($command, 'eventDispatcher'));
  }

  /**
   * Voter of the private files: tagged for SecurityBundle, its alias stays private, the access decision manager is
   * optional (without SecurityBundle the voter is never called).
   */
  public function testThePrivateFileVoterIsTaggedWithAPrivateAlias(): void
  {
    $container = self::loadExtension(withBridges: false);

    $definition = $container->getDefinition(PrivateFileVoter::class);
    self::assertSame([[]], $definition->getTag('security.voter'));
    self::assertFalse($definition->isPublic());
    $accessDecisionManager = $definition->getArgument('$accessDecisionManager');
    self::assertInstanceOf(Reference::class, $accessDecisionManager);
    self::assertSame('security.access.decision_manager', (string) $accessDecisionManager);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $accessDecisionManager->getInvalidBehavior());
    self::assertSame('%austral_entity_file.private.access_role%', $definition->getArgument('$accessRole'));

    self::assertTrue($container->hasAlias('austral.entity_file.private_file.voter'));
    self::assertSame(PrivateFileVoter::class, (string) $container->getAlias('austral.entity_file.private_file.voter'));
    self::assertFalse($container->getAlias('austral.entity_file.private_file.voter')->isPublic());

    $voter = $this->compiledContainer(publicServices: true, withBridges: false)->get(PrivateFileVoter::class);
    self::assertInstanceOf(PrivateFileVoter::class, $voter);
    self::assertNull(self::propertyValue($voter, 'accessDecisionManager'), 'Without SecurityBundle.');
    self::assertSame('ROLE_ADMIN_ACCESS', self::propertyValue($voter, 'accessRole'));
  }

  public function testTheControllerReceivesTheSecurityAndThePrivateStorage(): void
  {
    $definition = self::loadExtension(withBridges: false)->getDefinition(FileController::class);
    foreach (['$authorizationChecker' => 'security.authorization_checker', '$logger' => 'logger'] as $argument => $serviceId)
    {
      $reference = $definition->getArgument($argument);
      self::assertInstanceOf(Reference::class, $reference);
      self::assertSame($serviceId, (string) $reference);
      self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $reference->getInvalidBehavior(), "{$argument} is optional.");
    }
    self::assertSame('%austral_entity_file.private.path%', $definition->getArgument('$privatePath'));
    self::assertSame('%austral_entity_file.private.x_accel_redirect.enabled%', $definition->getArgument('$xAccelRedirectEnabled'));
    self::assertSame('%austral_entity_file.private.x_accel_redirect.prefix%', $definition->getArgument('$xAccelRedirectPrefix'));
    self::assertSame('%kernel.debug%', $definition->getArgument('$debug'));
    self::assertSame('%austral_entity_file.private.access_role%', $definition->getArgument('$accessRole'));

    $controller = $this->compiledContainer(publicServices: true, withBridges: false)->get(FileController::class);
    self::assertInstanceOf(FileController::class, $controller);
    self::assertNull(self::propertyValue($controller, 'authorizationChecker'), 'Without SecurityBundle: private files refused.');
    self::assertNull(self::propertyValue($controller, 'logger'));
    self::assertSame(sys_get_temp_dir().'/storage', self::propertyValue($controller, 'privatePath'));
    self::assertFalse(self::propertyValue($controller, 'xAccelRedirectEnabled'));
    self::assertSame('/protected-uploads', self::propertyValue($controller, 'xAccelRedirectPrefix'));
    self::assertTrue(self::propertyValue($controller, 'debug'));
    self::assertSame('ROLE_ADMIN_ACCESS', self::propertyValue($controller, 'accessRole'));
  }

  /**
   * The same signer, with the secret of the application, for the generator (signature) and the controller (check).
   *
   * @return void
   */
  public function testTheThumbnailSignerReceivesTheSecretOfTheApplication(): void
  {
    $container = self::loadExtension(withBridges: false);
    self::assertSame('%kernel.secret%', $container->getDefinition(ThumbnailSigner::class)->getArgument('$secret'));
    self::assertFalse($container->getDefinition(ThumbnailSigner::class)->isPublic());

    $container = $this->compiledContainer(publicServices: true, withBridges: false);
    $signer = $container->get(ThumbnailSigner::class);
    self::assertInstanceOf(ThumbnailSigner::class, $signer);
    self::assertSame(new ThumbnailSigner('test-secret')->sign('/thumbnail'), $signer->sign('/thumbnail'));
    foreach ([Generator::class, FileController::class] as $id)
    {
      self::assertSame($signer, self::propertyValue($container->get($id), 'thumbnailSigner'), $id);
    }
  }

  /**
   * The translator of the application is optional: without it, the error of a required file is in English.
   *
   * @return void
   */
  public function testTheUploaderReceivesTheTranslatorOfTheApplication(): void
  {
    $reference = self::loadExtension(withBridges: false)->getDefinition(FileUploader::class)->getArgument('$translator');
    self::assertInstanceOf(Reference::class, $reference);
    self::assertSame('translator', (string) $reference);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $reference->getInvalidBehavior());

    $uploader = $this->compiledContainer(publicServices: true, withBridges: false)->get(FileUploader::class);
    self::assertInstanceOf(FileUploader::class, $uploader);
    self::assertNull(self::propertyValue($uploader, 'translator'));
  }

  /**
   * The downloader keeps the file of the request: forgotten between two requests of a worker.
   */
  public function testTheDownloaderIsReset(): void
  {
    $definition = self::loadExtension(withBridges: false)->getDefinition(FileDownloader::class);

    self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    self::assertContains(ResetInterface::class, (array) class_implements(FileDownloader::class));
  }

  /**
   * The importer receives the uploader, the configuration and the optional logger, no HTTP client of the application
   * (it creates its own one), and forgets its DNS resolutions between two requests of a worker.
   */
  public function testTheRemoteFileImporterReceivesItsConfiguration(): void
  {
    $definition = self::loadExtension(withBridges: false)->getDefinition(RemoteFileImporter::class);

    self::assertSame('%austral_entity_file.remote_import.max_size%', $definition->getArgument('$maxSize'));
    self::assertSame('%austral_entity_file.remote_import.timeout%', $definition->getArgument('$timeout'));
    self::assertSame('austral.entity_file.uploader', (string) $definition->getArgument('$fileUploader'));
    self::assertArrayNotHasKey('$httpClient', $definition->getArguments());
    self::assertArrayNotHasKey('$proxy', $definition->getArguments());
    $logger = $definition->getArgument('$logger');
    self::assertInstanceOf(Reference::class, $logger);
    self::assertSame('logger', (string) $logger);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $logger->getInvalidBehavior());
    self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    self::assertContains(ResetInterface::class, (array) class_implements(RemoteFileImporter::class));

    $importer = $this->compiledContainer(publicServices: false, withBridges: false)->get('austral.entity_file.remote_file_importer');
    self::assertInstanceOf(RemoteFileImporter::class, $importer);
    self::assertSame(10 * 1024 * 1024, self::propertyValue($importer, 'maxSize'));
    self::assertSame(10.0, self::propertyValue($importer, 'timeout'));
    self::assertNull(self::propertyValue($importer, 'httpClient'));
    self::assertNull(self::propertyValue($importer, 'client'), 'No HTTP client is created before the first import.');
  }

  /**
   * Every picture decoded by the bundle (upload, import, thumbnails, croppings) goes through Image, which refuses a
   * picture above max_pixels.
   */
  public function testTheImageReceivesTheMaximumNumberOfPixels(): void
  {
    $definition = self::loadExtension(withBridges: false)->getDefinition(Image::class);
    self::assertSame('%austral_entity_file.max_pixels%', $definition->getArgument('$maxPixels'));

    $image = $this->compiledContainer(publicServices: false, withBridges: false)->get('austral.entity_file.image');
    self::assertInstanceOf(Image::class, $image);
    self::assertSame(Image::DEFAULT_MAX_PIXELS, self::propertyValue($image, 'maxPixels'));
  }

  public function testThePrivateParameters(): void
  {
    $container = $this->compiledContainer(publicServices: false, withBridges: false);

    self::assertSame(sys_get_temp_dir().'/storage', $container->getParameter('austral_entity_file.private.path'));
    self::assertSame('ROLE_ADMIN_ACCESS', $container->getParameter('austral_entity_file.private.access_role'));
    self::assertFalse($container->getParameter('austral_entity_file.private.x_accel_redirect.enabled'));
    self::assertSame('/protected-uploads', $container->getParameter('austral_entity_file.private.x_accel_redirect.prefix'));
  }

  public function testTheConfigurationCheckListenerReceivesThePrivateStorage(): void
  {
    $definition = self::loadExtension(withBridges: true)->getDefinition(ConfigurationCheckListener::class);

    self::assertSame('%austral_entity_file.private.path%', $definition->getArgument('$privatePath'));
    self::assertSame('%austral_entity_file.private.access_role%', $definition->getArgument('$accessRole'));
    self::assertSame('%austral_entity_file.private.x_accel_redirect.enabled%', $definition->getArgument('$xAccelRedirectEnabled'));
    self::assertSame('%kernel.environment%', $definition->getArgument('$environment'));

    $listener = $this->compiledContainer(publicServices: true, withBridges: true)->get(ConfigurationCheckListener::class);
    self::assertInstanceOf(ConfigurationCheckListener::class, $listener);
    self::assertSame(sys_get_temp_dir().'/storage', self::propertyValue($listener, 'privatePath'));
    self::assertSame('test', self::propertyValue($listener, 'environment'));
  }

  /**
   * A Doctrine event listener (not a subscriber), on every connection: removal of the files of a removed entity, and
   * deletion of the waiting files after the flush.
   */
  public function testTheDoctrineListenerListensToPreRemoveAndToTheFlush(): void
  {
    $definition = self::loadExtension(withBridges: false)->getDefinition(DoctrineListener::class);

    self::assertSame([['event' => 'preRemove'], ['event' => 'onFlush'], ['event' => 'postFlush']], $definition->getTag('doctrine.event_listener'));
    self::assertSame('austral.entity_file.pending_files', (string) $definition->getArgument('$pendingFiles'));
    self::assertSame([], self::loadExtension(withBridges: false)->findTaggedServiceIds('doctrine.event_subscriber'));

    $listener = $this->compiledContainer(publicServices: true, withBridges: false)->get(DoctrineListener::class);
    self::assertInstanceOf(DoctrineListener::class, $listener);
    self::assertInstanceOf(PendingFileRegistry::class, self::propertyValue($listener, 'pendingFiles'));
  }

  /**
   * The registry of the files waiting for the save of their entity is shared by the uploader and the Doctrine
   * listener, and removes the new files never saved at the end of the request or of the command, and between two
   * messages of a worker. Its alias stays private.
   */
  public function testThePendingFilesAreSharedAndReset(): void
  {
    $container = self::loadExtension(withBridges: false);
    $definition = $container->getDefinition(PendingFileRegistry::class);

    self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    self::assertSame(
      [['event' => 'kernel.terminate', 'method' => 'reset'], ['event' => 'console.terminate', 'method' => 'reset']],
      $definition->getTag('kernel.event_listener')
    );
    self::assertContains(ResetInterface::class, (array) class_implements(PendingFileRegistry::class));
    $logger = $definition->getArgument('$logger');
    self::assertInstanceOf(Reference::class, $logger);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $logger->getInvalidBehavior());
    self::assertSame(PendingFileRegistry::class, (string) $container->getAlias('austral.entity_file.pending_files'));
    self::assertFalse($container->getAlias('austral.entity_file.pending_files')->isPublic());
    self::assertSame('austral.entity_file.pending_files', (string) $container->getDefinition(FileUploader::class)->getArgument('$pendingFiles'));

    $compiled = $this->compiledContainer(publicServices: true, withBridges: false);
    $uploader = $compiled->get(FileUploader::class);
    $listener = $compiled->get(DoctrineListener::class);
    self::assertSame(self::propertyValue($uploader, 'pendingFiles'), self::propertyValue($listener, 'pendingFiles'));
    self::assertSame($compiled->get(PendingFileRegistry::class), self::propertyValue($uploader, 'pendingFiles'));
  }

  public function testTheTwigExtensionIsTaggedAndDeclaresTheTemplateNames(): void
  {
    $container = $this->compiledContainer(publicServices: true, withBridges: false);

    self::assertArrayHasKey(MediaTwig::class, $container->findTaggedServiceIds('twig.extension'));

    $twig = $container->get(MediaTwig::class);
    self::assertInstanceOf(MediaTwig::class, $twig);
    self::assertSame(self::TWIG_FILTERS, self::sortedNames($twig->getFilters()));
    self::assertSame(self::TWIG_FUNCTIONS, self::sortedNames($twig->getFunctions()));
    self::assertSame([], $twig->getTests());
  }

  /**
   * @param array<int|string, \Twig\TwigFilter|\Twig\TwigFunction|\Twig\TwigTest> $callables
   *
   * @return list<string>
   */
  private static function sortedNames(array $callables): array
  {
    $names = [];
    foreach ($callables as $callable)
    {
      $names[] = $callable->getName();
    }
    sort($names);

    return $names;
  }

  /**
   * Value of a property set by the constructor of a service.
   */
  private static function propertyValue(object $object, string $property): mixed
  {
    $reflection = new \ReflectionProperty($object, $property);

    return $reflection->getValue($object);
  }

  private static function isServiceOfTheBundle(string $id): bool
  {
    return str_starts_with($id, 'Austral\\EntityFileBundle\\') || str_starts_with($id, 'austral.entity_file') || str_starts_with($id, 'austral.file');
  }

  /**
   * @return array<string, class-string> the class of each service of the bundle, by service id
   */
  private static function serviceClasses(bool $withBridges): array
  {
    $classes = [];
    foreach (self::loadExtension($withBridges)->getDefinitions() as $id => $definition)
    {
      if (self::isServiceOfTheBundle($id))
      {
        $class = $definition->getClass() ?? $id;
        if (!class_exists($class))
        {
          self::fail(sprintf('The class "%s" of the service "%s" does not exist.', $class, $id));
        }
        $classes[$id] = $class;
      }
    }

    return $classes;
  }

  /**
   * @return array<string, class-string> the class of the service behind each public alias
   */
  private static function aliasClasses(): array
  {
    $container = self::loadExtension(withBridges: false);
    $services = self::serviceClasses(withBridges: false);
    $classes = [];
    foreach (self::PUBLIC_ALIASES as $alias)
    {
      self::assertTrue($container->hasAlias($alias), sprintf('The alias "%s" is not defined.', $alias));
      $target = (string) $container->getAlias($alias);
      self::assertArrayHasKey($target, $services, sprintf('The alias "%s" points to "%s", which is not a service of the bundle.', $alias, $target));
      $classes[$alias] = $services[$target];
    }

    return $classes;
  }

  /**
   * The services that the bundle needs from the application are added as minimal definitions:
   * the entity mapping and the router are set after the compilation.
   */
  private static function loadExtension(bool $withBridges): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', sys_get_temp_dir());
    $container->setParameter('kernel.bundles', $withBridges ? self::BRIDGED_BUNDLES : []);
    $container->setParameter('kernel.default_locale', 'en');
    $container->setParameter('kernel.environment', 'test');
    $container->setParameter('kernel.debug', true);
    $container->setParameter('kernel.secret', 'test-secret');
    $container->setDefinition('event_dispatcher', new Definition(EventDispatcher::class));
    $container->setDefinition('parameter_bag', new Definition(ContainerBag::class, [new Reference('service_container')]));
    $container->setDefinition('austral.entity.mapping', new Definition(Mapping::class)->setSynthetic(true)->setPublic(true));
    $container->setDefinition('router', new Definition(RouterInterface::class)->setSynthetic(true)->setPublic(true));
    new AustralEntityFileExtension()->load([], $container);

    return $container;
  }

  private function compiledContainer(bool $publicServices, bool $withBridges): ContainerBuilder
  {
    $container = self::loadExtension($withBridges);
    if ($publicServices)
    {
      foreach ($container->getDefinitions() as $id => $definition)
      {
        if (self::isServiceOfTheBundle($id))
        {
          $definition->setPublic(true);
        }
      }
    }
    $container->compile();
    // Mapping is only stored by the services of the bundle: an instance without its own dependencies is enough.
    $container->set('austral.entity.mapping', new \ReflectionClass(Mapping::class)->newInstanceWithoutConstructor());
    $container->set('router', $this->createStub(RouterInterface::class));

    return $container;
  }
}
