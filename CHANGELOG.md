# Changelog

All notable changes to this bundle are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). All Austral bundles share the same major and minor version.

## [Unreleased]

### Added

- `UploadParameters::$altField` (optional argument `altField` of the constructor): property of the alternative text of a picture.
- `Bridge\Form\Listener\UploadFormListener` adds to the modal of the editor of the file (`popup-editor-<field>`) a `TextField` for the name of the file (`virtualNameField`) and, for a picture, a `TextField` for its alternative text (`altField`), labels `fields.reelname.entitled` and `fields.alt.entitled` (domain `austral`, `UploadFormListener::TRANSLATION_DOMAIN`, translated in en and fr). An input declared by the Admin class is kept; a modal `popup-editor-<field>` of the Admin class, in any node of the layout, is reused.
- Unit tests for `EntityFileTrait`, `EntityFileCropperTrait` and the cropper check of `EntityMappingListener`.
- The entity mapping throws a `\LogicException` when an entity uses `EntityFileCropperTrait` or `EntityFileCropperTranslateMasterTrait` without implementing `CropperInterface`.
- `composer-require-checker.json`: symbols of the optional bundles used by `src/Bridge/` are whitelisted.
- `tests/DependencyInjection/ContainerTest.php`: compiles the container with and without the bridges, creates every service and checks the public aliases, the command, the controller and the Twig names.
- Unit tests for the path parameters of `EntityMappingListener`.
- `Bridge\Form\Extension\UploadFileTypeExtension`: describes the uploaded file (real name, paths, MIME type, size, image dimensions) in `form.vars.austral.widget.file` of an `UploadField`, for each form view.
- Tests of the bridge with form-bundle (`tests/Bridge/Form`) and of `FileUploader::validateRequiredFiles()`. `src/Bridge/Form` is analysed by PHPStan again.
- Private files: visibility `public` (default) or `private` of a file field, set on an upload rule (`uploads.<rule>.visibility`) or on the field (`#[UploadParameters(visibility: 'private')]`, which wins over the rule). The default rules stay public. The files of a private field are stored in `austral_entity_file.private.path`: originals and croppings in `uploads/<entity>/`, thumbnails in `thumbnail/<entity>/`.
- Configuration node `private`: `path` (default `%kernel.project_dir%/storage`), `access_role` (default `ROLE_ADMIN_ACCESS`), `x_accel_redirect.enabled` (default `false`) and `x_accel_redirect.prefix` (default `/protected-uploads`), exposed as the parameters `austral_entity_file.private.*`. The container compilation fails (`InvalidConfigurationException`) when `private.path` is inside the public folder of the project.
- The entity mapping throws a `\LogicException` when a folder of a private field (default folder or `#[Path]` attribute) is inside the public folder of the project or is not resolved.
- `Security\PrivateFile`: subject of the vote on a private file (entity, field, field mapping, and the type, mode, width and height asked for a thumbnail).
- `Security\PrivateFileVoter` (tag `security.voter`, private alias `austral.entity_file.private_file.voter`): votes on `AUSTRAL_FILE_ACCESS` (`PrivateFileVoter::ATTRIBUTE`) with a `PrivateFile` subject. It grants the access to an authenticated user who has `private.access_role` (role hierarchy applied), and abstains otherwise; it never denies.
- `FileController` serves the private files on the existing routes `austral_entity_file_thumbnail` and `austral_entity_file_download`, after `isGranted('AUSTRAL_FILE_ACCESS', $privateFile)`: a refused access throws an `AccessDeniedException` (login for an anonymous user, 403 otherwise), and without SecurityBundle every private file is refused. The file is sent by nginx (`X-Accel-Redirect: <prefix>/<path relative to private.path>`) when `x_accel_redirect.enabled` is true, by a `BinaryFileResponse` otherwise, with `Cache-Control: private, no-cache`, `X-Content-Type-Options: nosniff`, a restrictive `Content-Security-Policy` and no CORS header. A missing entity, empty field or missing file is logged and answers like a refused access (login or 403; 403 without SecurityBundle), so that the ids of a private field cannot be enumerated; a user who has `private.access_role` gets a 404.
- Command `austral:entity-file:visibility [entity] [field] [--dry-run]`: moves the files of the fields (originals, croppings, thumbnails) from the opposite storage to the storage of their current visibility. A file already present in the target is kept and the command fails; a field with a `#[Path]` attribute is not moved.
- Configuration check of the admin: a line "visibility" for each rule and file field, and a card for the private storage (folder, access role, X-Accel-Redirect). When at least one field is private, it warns when the folder does not exist or is not writable, when no access role is set, and when `x_accel_redirect` is disabled outside of the `dev` and `test` environments.
- `UploadParameters::VISIBILITY_PUBLIC`, `VISIBILITY_PRIVATE`, `$visibility`, `setVisibility()` (throws `\InvalidArgumentException` for another value) and `isPrivate()`; optional argument `visibility` of the constructor.
- `FieldFileMapping::isPrivate()` and `FieldFileMapping::isPathInside()`; `ImageRender::getFieldFileMapping()` and `getObject()`; `FileDownloader::getObject()` and `getFieldFileMapping()`; `EntityMappingListener::PRIVATE_UPLOAD_PATH` and `PRIVATE_THUMBNAIL_PATH`.
- Optional arguments: `ImageRender::initRender(…, ?FileInterface $object = null)`; `FileController::__construct()` receives `?AuthorizationCheckerInterface`, `?LoggerInterface`, the private path, the X-Accel-Redirect options, `$debug` (`%kernel.debug%`) and `$accessRole` (`%austral_entity_file.private.access_role%`).
- Dependencies `psr/log` and `symfony/security-core`; `symfony/security-bundle` is suggested.
- `Event\FileOwnerEvent` (`austral.entity_file.file_owner`, `FileOwnerEvent::NAME`): "which objects hold this file?". A bundle that decides the access to a private file from the object that shows it dispatches it with the `PrivateFile` (`getPrivateFile()`); the bundles that know the owners answer with `addOwner(object $owner, bool $public = false)`. `getOwners()` returns the owners in the order they were given, each once; `isPublicOwner(object $owner)` tells whether an owner was given as public (an owner given once as public stays public). entity-file-bundle does not dispatch it: seo-bundle does (voter `AUSTRAL_FILE_ACCESS`), and content-block-bundle answers it.
- Dependency `symfony/event-dispatcher-contracts`.
- `File\Import\RemoteFileImporter` (public alias `austral.entity_file.remote_file_importer`, tag `kernel.reset`): `import(FileInterface $object, string $fieldname, string $url, ?string $alt = null)` downloads a picture from a public HTTPS address and stores it in a file field through `FileUploader::uploadFile()`, with its alternative text in the `altField` of the field (required when the field declares one, control and format characters removed, at most 255 characters). HTTPS on the port 443 only (redirections too, at most 3), no credentials in the address, private, local and reserved networks refused after the DNS resolution (`NoPrivateNetworkHttpClient` around a dedicated client that always connects directly, never through a proxy, not even the one of the environment), one deadline for the whole download (3 times the timeout, the DNS resolution not included), download streamed to a temporary file (always deleted) and stopped above the maximum size, JPEG, PNG, WebP or GIF read from the content and restricted to the `mimeTypes` of the field, SVG refused, dimensions limited by `max_pixels` before any decoding, no file left in the folder of the field when the picture cannot be processed, language without translation refused before the download. `acceptedMimeTypes(FieldFileMapping)` gives the types that a field accepts by import.
- `Exception\RemoteFileImportException` (implements `TranslatableInterface`): refusal of an import, with a translation key `file.import.errors.*` of the domain `austral` (`getMessageKey()`, `getMessageParameters()`, `getTranslationDomain()`, `trans()`), translated in en and fr.
- Configuration node `remote_import`: `max_size` (default `10M`, at most `50M`, lowered by the `sizeMax` of the field) and `timeout` (default `10` seconds, at most 60, the whole download bounded to 3 times it), exposed as the parameters `austral_entity_file.remote_import.max_size` and `.timeout`.
- Configuration `max_pixels` (default `40000000`, parameter `austral_entity_file.max_pixels`): maximum number of pixels of a picture that is decoded, read from the header of the file. `Image::checkPixels()` and `Exception\TooManyPixelsException` (width, height and maximum, no path in its message); `Image::open()` and `FileUploader::uploadFile()` (before moving the file) throw it, and `ImageRender` checks it before compressing the copy of a picture without dimensions; `Image::infosForReelImage()` gives the dimensions of the header without decoding such a picture. Optional argument `$maxPixels` of the constructor of `Image`.
- `FileUploader::validateImageSizes(FormInterface $form, FileInterface $object)`: adds the error `file.errors.tooManyPixels` (domain `validators`, en and fr) to each field whose sent picture is above `max_pixels`. `Bridge\Form\Listener\UploadFormListener` calls it on submit, so an Austral form shows the error instead of uploading.

### Changed

- A picture above `max_pixels` (40 million pixels by default) is no longer decoded: an upload is refused, and the thumbnail or the cropping of a stored picture above it is not generated (the thumbnail answers 404).
- `SvgSecurity` refuses an SVG file that loads an external resource (image, symbol, font, filter..., in a link or in a style), with its own message (`externalResourceMessage`): opening the file sent a request to another site. The links (`<a>`), the anchors of the file and the embedded images and fonts are accepted.
- `FileUploader::uploadFile()` deletes the moved file when the picture cannot be processed (instead of leaving it in the folder of the field), then throws the exception again.
- `FileUploader::checkCurrentTranslation()` is public (it was protected): a caller can check the language before preparing a file.
- `Image::open()` throws an `\InvalidArgumentException` (was `\Exception`) when the file is not a picture, with the name of the file and no path in its message: the thumbnail of such a file answers 404 instead of 500.
- **BREAKING** The property named by `virtualNameField` (and by `altField`) of `#[UploadParameters]` is now an input of the forms: it must be readable and writable (getter and setter, or public property). The modal of the editor is also added for a required file without cropper when it has one of these inputs.
- **BREAKING** The protected helper methods are no longer static: `FileController::mimeType()`, `safeFilename()` and `asciiFilename()`; `ImageRender::isPathSegment()`; `VisibilityCommand::samePath()`; `EntityMappingListener::realPath()`. A subclass that overrides one of them declares it without `static`.
- **BREAKING** Every PHP file is in strict mode (`declare(strict_types=1)`): a scalar of the wrong type given to a method of the bundle (an `int` for a `string`, a numeric string for an `int`…) throws a `TypeError` instead of being converted
- Configuration check of the uploads: a card by rule and by file field (`group` of `ConfigurationCheck`), with a line by information (the rule and its status, the maximum size, the MIME types one by line, the size of the images, the upload folder: `configuration.check.uploads.lines.*`) instead of one line joining them; description of the category `configuration.descriptions.uploads`.
- Default upload rules: maximum size 100M (was 2M) for `default_image` and `default_file`; `default_file` accepts by default the images (with WebP, SVG, HEIF / HEIC), PDF, EPS / PostScript, ZIP, RAR and `application/octet-stream`.
- The hidden input of deletion `<field>DeleteFile` (set to 1 by the delete button of the modal of the upload field of design-bundle) is added only for a file that is not required (`FileUploader` deletes only those), and its value is a boolean.
- Sources moved to `src/`, tests to `tests/` (PSR-4 `Austral\EntityFileBundle\` → `src/`).
- **BREAKING** Structure recommended by Symfony: `src/`, `config/` and `translations/` at the root of the package (`AustralEntityFileBundle::getPath()`); the routes are imported from `@AustralEntityFileBundle/config/routes.yaml`.
- **BREAKING** Doctrine annotations replaced by PHP attributes: `Austral\EntityFileBundle\Annotation\*` → `Austral\EntityFileBundle\Attribute\*` (`Cropper`, `Croppers`, `ImageSize`, `Path`, `UploadParameters`), and `EntityFileAnnotationInterface` → `Attribute\EntityFileAttributeInterface`.
- **BREAKING** `UploadParameters::$virtualnameField` renamed to `$virtualNameField`.
- **BREAKING** The integrations with optional bundles moved to `src/Bridge/<Bundle>/`:
  - `Listener\UploadFormListener` → `Bridge\Form\Listener\UploadFormListener`;
  - `Listener\ConfigurationCheckerListener` → `Bridge\Admin\Listener\ConfigurationCheckListener` (rewritten for admin-bundle 4, see below).

  Their service ids are now `Austral\EntityFileBundle\Bridge\Form\Listener\UploadFormListener` and `Austral\EntityFileBundle\Bridge\Admin\Listener\ConfigurationCheckListener` (see the services entry below).
- **BREAKING** `Bridge\Form\Listener\UploadFormListener` is rewritten for form-bundle 4 and is final. It listens to `austral.form.configure_after` (`configure()`, was `formAddAutoFields()` on `austral.event.form.add_auto_fields_after`), `austral.form.field.build` (`buildField()`, was `fieldConfiguration()` on `austral.event.form.field.configuration`), `austral.form.submit` (`validate()`) and `austral.form.save_before` (`uploads()`). Its constructor only receives `FileUploader` and `Mapping`. Each entry of a collection is handled with its own form and object: the listener no longer walks the collections.
- The upload fields are configured from the file mapping when the mapper is configured (`FormMapperFactory`), with the hidden fields (`<field>DeleteFile`, `cropperData`, `generateCropperByKey`) and the editor modal. The `File` and `Image` constraints are computed by `UploadField` from its options; the bridge adds `Length` and `SvgSecurity` and removes the `NotNull` / `NotBlank` of the field (the required file is checked on submit).
- **BREAKING** The bridge with the admin is written for admin-bundle 4: `ConfigurationCheckListener` listens to `austral.admin.configuration_check` (`austral.event.admin.configuration_checker` in 3.1) and adds a line by upload rule to the category "uploads" of the configuration page (`ConfigurationCheck`): `default_image`, `default_file`, then each file field of the entities, with its maximum size, accepted MIME types, size of the images and upload folder. A rule without maximum size or that accepts every MIME type is a warning.
- The bridge services (`config/bridge/form.yaml` and `bridge/admin.yaml`) are loaded when `AustralFormBundle` / `AustralAdminBundle` is registered in the kernel (`kernel.bundles`), instead of reading `config/bundles.php`.
- `Cropper::$picto` is optional (`?string`).
- **BREAKING** Services are defined explicitly (no autowiring, no autoconfiguration). Service ids named after a class (`Austral\EntityFileBundle\…`) are private: use the public `austral.entity_file.*` aliases to get a service from the container. Autowiring a class of the bundle in an application still works.
- **BREAKING** The aliases of the listeners are private (`austral.entity_file.bridge.form.upload.listener`; the admin listener has no alias), and the 3.1 aliases `austral.entity_file.doctrine.listener`, `austral.entity_file.entity_mapping.listener`, `austral.entity_file.entity_manager.listener`, `austral.entity_file.form.listener` and `austral.entity_file.configuration_checker.listener` are removed: listeners are called by the dispatchers, not fetched from the container.
- **BREAKING** `FileController` receives `ImageRender` and `FileDownloader` through its constructor: `setContainer()` and the `$container` property are removed. It is declared as a service with the `controller.service_arguments` tag, instead of being loaded from the `Controller/` folder.
- **BREAKING** `EntityMappingListener` receives the parameter bag (`ParameterBagInterface $parameterBag`) instead of the service container, to replace the `%parameter%` placeholders of the upload paths.
- **BREAKING** `DoctrineListener` is a Doctrine event listener (tag `doctrine.event_listener` on `preRemove`) and no longer implements `Doctrine\Common\EventSubscriber`. `preRemove()` receives a `Doctrine\ORM\Event\PreRemoveEventArgs` (it received `Doctrine\ORM\Event\LifecycleEventArgs`, removed in Doctrine ORM 3). The listener is registered on every connection (in 3.1, only on the `default` connection).
- **BREAKING** `CompressCommand` receives `Compression` and `Mapping` through its constructor, and the event dispatcher through `setEventDispatcher()`.
- **BREAKING** `MediaTwig` extends `AbstractExtension` and its service id is its class name (`twig.extension.media` is a private alias). The names of the filters do not change.
- **BREAKING** The setters of `EntityFileCropperTranslateMasterTrait` throw a `\LogicException` when the translation class does not implement `CropperInterface`, and when the entity has translations but none in its current language (the cropping data was lost without any error). Requires entity-translate-bundle with `EntityTranslateMasterTrait::getTranslateForWrite()`.
- **BREAKING** An entity with croppers is detected by `Austral\Contracts\File\CropperInterface` instead of the use of `EntityFileCropperTrait` (or `EntityTranslateMasterFileCropperTrait`): an entity that uses the trait must also implement the interface.
- The dependencies used by the code are declared in `composer.json` (contracts, Doctrine, Symfony components, Twig), and `ext-fileinfo` is required. `ext-exif` and the optional Austral bundles are listed in `suggest`.
- `FileController` no longer calls `header()` nor `exit` and no longer reads `$_SERVER`: the headers are set on the `Response`, and a public thumbnail answers 304 when `Response::isNotModified()` says so (ETag, or `Last-Modified` not later than `If-Modified-Since`; the dates were compared for equality).
- Public files: a missing entity, unknown field, empty field, or missing or empty file answers 404 (logged when a logger is available) instead of 500. The CORS headers are sent with a thumbnail, not with an error.
- Public download: `Content-Disposition` is built by `ResponseHeaderBag::makeDisposition()` (quoted file name, `filename*` in UTF-8, ASCII fallback); `Cache-Control` is `must-revalidate, private`.
- `ImageRender::initRender()`: a value of the URL (`id`, `fieldname`, `type`, `mode`, `value`, `extension`) that is not a single path segment (it contains `/`, `\`, `?`, `%`, `#` or a control character, or it is `.` or `..`) throws an `\InvalidArgumentException` (404 in `FileController`), and the resolved paths must stay in the folders of the field.
- Thumbnails: the width and the height must be between 1 and 4000 pixels (`ImageRender::MAX_DIMENSION`), for a public or a private field; another value throws an `\InvalidArgumentException` (404 in `FileController`).
- Thumbnails: the `?force` query parameter (regeneration) is honoured only when `kernel.debug` is true or for a user who has `private.access_role`; otherwise it is ignored.
- Public responses of `FileController` (thumbnails and downloads) send `X-Content-Type-Options: nosniff` and the same `Content-Security-Policy` as the private files (`FileController::CONTENT_SECURITY_POLICY`). The public originals served directly by the web server from `public/uploads` are not concerned.
- `FieldFileMapping::getObjectFilePath()` returns `null` when the value of the entity points outside of the folder of the field.
- For a private field, the Twig function and the filter `austral_entity_file_path` return `null`, and the absolute path is `null` (`file.path.absolute` of `austral_entity_file_parameters`, `path.absolute` of `form.vars.austral.widget.file`).
- **BREAKING** The Twig functions `austral_entity_file.<name>` are renamed `austral_entity_file_<name>`, like the filters (`exist`, `size`, `mime_type`, `is_image`, `image_size`, `path`, `image_ratio`, `parameters`): Twig reads the dot as an attribute of a variable, so they could not be called. `image()` and `download()` do not change.
- The URL of an image (`image()`, `Generator::image()`) has a parameter `v` that changes when the file is replaced or cropped again: the browsers, which keep a public thumbnail for one year, showed the old image when the new file had the same name. The path and `download()` do not change.
- **BREAKING** A file field of the translation of an entity has its own URLs and thumbnails by language: the segment `{id}` of the routes is `<id>@<language>` (`….../42@fr/image/…`), the language of the translation shown. The URLs without language still answer. The fields of the entity itself, and the entities that are not translated, do not change.
- **BREAKING** `FileUploader::copyFilename()`, `copyFile()`, `deleteFileByFieldname()` and `deleteThumbnails()`, and the methods of `FieldFileMapping` that receive an object, accept an `EntityInterface` (an entity or one of its translations) instead of a `FileInterface`: a class that overrides one of them must use the new signature. `ImageRender::getObject()` has an optional third argument, the name of the field.
- `FieldFileMapping::isTranslated()`: whether the field belongs to the translation of the entity. `File\Link\ObjectIdentifier` writes and reads the segment `{id}`.
- The PHP extensions `dom`, `gd` and `libxml` are required; `symfony/html-sanitizer` is no longer a dependency.
- `FileDownloader::init()` resets the entity, the field mapping and the file of the previous call.

### Fixed

- The errors of a file (too large, format, required) are sentences, in French and in English: their translations were in the domain `austral`, a constraint reads the domain `validators`, and a required file displayed `required`. `FileUploader` receives the translator (last argument, optional).
- Cropping an image failed with a `TypeError` when a measure of cropper.js was not a whole number of pixels. The measures are rounded after the zoom and kept inside the image; nothing is cropped when they cannot be used.
- `SvgSecurity` refused almost every SVG file (an element closed by `/>`, an XML header, an `ellipse`…). The file is now parsed as XML: a normal file is accepted, a file that contains code is refused (script, event handler, `javascript:` link, HTML element, `@import`, entity declared in the DOCTYPE…). A file that is not valid XML is refused with `unreadableMessage`.
- Thumbnails: the mode `o` of `image()` crops the image to the size asked. It gave the same result as `i`.
- Thumbnails: a WebP image is resized like a JPEG or a PNG; it was sent in its original size. An animated WebP, which GD cannot read, is kept as it is: it can be uploaded (it failed with an exception), and it is neither resized, cropped nor compressed.
- Translated entities with a file by language:
  - removing a translation deleted the file of the current language of the entity, not its own; it deletes only its own files, and never the ones of the entity;
  - removing the entity deletes the files of all its translations, not only of the current one;
  - duplicating the entity or a translation (a language added in the admin) failed with a `TypeError` when the translation did not implement `FileInterface`; each copy has its own file in each language;
  - an image of a language could be shown for another one: the URL and the thumbnail were the same.
  - `FileUploader::uploadFile()` throws a `\LogicException` before moving the file when the entity has no translation in its current language: the name of the file was lost.
- The messages `uploads.<rule>.errors.maxSize` and `errors.mimeTypes` of the configuration were never used.
- Thumbnail with one dimension (`…/160x/…` or `…/x300/…`): `FileController::thumbnail()` failed with a `TypeError` (the empty segment of the route is a string, not `?int`). `$width` and `$height` are now the segments of the URL (`string`, empty or `0` when not given); a segment that is not a number gives a 404.
- `EntityFileCropperTranslateMasterTrait` (`Bridge\EntityTranslate`): `setCropperData()` and `setGenerateCropperByKey()` returned `self` while `Austral\Contracts\File\CropperInterface` declares `static`: a translated entity using the trait and implementing `CropperInterface` failed to load ("Declaration … must be compatible"); they return `static`
- Configuration check of the uploads: the label of a field (`Entity · field`) is shown as it is (`ConfigurationCheck::$translateLabel` false), it was given to the translator.
- The getters of `EntityFileCropperTranslateMasterTrait` no longer fail when the entity has no current translation: they return an empty array, and reading never creates a translation.
- `Compression` no longer builds the compression command by concatenation: the paths and the options are escaped by Symfony Process.
- `FileUploader::validateRequiredFiles()` no longer throws when a required file field is not in the form (a field that is not visible for the user).
- In a collection, each entry describes its own uploaded file (in 3.x, the information came from the object of the mapper).
- An image size limit given for one dimension only no longer adds a limit of `0` to the other ones.
- The configuration is merged with `ConfigurationMerger` instead of `array_replace_recursive()` and `array_merge_recursive()`: a list (`mimeTypes`, `croppers`) given by the application replaces the default list (in 3.x, it only replaced its first items: `[image/webp]` gave `[image/webp, image/jpeg, image/png…]`), and two bundles that declare the same upload no longer turn its values into lists.
- The configuration checker of the admin showed the rules of `default_image` for `default_file`.
- `FileUploader`: the keys of `generateCropperByKey` sent by a form are limited to the croppers of the field, and `copyFile()`, `deleteFileByFieldname()` and `deleteThumbnails()` never copy nor delete a file outside of the folders of the field.
- The link generator (`austral.entity_file.link.generator`) read a `%locale%` parameter that a Symfony application does not define: the container could not be compiled (« You have requested a non-existent parameter "locale" »). It reads `%kernel.default_locale%` (`framework.default_locale`).

### Removed

- **BREAKING** The keys `uploads.<rule>.croppers` and `uploads.<rule>.size.min` of the configuration, without effect: use the attribute `#[Croppers]` on the field.
- **BREAKING** The option `--force` (`-f`) of `austral:file:compress`, without effect, and `UploadsConfiguration::getCropper()`, never called.

- The skeleton `Resources/config/squelette/austral_entity_file.yaml`: it no longer matched the configuration (`uploads.default.image` and `cropper` are refused by Symfony). The [Austral recipe](https://github.com/austral-project/recipes) creates `config/packages/austral_entity_file.yaml` and `config/routes/austral_entity_file.yaml`.

- **BREAKING** `Austral\EntityFileBundle\Entity\Interfaces\FileInterface` and `CropperInterface`: use `Austral\Contracts\File\FileInterface` and `Austral\Contracts\File\CropperInterface` (austral/contracts), without alias.

- **BREAKING** `DoctrineListener::getSubscribedEvents()`, `getEventAdapter()` and `getNamespace()`: the listener is registered by its tag.

- **BREAKING** `Austral\EntityTranslateBundle\Entity\Traits\EntityTranslateMasterFileCropperTrait` no longer exists in entity-translate-bundle: it is replaced by `Austral\EntityFileBundle\Bridge\EntityTranslate\Entity\Traits\EntityFileCropperTranslateMasterTrait`.

## [3.1.0] - 2022-09-17

- Changed the Entities Interfaces used
- Fix to upload files if multi objects
- Picture loses rotate information when compress webp format after uploads

## [3.0.0] - 2021-02-10

- Created new repository and new branch in to Github
- Changed the project License to the MIT
- Writing and publish documentation
- Add to Packagist Service for installation with composer

## 2.x and 1.x

These versions were not open source and have no public documentation.

[Unreleased]: https://github.com/austral-project/entity-file-bundle/compare/v3.1.2...4.x
[3.1.0]: https://github.com/austral-project/entity-file-bundle/compare/v3.0.0...v3.1.0
[3.0.0]: https://github.com/austral-project/entity-file-bundle/releases/tag/v3.0.0
