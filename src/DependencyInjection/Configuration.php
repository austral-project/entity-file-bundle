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

namespace Austral\EntityFileBundle\DependencyInjection;

use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\File\Image\Image;
use Austral\ToolsBundle\AustralTools;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Austral File Entity Bundle Configuration.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class Configuration implements ConfigurationInterface
{
  /**
   * Highest maximum size of an imported file, in bytes (50M).
   */
  public const int REMOTE_IMPORT_MAX_SIZE_LIMIT = 50 * 1024 * 1024;

  /**
   * Highest timeout of the download of an imported file, in seconds.
   */
  public const float REMOTE_IMPORT_TIMEOUT_LIMIT = 60.0;

  /**
   * {@inheritdoc}
   */
  public function getConfigTreeBuilder(): TreeBuilder
  {
    $treeBuilder = new TreeBuilder('austral_entity_file');
    $rootNode = $treeBuilder->getRootNode();
    $children = $rootNode->children();

    // compression
    $compression = $children->arrayNode('compression')->addDefaultsIfNotSet();
    $compression->children()->scalarNode('command')->end();
    $optionsProto = $compression->children()->arrayNode('options')->arrayPrototype();
    $this->buildCompressionOptionsNode($optionsProto);

    // cropper
    $cropperProto = $children->arrayNode('cropper')->defaultValue($this->getCropperDefault())->arrayPrototype();
    $this->buildCropperNode($cropperProto);

    // image_size
    $imageSizeProto = $children->arrayNode('image_size')->defaultValue($this->getImageSizeDefault())->arrayPrototype();
    $this->buildImageSizeNode($imageSizeProto);

    // uploads
    $uploadsProto = $children->arrayNode('uploads')->defaultValue($this->getUploadsDefault())->arrayPrototype();
    $this->buildUploadsNode($uploadsProto);

    // private storage
    $private = $children->arrayNode('private')->addDefaultsIfNotSet();
    $this->buildPrivateNode($private);

    // pictures above this number of pixels are never decoded (upload, import, thumbnails, croppings)
    $children->integerNode('max_pixels')
      ->info('Maximum number of pixels (width x height, read from the header) of a picture that is decoded: above, an upload or an import is refused and no thumbnail is generated. GD does not respect memory_limit.')
      ->defaultValue(Image::DEFAULT_MAX_PIXELS)
      ->min(1)
      ->end();

    // import of a remote file (RemoteFileImporter)
    $remoteImport = $children->arrayNode('remote_import')->addDefaultsIfNotSet();
    $this->buildRemoteImportNode($remoteImport);

    return $treeBuilder;
  }

  /**
   * Import of a picture from a public HTTPS address (RemoteFileImporter).
   *
   * @param ArrayNodeDefinition $node
   *
   * @return ArrayNodeDefinition
   */
  protected function buildRemoteImportNode(ArrayNodeDefinition $node): ArrayNodeDefinition
  {
    $children = $node->children();
    $children->scalarNode('max_size')
      ->info('Maximum size of an imported file ("10M", "512k" or bytes, at most 50M); the sizeMax of the field can lower it.')
      ->defaultValue('10M')
      ->validate()
        ->ifTrue(static function (mixed $value): bool {
          $bytes = \is_int($value) ? $value : (\is_string($value) ? AustralTools::unHumanizeSize($value) : 0);

          return $bytes <= 0 || $bytes > self::REMOTE_IMPORT_MAX_SIZE_LIMIT;
        })
        ->thenInvalid('The max_size of remote_import must be a size between 1 byte and 50M ("10M", "512k" or bytes), %s given.')
      ->end()
      ->end();
    $children->floatNode('timeout')
      ->info('Timeout of the download in seconds (at most 60): idle timeout of each request, and the whole download, redirections included, is bounded to 3 times this value.')
      ->defaultValue(10.0)
      ->min(0.1)
      ->max(self::REMOTE_IMPORT_TIMEOUT_LIMIT)
      ->end();

    return $node;
  }

  /**
   * Private storage of the files of the fields with the "private" visibility: served by FileController after a vote
   * of the security voters (PrivateFileVoter), never by the web server directly.
   *
   * @param ArrayNodeDefinition $node
   *
   * @return ArrayNodeDefinition
   */
  protected function buildPrivateNode(ArrayNodeDefinition $node): ArrayNodeDefinition
  {
    $children = $node->children();
    $children->scalarNode('path')
      ->info('Root folder of the private files (uploads/ and thumbnail/), outside of the public folder and of var/.')
      ->defaultValue('%kernel.project_dir%/storage')
      ->cannotBeEmpty()
      ->end();
    $children->scalarNode('access_role')
      ->info('Role granted by the default voter (role hierarchy applied); null: the default voter always abstains.')
      ->defaultValue('ROLE_ADMIN_ACCESS')
      ->end();

    $xAccelRedirect = $children->arrayNode('x_accel_redirect')->addDefaultsIfNotSet();
    $xAccelRedirectChildren = $xAccelRedirect->children();
    $xAccelRedirectChildren->booleanNode('enabled')
      ->info('Lets nginx send the private files (X-Accel-Redirect header) instead of PHP.')
      ->defaultFalse()
      ->end();
    $xAccelRedirectChildren->scalarNode('prefix')
      ->info('Internal nginx location whose alias is the private folder.')
      ->defaultValue('/protected-uploads')
      ->cannotBeEmpty()
      ->validate()
        ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || !str_starts_with($value, '/'))
        ->thenInvalid('The prefix of x_accel_redirect must start with "/", %s given.')
      ->end()
      ->end();

    return $node;
  }

  /**
   * @param ArrayNodeDefinition $node
   *
   * @return ArrayNodeDefinition
   */
  protected function buildCompressionOptionsNode(ArrayNodeDefinition $node): ArrayNodeDefinition
  {
    $children = $node->children();
    $children->scalarNode('quality')->end();
    $children->scalarNode('level')->end();

    return $node;
  }

  /**
   * @param ArrayNodeDefinition $node
   *
   * @return ArrayNodeDefinition
   */
  protected function buildCropperNode(ArrayNodeDefinition $node): ArrayNodeDefinition
  {
    $children = $node->children();
    $children->scalarNode('name')->cannotBeEmpty()->end();
    $children->scalarNode('picto')->cannotBeEmpty()->end();
    $children->scalarNode('ratio')->cannotBeEmpty()->end();

    return $node;
  }

  /**
   * @param ArrayNodeDefinition $node
   *
   * @return ArrayNodeDefinition
   */
  protected function buildImageSizeNode(ArrayNodeDefinition $node): ArrayNodeDefinition
  {
    $children = $node->children();

    $width = $children->arrayNode('width');
    $widthChildren = $width->children();
    $widthChildren->scalarNode('min')->end();
    $widthChildren->scalarNode('max')->end();

    $height = $children->arrayNode('height');
    $heightChildren = $height->children();
    $heightChildren->scalarNode('min')->end();
    $heightChildren->scalarNode('max')->end();

    return $node;
  }

  /**
   * @param ArrayNodeDefinition $node
   *
   * @return ArrayNodeDefinition
   */
  protected function buildUploadsNode(ArrayNodeDefinition $node): ArrayNodeDefinition
  {
    $children = $node->children();

    // size
    $size = $children->arrayNode('size');
    $sizeChildren = $size->children();
    $sizeChildren->scalarNode('max')
      ->defaultValue('1024k')
      ->isRequired()
      ->cannotBeEmpty()
      ->end();

    // mimeTypes
    $mimeTypes = $children->arrayNode('mimeTypes');
    $mimeTypes->scalarPrototype()->end();

    // errors
    $errors = $children->arrayNode('errors');
    $errorsChildren = $errors->children();
    $errorsChildren->scalarNode('maxSize')->end();
    $errorsChildren->scalarNode('mimeTypes')->end();

    // visibility: absent = public
    $children->enumNode('visibility')
      ->info('Storage of the files of the fields using this rule: public (default) or private.')
      ->values([UploadParameters::VISIBILITY_PUBLIC, UploadParameters::VISIBILITY_PRIVATE])
      ->end();

    return $node;
  }

  /**
   * @return array<string, array<string, array<int|string, string>>>
   */
  public function getUploadsDefault(): array
  {
    return [
      'default_image' => [
        'size' => [
          'max' => '100M',
        ],
        'mimeTypes' => [
          'image/jpg',
          'image/jpeg',
          'image/png',
          'image/gif',
          'image/svg',
          'image/svg+xml',
        ],
        'errors' => [
          'maxSize' => 'file.errors.maxSize',
          'mimeTypes' => 'file.errors.mimeTypes',
        ],
      ],
      'default_file' => [
        'size' => [
          'max' => '100M',
        ],
        'mimeTypes' => [
          'image/jpg',
          'image/jpeg',
          'image/png',
          'image/gif',
          'image/tiff',
          // ## ADD new format
          'image/webp',
          'image/svg+xml',
          'image/heif',
          'image/heic',
          'image/heif-sequence',
          'image/heic-sequence',
          // ### Type Mime PDF
          'application/pdf',
          'application/x-pdf',
          'application/acrobat',
          'applications/vnd.pdf',
          'text/pdf',
          'text/x-pdf',
          'application/postscript',
          'application/eps',
          'application/x-eps',
          'image/eps',
          'image/x-eps',
          'application/postscript',
          'application/zip',
          'application/x-rar-compressed',
          'application/octet-stream',
        ],
        'errors' => [
          'maxSize' => 'file.errors.maxSize',
          'mimeTypes' => 'file.errors.mimeTypes',
        ],
      ],
    ];
  }

  /**
   * @return array<string, array<string, array<string, int>>>
   */
  public function getImageSizeDefault(): array
  {
    return [
      'default' => [
        'width' => [
          'max' => 10000,
          'min' => 100,
        ],
        'height' => [
          'max' => 10000,
          'min' => 100,
        ],
      ],
    ];
  }

  /**
   * @return array<string, array<string, string>>
   */
  public function getCropperDefault(): array
  {
    return [
      'desktop' => [
        'name' => 'desktop',
        'picto' => 'austral-picto/monitor',
        'ratio' => '',
      ],
      'tablet' => [
        'name' => 'tablet',
        'picto' => 'austral-picto/pad',
        'ratio' => '',
      ],
      'mobile' => [
        'name' => 'mobile',
        'picto' => 'austral-picto/smartphone',
        'ratio' => '',
      ],
    ];
  }
}
