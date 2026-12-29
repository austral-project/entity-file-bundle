# Upgrade from 3.1 to 4.0

## Requirements

- PHP 8.4 minimum
- Symfony 7.4
- Doctrine ORM 3

## Update the dependencies

```diff
- "austral/entity-file-bundle": "^3.1"
+ "austral/entity-file-bundle": "^4.0"
```

All `austral/*` packages must be upgraded to `^4.0` at the same time.

## Breaking changes

### File interfaces in `austral/contracts`

The entity interfaces are in `austral/contracts`, without alias:

| 3.1 | 4.0 |
|-----|-----|
| `Austral\EntityBundle\Entity\Interfaces\FileInterface` | `Austral\Contracts\File\FileInterface` |
| — (the use of `EntityFileCropperTrait` was enough) | `Austral\Contracts\File\CropperInterface` |

**An entity with croppers must now implement `CropperInterface`.** In 3.1, the croppers of an entity were detected by the use of `EntityFileCropperTrait` (or `EntityTranslateMasterFileCropperTrait`). In 4.0 they are detected by the interface. To avoid losing the cropping data without notice, the entity mapping throws a `\LogicException` when an entity uses a cropper trait without implementing the interface.

```diff
- use Austral\EntityBundle\Entity\Interfaces\FileInterface;
+ use Austral\Contracts\File\CropperInterface;
+ use Austral\Contracts\File\FileInterface;
  use Austral\EntityFileBundle\Entity\Traits\EntityFileCropperTrait;

- class Page extends Entity implements FileInterface
+ class Page extends Entity implements FileInterface, CropperInterface
  {
    use EntityFileCropperTrait;
```

### Annotations replaced by attributes

The Doctrine annotations are replaced by PHP attributes, in the `Austral\EntityFileBundle\Attribute` namespace.

| 3.1 | 4.0 |
|-----|-----|
| `Austral\EntityFileBundle\Annotation\Cropper` | `Austral\EntityFileBundle\Attribute\Cropper` |
| `Austral\EntityFileBundle\Annotation\Croppers` | `Austral\EntityFileBundle\Attribute\Croppers` |
| `Austral\EntityFileBundle\Annotation\ImageSize` | `Austral\EntityFileBundle\Attribute\ImageSize` |
| `Austral\EntityFileBundle\Annotation\Path` | `Austral\EntityFileBundle\Attribute\Path` |
| `Austral\EntityFileBundle\Annotation\UploadParameters` | `Austral\EntityFileBundle\Attribute\UploadParameters` |
| `Austral\EntityFileBundle\Annotation\EntityFileAnnotationInterface` | `Austral\EntityFileBundle\Attribute\EntityFileAttributeInterface` |

The `virtualnameField` option of `UploadParameters` is renamed `virtualNameField`.

Before:

```php
use Austral\EntityFileBundle\Annotation as AustralFile;

/**
 * @AustralFile\UploadParameters(configName="page_image", virtualnameField="imageReelname")
 * @AustralFile\ImageSize()
 * @AustralFile\Croppers({"desktop", "tablet", "mobile"})
 */
protected ?string $image = null;
```

After:

```php
use Austral\EntityFileBundle\Attribute as AustralFile;

#[AustralFile\UploadParameters(configName: 'page_image', virtualNameField: 'imageReelname')]
#[AustralFile\ImageSize()]
#[AustralFile\Croppers(croppers: ['desktop', 'tablet', 'mobile'])]
protected ?string $image = null;
```

`Croppers` accepts the names of the croppers defined in the configuration, as in 3.1, or `Cropper` objects: `new AustralFile\Cropper(name: 'favicon', picto: 'austral-picto/globe', ratio: '1/1')`.

### Listeners moved to `src/Bridge/`

The integrations with optional bundles are grouped by target bundle in `src/Bridge/<Bundle>/`, and are only loaded when that bundle is registered in the kernel.

| 3.1 | 4.0 |
|-----|-----|
| `Austral\EntityFileBundle\Listener\UploadFormListener` | `Austral\EntityFileBundle\Bridge\Form\Listener\UploadFormListener` |
| `Austral\EntityFileBundle\Listener\ConfigurationCheckerListener` | `Austral\EntityFileBundle\Bridge\Admin\Listener\ConfigurationCheckListener` (admin-bundle 4) |

Their service ids change too (see "Services: explicit definitions, private class ids"). Only a class that extends one of these listeners, references it by its class name, or decorates its 3.1 service id, must be updated.

### Upload fields in Austral forms (form-bundle 4)

The bridge with form-bundle requires `austral/form-bundle` `^4.0` and follows its new API (see the UPGRADE-4.0 of form-bundle):

| 3.1 | 4.0 |
|-----|-----|
| `formAddAutoFields()` on `austral.event.form.add_auto_fields_after` | `configure()` on `austral.form.configure_after` |
| `fieldConfiguration()` on `austral.event.form.field.configuration` | `buildField()` on `austral.form.field.build` |
| `validate()` on `austral.event.form.validate` | `validate()` on `austral.form.submit` |
| `uploads()` on `austral.event.form.update_before` | `uploads()` on `austral.form.save_before` |
| constructor: `FileUploader`, `UploadsConfiguration`, `CropperConfiguration`, `Generator`, `Mapping` | constructor: `FileUploader`, `Mapping` |
| `UploadField::getUploadFileParameters()['file']` (`reelFilename`, `infos.mimeType`…) filled by the listener | `form.vars.austral.widget.file` (`reel_filename`, `infos.mime_type`…) filled by `UploadFileTypeExtension` for each view |

- The upload fields are configured, and the hidden fields and the editor modal are added, when the mapper is created by `FormMapperFactory` (`austral.form.mapper_factory`): a form built from a mapper created with `new FormMapper()` gets the constraints but not the hidden fields.
- The editor modal is `popup-editor-<field>` with the template `uploadEditor` (option `modal.template`); the `popin.id` option no longer exists.
- The editor modal receives an input for the name of the file (`virtualNameField` of `#[UploadParameters]`) and, for a picture, for its alternative text (new option `altField`): remove the `TextField` of these properties and the `addModal('popup-editor-<field>', …)` from your Admin classes, and add `altField: '<property>'` to the attribute. The property named by `virtualNameField` or `altField` must have a getter and a setter. An input or a modal kept in the Admin class is not duplicated.
- `FormUploadException` is still thrown when an upload fails; the form status `exception` no longer exists.
- In the templates, read the description of the current file in `form.vars.austral.widget.file` instead of `field.uploadFileParameters.file`.

### Services: explicit definitions, private class ids

The services of the bundle are no longer autowired nor autoconfigured: each one is defined with its arguments and tags. As a result, the service ids named after a class are **private**. The `austral.entity_file.*` aliases below are public, and they are the supported way to get a service from the container.

| Class | Public alias |
|-------|--------------|
| `Configuration\UploadsConfiguration` | `austral.entity_file.uploads.config` |
| `Configuration\CropperConfiguration` | `austral.entity_file.cropper.config` |
| `Configuration\ImageSizeConfiguration` | `austral.entity_file.image_size.config` |
| `Configuration\CompressionConfiguration` | `austral.entity_file.compression.config` |
| `File\Upload\FileUploader` | `austral.entity_file.uploader` |
| `File\Download\FileDownloader` | `austral.entity_file.downloader` |
| `File\Image\Image` | `austral.entity_file.image` |
| `File\Image\ImageRender` | `austral.entity_file.image.render` |
| `File\Link\Generator` | `austral.entity_file.link.generator` |
| `File\Cropper\Cropper` | `austral.entity_file.cropper` |
| `File\Compression\Compression` | `austral.entity_file.compression` |

Before:

```php
$uploader = $container->get(\Austral\EntityFileBundle\File\Upload\FileUploader::class);
```

After:

```php
$uploader = $container->get('austral.entity_file.uploader');
```

Injecting a service is not affected: autowiring `Austral\EntityFileBundle\File\Upload\FileUploader` in a constructor of your application keeps working, and so does a reference to an alias in YAML (`'@austral.entity_file.uploader'`).

**Listeners.** They are called by the dispatchers and are not meant to be fetched, so their aliases are private, and the 3.1 aliases are removed:

| 3.1 alias (removed) | 4.0 service id |
|---------------------|----------------|
| `austral.entity_file.doctrine.listener` | `Austral\EntityFileBundle\Listener\DoctrineListener` |
| `austral.entity_file.entity_mapping.listener` | `Austral\EntityFileBundle\Listener\EntityMappingListener` |
| `austral.entity_file.entity_manager.listener` | `Austral\EntityFileBundle\Listener\EntityManagerListener` |
| `austral.entity_file.form.listener` | `Austral\EntityFileBundle\Bridge\Form\Listener\UploadFormListener` |
| `austral.entity_file.configuration_checker.listener` | `Austral\EntityFileBundle\Bridge\Admin\Listener\ConfigurationCheckListener` |

> **Warning:** a service of your application that decorates one of these listeners by its 3.1 alias (`decorates: austral.entity_file.form.listener`) makes the container compilation fail. Decorate the 4.0 service id instead.

The Twig extension `MediaTwig` is registered under its class name; `twig.extension.media` is a private alias. The names used in templates do not change.

### No more service container in the controller, the command and the mapping listener

`FileController`, `CompressCommand` and `EntityMappingListener` no longer receive the service container:

| Class | 3.1 | 4.0 |
|-------|-----|-----|
| `Controller\FileController` | `setContainer()`, then `$this->container->get('austral.entity_file.image.render')` / `->get('austral.entity_file.downloader')` | constructor: `ImageRender $imageRender`, `FileDownloader $fileDownloader` |
| `Command\CompressCommand` | `$this->container->get(…)` | constructor: `Compression $compression`, `Mapping $mapping`; event dispatcher through `setEventDispatcher()` |
| `Listener\EntityMappingListener` | constructor: `ContainerInterface $container` | constructor: `ParameterBagInterface $parameterBag` |

`FileController` is declared as a service with the `controller.service_arguments` tag; the routes of the bundle (`austral_entity_file_thumbnail`, `austral_entity_file_download`) do not change.

A class of yours that extends one of these classes must call the new constructor, and replace `$this->container` by the injected services.

### Doctrine listener

`DoctrineListener` no longer implements `Doctrine\Common\EventSubscriber`: it is registered with a `doctrine.event_listener` tag on `preRemove`, on every connection (in 3.1, only on the `default` connection). `preRemove()` receives a `Doctrine\ORM\Event\PreRemoveEventArgs` instead of `Doctrine\ORM\Event\LifecycleEventArgs`, and `getSubscribedEvents()`, `getEventAdapter()` and `getNamespace()` are removed. A class of yours that extends the listener must update the signature of `preRemove()`.

### Files deleted after the flush

The former file of a field, with its WebP copy, its croppings and its thumbnails, is deleted after the flush that saves
the new value, no longer when the new file is uploaded: an upload or a deletion asked by the form, an import with
`RemoteFileImporter`, and the removal of an entity (no longer in `preRemove`). Until the flush, both files are on the
disk. A new file whose value is never saved (failed flush, entity never flushed) is removed at the end of the request or
of the command, or between two messages of a worker. A flush that fails or is rolled back no longer leaves the database
pointing to a deleted file.

A flush made inside a transaction (`wrapInTransaction()`, `beginTransaction()`, the `doctrine_transaction` middleware of
Messenger) deletes nothing: at the end of the request, of the command or of the message, the row is read again in the
database, outside of any transaction, and the files are deleted only when the database no longer points to them. When
it cannot be read (transaction still open, connection lost), nothing is deleted and a warning is logged.

- Flush the entity manager that manages the entity: a file stored by a command and never flushed is removed at the end
  of the command.
- A code that reads the disk between the upload and the flush (to check that the former file is gone) must do it after
  the flush.
- `FileUploader::deleteFileByFieldname()` and `deleteThumbnails()` still delete at once. The protected
  `FileUploader::removeFile()` is removed.
- With `messenger:consume --no-reset`, the files waiting for a check stay in memory until the worker stops.
- A class that extends `FileUploader` or `DoctrineListener` and calls its constructor can pass the registry
  (`austral.entity_file.pending_files`) as the last argument; without it, the files are deleted at once as before.

### Cropper trait for translated entities

`EntityTranslateMasterFileCropperTrait` of entity-translate-bundle is replaced by a trait of entity-file-bundle:

```diff
- use Austral\EntityTranslateBundle\Entity\Traits\EntityTranslateMasterFileCropperTrait;
+ use Austral\EntityFileBundle\Bridge\EntityTranslate\Entity\Traits\EntityFileCropperTranslateMasterTrait;
```

Rename the `use` inside the class as well.

Reading a cropper value (`getCropperData()`, `getCropperDataByFilename()`, `getGenerateCropperByKey()`) never creates a translation: without a current translation, it returns an empty array. Writing a value (`setCropperData()`, `setGenerateCropperByKey()`) creates the current translation when needed, and throws a `\LogicException` when the translation class does not implement `CropperInterface`.

### Default locale of the file links

The link generator uses `framework.default_locale` (`%kernel.default_locale%`) instead of a `locale` parameter of the application. A project that defined `parameters.locale` only for Austral can remove it and set `framework.default_locale`.

### Configuration of the uploads

A list given by the application replaces the default list instead of its first items. Check the `mimeTypes` of
`config/packages/austral_entity_file.yaml`: in 3.x, `mimeTypes: [image/webp]` on `default_image`
still accepted `image/jpeg`, `image/png`…; in 4.0, only `image/webp`. List every type you accept.

The skeleton `Resources/config/squelette/austral_entity_file.yaml` is removed (its keys `uploads.default.image` and
`cropper` were refused). See the README for the configuration.

Remove the keys `uploads.<rule>.croppers` and `uploads.<rule>.size.min`: they had no effect, and Symfony now refuses
them ("Unrecognized option"). The croppers of a field are given by the attribute `#[AustralFile\Croppers]`.

The messages `uploads.<rule>.errors.maxSize` and `errors.mimeTypes` are now used: check them if you had set them.

### Croppers

- The pictos of the default croppers are names of the design system of Austral 4: `austral-picto/monitor`,
  `austral-picto/pad`, `austral-picto/smartphone`. Rename the pictos of your croppers in
  `config/packages/austral_entity_file.yaml` and in `#[AustralFile\Cropper(…, picto: …)]` (`austral-picto-monitor`
  becomes `austral-picto/monitor`).
- The name of a cropper is translated by the modal of the upload with the key `cropper.<name>.name` (domain
  `austral`): add it to your translations for your own croppers.
- The cropping is made in the modal of the upload field (design-bundle), without rotation nor mirror (never applied in
  3.1). A new picture removes the croppings of the field made on the former one, except those made on the new picture
  before the save.

### Twig functions

The functions `austral_entity_file.<name>` are renamed `austral_entity_file_<name>`, like the filters. `image()`,
`download()` and the filters do not change.

### Thumbnails

The mode `o` of `image()` now crops the image to the size asked, and a WebP image is now resized. The thumbnails
already created keep the old result: delete the folder `public/thumbnail` (and `thumbnail` in `austral_entity_file.private.path`), they are created again
when they are asked.

The URL of an image ends with the parameters `v` and `sig` (`….jpg?v=2f15a9ba&sig=…`): adapt a test or a script that
compares the exact URL.

A new thumbnail is rendered only for an address signed by `image()` or `Generator::image()` (parameter `sig`). Without a
valid signature, only a thumbnail already on the disk is sent; another one answers 404, and `?force` is ignored.

- Replace the addresses of thumbnails written by hand (templates, JavaScript, CSS, contents, e-mails) by `image()`. An
  address changed after `image()` (another size or type) must be signed again:

  ```php
  // Austral\EntityFileBundle\File\Link\ThumbnailSigner $thumbnailSigner
  $url = $thumbnailSigner->sign(str_replace('/300x/', '/600x/', $url));
  ```

- Set `APP_SECRET` (`framework.secret`): it is mandatory, and must be the same on every server of the site. An empty
  secret throws an `\InvalidArgumentException` when an address is signed (`image()`), and `FileController` renders no new
  thumbnail (404, with an error in the log).
- At the deployment, clear the application cache and the HTTP cache (reverse proxy, CDN): the pages they hold have
  addresses without signature. With content-block-bundle, clear the HTML renders of the blocks too:
  `php bin/console austral:cache:rebuild --render`. Delete `public/thumbnail` only after that, to remove the sizes created by visitors.
- A `Generator` or a `FileController` created by hand, or declared again in your services, needs the new last argument
  `$thumbnailSigner` (`'@Austral\EntityFileBundle\File\Link\ThumbnailSigner'`): without it, the addresses are not signed
  and no new thumbnail is rendered. A class that overrides `ImageRender::initRender()` adds the argument
  `bool $render = true`.

### Pictures of huge dimensions (`max_pixels`)

A picture above `austral_entity_file.max_pixels` (40 million pixels by default, width x height read from the header of
the file) is no longer decoded, because GD does not respect `memory_limit`: an upload is refused (error on the field of
an Austral form, `TooManyPixelsException` from `FileUploader::uploadFile()`), and no thumbnail or cropping is generated
for such a picture already stored (its thumbnail answers 404). Raise the limit if the project needs larger pictures and
the server has the memory for them (about 5 bytes by pixel):

```yaml
# config/packages/austral_entity_file.yaml
austral_entity_file:
    max_pixels: 60000000
```

### Files of the translated entities

When a file field belongs to the translation of an entity, its URLs and its thumbnails have the language: `42@fr` instead
of `42` in `/thumbnail/page/42@fr/image/…`. Use `image()` and `download()` to get them. The old URLs still answer, but the
same thumbnail can be shown for two languages: delete `public/thumbnail` and replace the URLs written by hand.

A class that extends `FileUploader` and overrides `copyFilename()`, `copyFile()`, `deleteFileByFieldname()` or
`deleteThumbnails()` must accept an `EntityInterface` instead of a `FileInterface`.

### SVG files

An SVG file whose DOCTYPE declares entities (`<!ENTITY …>`, some old exports of Illustrator) is refused: export it again
without them.

An SVG file that loads an image, a font or a style from an address (`<image href="https://…">`, `url(https://…)`), relative
paths included, is refused too: embed them in the file (`data:`). The files already uploaded are not checked again.

### Compression command

Remove the option `--force` (`-f`) of `austral:file:compress` from your scripts: it had no effect, and is now refused.

### Structure of the bundle and routes

The bundle follows the structure recommended by Symfony: `src/`, `config/` and `translations/` at the root of the package (the `Resources/` folder is removed). The import of the routes changes:

```diff
  # config/routes/austral_entity_file.yaml
  austral_entity_file:
-   resource: '@AustralEntityFileBundle/Resources/config/routes.yaml'
+   resource: '@AustralEntityFileBundle/config/routes.yaml'
```

The routes `austral_entity_file_thumbnail` and `austral_entity_file_download` keep their names and paths.

### Updating a project

```bash
grep -rl 'EntityFileBundle\\Annotation' src/ | xargs perl -pi -e 's/EntityFileBundle\\Annotation\\EntityFileAnnotationInterface/EntityFileBundle\\Attribute\\EntityFileAttributeInterface/g; s/EntityFileBundle\\Annotation/EntityFileBundle\\Attribute/g'
grep -rl 'EntityTranslateMasterFileCropperTrait' src/ | xargs perl -pi -e 's/Austral\\EntityTranslateBundle\\Entity\\Traits\\EntityTranslateMasterFileCropperTrait/Austral\\EntityFileBundle\\Bridge\\EntityTranslate\\Entity\\Traits\\EntityFileCropperTranslateMasterTrait/g; s/\bEntityTranslateMasterFileCropperTrait\b/EntityFileCropperTranslateMasterTrait/g'
grep -rl 'Interfaces\\FileInterface\|Interfaces\\CropperInterface' src/ | xargs perl -pi -e 's/Austral\\(EntityBundle|EntityFileBundle)\\Entity\\Interfaces\\(File|Cropper)Interface/Austral\\Contracts\\File\\$2Interface/g'
```

Then add `CropperInterface` to the entities that use `EntityFileCropperTrait` or `EntityFileCropperTranslateMasterTrait`: this step cannot be done by a command.

The annotations themselves (`/** @AustralFile\... */`) must be rewritten as attributes by hand, or with Rector.

### Protected helper methods are no longer static

These protected methods are now instance methods:

- `FileController::mimeType()`, `safeFilename()` and `asciiFilename()`
- `ImageRender::isPathSegment()`
- `VisibilityCommand::samePath()`
- `EntityMappingListener::realPath()`

A subclass that overrides one of them must declare it without `static` (PHP refuses a static method that overrides a non-static one). A call through `self::` or `static::` from an instance method still works; prefer `$this->`.

```php
// Before
protected static function viewBox(string $path): string

// After
protected function viewBox(string $path): string
```
