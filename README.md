# Austral Entity File

[![Version](https://img.shields.io/packagist/v/austral/entity-file-bundle?label=version)](https://packagist.org/packages/austral/entity-file-bundle)
[![CI](https://github.com/austral-project/entity-file-bundle/actions/workflows/ci.yml/badge.svg?branch=4.x)](https://github.com/austral-project/entity-file-bundle/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/austral/entity-file-bundle/php?version=4.x-dev)](https://packagist.org/packages/austral/entity-file-bundle)
[![Symfony](https://img.shields.io/badge/symfony-7.4-black)](https://symfony.com/releases/7.4)
[![License](https://img.shields.io/github/license/austral-project/entity-file-bundle)](LICENSE)

File uploads, thumbnails and download for entity to Symfony. Compress file with squoosh-cli

> This bundle is part of [Austral](https://github.com/austral-project), a modular back office and CMS for Symfony.

## Requirements

- PHP 8.4 or higher
- Symfony 7.4

## Installation

```bash
composer require austral/entity-file-bundle
```

If you do not use Symfony Flex, register the bundle in `config/bundles.php`:

```php
return [
    // ...
    Austral\EntityFileBundle\AustralEntityFileBundle::class => ['all' => true],
];
```

## Configuration

```yaml
# config/packages/austral_entity_file.yaml
austral_entity_file:
    compression:
        command: ''                 # command that compresses the uploaded images; none when not set
        options:
            webp:       { quality: 70 }
    cropper:                        # merged with the default croppers: desktop, tablet, mobile
        desktop:    { name: desktop, picto: austral-picto/monitor, ratio: '16/9' }    # name translated: cropper.desktop.name (domain austral)
    image_size:                     # merged with the default sizes (default: 100 to 10000 pixels)
        default:
            width:  { min: 100, max: 10000 }
            height: { min: 100, max: 10000 }
    uploads:                        # merged with the default rules: default_image, default_file (100M)
        default_image:
            size:       { max: '5M' }
            mimeTypes:  [ 'image/jpeg', 'image/png', 'image/webp' ]
    max_pixels:     40000000        # pictures above it (width x height, from the header) are never decoded
    remote_import:                  # import of a picture from an HTTPS address (RemoteFileImporter)
        max_size:   '10M'           # at most 50M; the sizeMax of the field can lower it
        timeout:    10              # seconds, at most 60; the whole download is bounded to 3 times it
```

`max_pixels` protects the server from the pictures of huge dimensions in a small file ("pixel flood"): GD does not
respect `memory_limit`. The dimensions are read from the header of the file, without decoding it. Above the limit, an
upload of an Austral form shows the error `file.errors.tooManyPixels` (domain `validators`) on the field,
`FileUploader::uploadFile()` throws a `TooManyPixelsException` before moving the file, an import is refused, and
`Image::open()` (thumbnails, croppings) refuses the picture: its thumbnail answers 404.

The configuration of the application is merged with the default values, then with the values declared by the
bundles (the avatar of security-bundle, for example): a list (`mimeTypes`) replaces the list it
overrides, and a value that is not set keeps the default one.

```yaml
# config/routes/austral_entity_file.yaml: thumbnails and downloads
austral_entity_file:
    resource: '@AustralEntityFileBundle/config/routes.yaml'
```

With the [Austral recipes](https://github.com/austral-project/recipes), Flex creates both files.

## Usage

An entity with files implements `FileInterface`, uses `EntityFileTrait` and has an attribute of the bundle on each file
field. The column holds the name of the file, never its path:

```php
// src/Entity/Photo.php
namespace App\Entity;

use App\Repository\PhotoRepository;
use Austral\Contracts\File\FileInterface;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityFileBundle\Attribute as AustralFile;
use Austral\EntityFileBundle\Entity\Traits\EntityFileTrait;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;

#[ORM\Table(name: 'app_photo')]
#[ORM\Entity(repositoryClass: PhotoRepository::class)]
class Photo extends Entity implements FileInterface
{
  use EntityFileTrait;

  #[ORM\Id]
  #[ORM\Column(name: 'id', type: 'string', length: 40)]
  protected string $id;

  #[AustralFile\UploadParameters(configName: 'default_image')]
  #[ORM\Column(name: 'image', type: 'string', length: 255, nullable: true)]
  protected ?string $image = null;

  public function __construct()
  {
    parent::__construct();
    $this->id = Uuid::uuid4()->toString();
  }

  public function getImage(): ?string
  {
    return $this->image;
  }

  public function setImage(?string $image): self
  {
    $this->image = $image;

    return $this;
  }
}
```

In an Austral form ([austral/form-bundle](https://github.com/austral-project/form-bundle)), the field takes its maximum
size and its accepted types from the rule `default_image`:

```php
use Austral\FormBundle\Field\UploadField;

$formMapper->add(UploadField::create('image'));
```

In a template, `image()` gives the address of a thumbnail, created at the first visit, and `download()` the address of
the original file:

```twig
{% if photo|austral_entity_file_exist('image') %}
  <img src="{{ image(photo, 'image', 'original', 'resize', 400) }}" alt="">
  <a href="{{ download(photo, 'image') }}">Download</a>
{% endif %}
```

PHP must be able to write in `public/uploads`, `public/thumbnail` and `storage` (private files). With Docker, keep
`public/uploads` and `storage` in a volume.

## Administration

When [austral/admin-bundle](https://github.com/austral-project/admin-bundle) 4 is installed, the configuration page of the admin
(`/austral-admin/status-configuration`) shows the category "Uploads": one card for each rule (`default_image`, `default_file`), then
one card for each file field of the entities, with its maximum size, accepted MIME types, size of the images and upload folder. A rule without
maximum size or that accepts every MIME type is a warning: set `size.max` and `mimeTypes` in `austral_entity_file.uploads`.

## Name and alternative text of a file

In an Austral form (form-bundle 4), the button "Edit" of an upload field opens the modal of the editor of the file
(`popup-editor-<field>`). entity-file adds to it an input for the name of the file shown to the visitor
(`virtualNameField`) and, for a picture (every accepted MIME type is an image), an input for its alternative text
(`altField`). Both are properties of the entity, read and written like any other field:

```php
use Austral\EntityFileBundle\Attribute as AustralFile;

#[AustralFile\UploadParameters(configName: 'default_image', virtualNameField: 'imageReelname', altField: 'imageAlt')]
protected ?string $image = null;

protected ?string $imageReelname = null;   // with its getter and setter

protected ?string $imageAlt = null;        // with its getter and setter
```

The labels are translated by entity-file (`fields.reelname.entitled`, `fields.alt.entitled`, domain `austral`). An
input already declared by the Admin class (same field name) is kept as it is, and a modal `popup-editor-<field>` already
added by the Admin class, in any node of the layout, receives the inputs it does not have. The modal is added for a
required file too when it has one of these inputs. With design-bundle, these inputs are shown in the modal of the
upload field, under the informations of the file.

## Signed thumbnails

A visitor cannot create a thumbnail of the size he wants. `image()` and `Generator::image()` sign the path of the
address (parameter `sig`, HMAC-SHA256 with `kernel.secret`), and `FileController` renders a new thumbnail only for a
valid signature. Without it, a thumbnail already on the disk is still sent, another one answers 404. The host and the
other parameters (`v`) are not signed. The address of a download is not signed: it creates no file.

- Never build or change the address of a thumbnail by hand (size, type, mode, in JavaScript either): call `image()` for
  each size. A project that has to change an address signs it again with
  `Austral\EntityFileBundle\File\Link\ThumbnailSigner::sign()`.
- `kernel.secret` (`APP_SECRET`) must be set, with the same value on every server of the site: without it, `image()`
  throws an exception and no new thumbnail is rendered. After a change, clear the
  application cache and the HTTP cache: the addresses they hold have the former signature.

> **Warning:** never give to `image()` a type, a mode or a size read from the request (`app.request.query.get('width')`)
> without checking it against a closed list: the site would sign any size asked by a visitor.

## Replaced and deleted files

A flush that fails or is rolled back does not leave the database pointing to a deleted file. When a file is replaced
(upload, import) or deleted by the form, the field changes at once, but the former file, its WebP copy, its croppings
and its thumbnails are deleted only after the flush that saves the new value. The files of a removed entity are deleted
after the flush that removes it. A file used by another translation of the entity is kept.

A new file whose value is never saved (the flush fails, or the entity is never flushed) is removed with its WebP copy and
its croppings at the end of the request or of the command (`kernel.terminate`, `console.terminate`), or between two
messages of a worker (`kernel.reset`): flush the entity before the end of the request or of the command. The files
waiting for a flush are kept by `PendingFileRegistry`; `DoctrineListener` calls it on `onFlush` and `postFlush`.

A flush made inside a transaction (`wrapInTransaction()`, `beginTransaction()`, the `doctrine_transaction` middleware of
Messenger) is not a save yet: nothing is deleted after it. At the end of the request, of the command or of the message,
the row is read again in the database, outside of any transaction (on the primary of a primary/replica connection; the
identifier converted by its Doctrine type, an `Uuid` too; the root table of a `JOINED` inheritance for a removed entity):

- the former file is deleted only when the database no longer points to it;
- the new file is removed only when the database does not point to it (transaction rolled back);
- the files of a removed entity are deleted only when its row no longer exists.

A value saved inside a transaction and replaced again in the same request keeps its file until the new value is saved.

When the row cannot be read (transaction still open at that moment, connection lost, identifier that is an
association), nothing is deleted and a warning is logged: a file may be left without owner, the database does not point
to a deleted file.

With `messenger:consume --no-reset`, the services are not reset between two messages: the files waiting for a check stay
in memory until the worker stops (no data is lost, the former files are deleted later, the new files never saved are
removed later).

## Import of a file from an address

`RemoteFileImporter` (public alias `austral.entity_file.remote_file_importer`) downloads a file (a picture, a PDF, a
document…) from a public HTTPS address and stores it in a file field, by the same path as a file sent by the administration (`FileUploader::uploadFile()`:
cleaned name, folder of the field, processing of the picture, deletion of the former file and of its thumbnails after the
flush). It is meant for commands, migrations and AI tools. The entity is not saved: persist and flush it yourself; the
imported file is removed at the end of the request or of the command if the entity is never saved.

```php
use Austral\EntityFileBundle\Exception\RemoteFileImportException;
use Austral\EntityFileBundle\File\Import\RemoteFileImporter;

public function __construct(
  private RemoteFileImporter $remoteFileImporter,
  private EntityManagerInterface $entityManager,
  private TranslatorInterface $translator,
) {
}

public function importImage(Page $page, string $url, string $alt): ?string
{
  try
  {
    // with an altField, the alternative text is required for a picture, optional for another file, and written in it
    $this->remoteFileImporter->import($page, 'image', $url, $alt);
    $this->entityManager->flush();

    return null;
  }
  catch (RemoteFileImportException $exception)
  {
    return $exception->trans($this->translator);   // key of the domain "austral" and its parameters
  }
}
```

What is refused, with a `RemoteFileImportException` whose key (`file.import.errors.*`, domain `austral`, translated in
en and fr) can be shown to the user or to an AI client, never an internal detail (resolved address, trace):

- an address that is not HTTPS on the port 443, or that holds a user name or a password;
- a name that cannot be resolved, or a private, local or reserved network (loopback, RFC 1918, link-local and cloud
  metadata, IPv6 local…), checked after the DNS resolution by Symfony's `NoPrivateNetworkHttpClient`, on the first
  address and on every redirection; at most 3 redirections, each one in HTTPS on the port 443;
- a download longer than 3 times `remote_import.timeout` (one deadline for the whole download, redirections included;
  the DNS resolution made by `NoPrivateNetworkHttpClient` before each request is not part of it, it cannot be bounded);
- a file larger than `remote_import.max_size` (default `10M`) or than the `sizeMax` of the field: refused as soon as the
  announced size (`Content-Length`) is too large, and the download is stopped as soon as it goes above;
- a type that the field does not accept (see "Accepted types" below), read from the content (never from the extension
  or the `Content-Type`);
- a type always refused, even by a field that accepts every type (`*/*`) or that declares no type: web pages (HTML,
  XHTML), SVG, XML (every `+xml` type too), JavaScript, PHP and scripts (shell, Python, Perl, Ruby…, `text/x-script*`),
  the types of a web server (`application/x-httpd-*`), programs and binaries (ELF, PE, Mach-O, Java, Android, MSI)
  and the messages (`message/*`: e-mails, MHTML) (`RemoteFileImporter::REFUSED_MIME_TYPES` and
  `REFUSED_MIME_TYPE_PATTERNS`, key `file.import.errors.refusedType`);
- a type whose extension is refused: the extension that the stored file would get (the first one of the type read)
  is in `RemoteFileImporter::REFUSED_EXTENSIONS` (html, htm, shtml, xht, xhtml, svg, svgz, xml, xsl, js, mjs, cjs, php,
  php3 to php8, phtml, phar, swf, wasm, hta, htc, eml, mht, mhtml, exe, dll, bat, cmd, vbs, ps1, asp, aspx, jsp, jar,
  appcache, sh, py, pl, cgi);
- a polyglot: a file that is not a picture and starts with a script, a web page, XML or the signature of a program
  (`<?php`, `<html`, `#!`, ELF, `MZ`, Mach-O, Flash, WebAssembly…), or holds one of these markers (case insensitive):
  `<?php`, `<?=`, `<script`, `<html`, `<!doctype html`, `<iframe`, `<svg`, `<body`, `<img`, `<object`, `<embed`, `<meta`,
  `<base`, `<form`, `<style`, `<a `, `<!--`, `javascript:`, `<hta:`. The markers are searched in the first 1024 bytes
  (plus 32, so that a marker across the limit is found), and in the whole file for a text (`text/plain`, `text/csv`, at
  most 10 MB). A legitimate text or CSV that speaks of HTML (`<a `, `<!--`…) is refused too: a compromise accepted for
  the security. This check is only a second line of defense: see "Serving the uploaded files";
- a picture above `max_pixels` (dimensions read from the header, never decoded), or that cannot be read or processed:
  no file is left in the folder of the field;
- a picture without alternative text when the field declares an `altField` (refused before the download when the field
  accepts pictures only, after it otherwise), or an alternative text longer than 255 characters (control characters and
  format characters such as bidirectional controls and zero width spaces are removed, spaces collapsed), a field that
  is not a file field;
- a translated field when the entity has no translation in its current language (checked before the download).

### Accepted types

The type is read from the content of the file (fileinfo, through `symfony/mime`, as the `File` constraint of the
administration), and matched with the `mimeTypes` of the field as the administration does: the same type, `type/*` for
every subtype (`application/*`), and `*/*` for every type. The types of the field are read in lowercase, `image/jpg` as
`image/jpeg`. The types always refused stay refused.

- Pictures: JPEG, PNG, WebP or GIF only (`RemoteFileImporter::ACCEPTED_MIME_TYPES`), whatever the field accepts (SVG,
  AVIF, BMP… are refused). Their dimensions are checked (`max_pixels`), their alternative text is required when the
  field declares an `altField`, and they are processed as a picture sent by the administration (WebP copy).
- Other files: accepted when the field accepts their type, stored as they are (no processing, no WebP copy). Their
  alternative text is optional: when it is given, it is cleaned with the same rules and written in the `altField`;
  when it is missing, nothing is written.
- A field without `mimeTypes` accepts a safe list (`RemoteFileImporter::DEFAULT_MIME_TYPES`): the pictures above, PDF,
  LibreOffice documents (odt, ods, odp), Microsoft Office documents (docx, xlsx, pptx, doc, xls, ppt), plain text, CSV,
  RTF and ZIP. A ZIP archive is stored as it is, never extracted: its content is not checked.

The extension of the stored file comes from the type read (`UploadedFile::guessExtension()`), never from the address:
a PDF at `https://…/report.png` is stored as `report__UNIQID__….pdf`. A type without known extension is refused. The
size is limited as for a picture: `remote_import.max_size`, lowered by the `sizeMax` of the field.

`acceptedMimeTypes(FieldFileMapping)` gives the types that a field accepts by import (patterns included),
`isAccepted(string $mimeType, array $acceptedMimeTypes)` and `isRefused(string $mimeType)` apply the rules above.

### Serving the uploaded files

The real protection against a file opened as a page is the way the files are served. `FileController` already sends the
thumbnails, the downloads (`attachment`) and the private files with `X-Content-Type-Options: nosniff` and a restrictive
`Content-Security-Policy` (see "Responses"). The public originals of `public/uploads/` are sent by the web server
itself: give them the same headers, send every file that is not a picture as an attachment, and never run PHP there.

nginx (the `^~` keeps the PHP location of the application from matching a path of `/uploads/`):

```nginx
location ^~ /uploads/ {
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;

    # never run PHP in the uploads
    location ~* \.(php[0-9]?|phtml|phar|phps)$ {
        deny all;
    }

    # every file that is not a picture is downloaded (add_header is not inherited: repeat the headers)
    location ~* \.(?!(jpe?g|png|gif|webp)$)[^./]+$ {
        add_header X-Content-Type-Options nosniff always;
        add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
        add_header Content-Disposition attachment always;
    }
}
```

Apache (`mod_headers`), in the virtual host:

```apache
<Directory "/var/www/html/public/uploads">
    # never run PHP in the uploads (php_admin_flag only with mod_php; the FilesMatch with PHP-FPM too)
    <IfModule mod_php.c>
        php_admin_flag engine off
    </IfModule>
    <FilesMatch "(?i)\.(php[0-9]?|phtml|phar|phps)$">
        Require all denied
    </FilesMatch>

    Header always set X-Content-Type-Options "nosniff"
    Header always set Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox"

    # every file that is not a picture is downloaded
    <FilesMatch "(?i)\.(?!(jpe?g|png|gif|webp)$)[^.]+$">
        Header always set Content-Disposition "attachment"
    </FilesMatch>
</Directory>
```

The download uses its own HTTP client, never the `http_client` of the application, with a short timeout
(`remote_import.timeout`, default 10 seconds: idle timeout of each request, and the whole download is bounded to 3
times it). The temporary file is always deleted. A refusal is logged (`notice`, with its key and the host, never the
path or the query of the address) when a `logger` service exists.

The import always connects directly to the address, never through a proxy (`HTTPS_PROXY` and the other proxy variables
of the environment are ignored): a proxy would resolve the names itself and bypass the check of the private networks.

## Private files

By default, the files are public: they are stored in `public/uploads` and `public/thumbnail`, and anyone with the URL can read them.
A field with the `private` visibility stores its files outside of the public folder. They are sent by `FileController`, on the same
routes (`austral_entity_file_thumbnail`, `austral_entity_file_download`), only after a vote on `AUSTRAL_FILE_ACCESS`.

### Configuration

```yaml
# config/packages/austral_entity_file.yaml
austral_entity_file:
    uploads:
        invoice:
            size:       { max: '10M' }
            mimeTypes:  [ application/pdf ]
            visibility: private             # public (default) or private
    private:
        path:           '%kernel.project_dir%/storage'  # outside of public/ and of var/
        access_role:    ROLE_ADMIN_ACCESS                # role granted by the default voter; ~ to rely only on your voters
        x_accel_redirect:
            enabled:    false                            # true in production behind nginx
            prefix:     /protected-uploads               # internal nginx location whose alias is private.path
```

The visibility can also be set on the field. It wins over the rule:

```php
use Austral\EntityFileBundle\Attribute as AustralFile;

#[AustralFile\UploadParameters(configName: 'default_file', visibility: 'private')]
protected ?string $document = null;
```

Without `visibility`, a field is public. The default rules (`default_image`, `default_file`) are public.

The values are available as parameters: `austral_entity_file.private.path`, `austral_entity_file.private.access_role`,
`austral_entity_file.private.x_accel_redirect.enabled` and `austral_entity_file.private.x_accel_redirect.prefix`.

The private folder has the same tree as the public folder:

```
storage/
├── uploads/<entity>/<field>/…      # originals and croppings (__CROP__)
└── thumbnail/<entity>/<id>/<field>/…  # thumbnails
```

The container compilation fails when `private.path` is inside the public folder of the project. The entity mapping
throws a `\LogicException` when a folder of a private field (default folder or `#[Path]` attribute) is inside the public
folder or cannot be resolved.

### Access control

The default voter, `PrivateFileVoter`, votes only on the attribute `AUSTRAL_FILE_ACCESS` with a `PrivateFile` subject.
It grants the access to an authenticated user who has `private.access_role` (role hierarchy applied). Otherwise, it
abstains: it never denies. With an empty `access_role`, it always abstains.

With the affirmative strategy of Symfony, the access is denied when no voter grants it. To give access to other users,
add your own voter on `AUSTRAL_FILE_ACCESS`:

```php
use App\Entity\Invoice;
use Austral\EntityFileBundle\Security\PrivateFile;
use Austral\EntityFileBundle\Security\PrivateFileVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class InvoiceFileVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return PrivateFileVoter::ATTRIBUTE === $attribute
            && $subject instanceof PrivateFile
            && $subject->object instanceof Invoice;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return $subject->object->getCustomer() === $token->getUser();
    }
}
```

`PrivateFile` holds the entity (`object`), the field (`fieldname`), its mapping (`fieldFileMapping`) and, for a
thumbnail, the `type`, `mode`, `width` and `height` asked. They are `null` for a download (`isDownload()`).

Without SecurityBundle (no `security.authorization_checker` service), every private file is refused.

### Owners of a file

The entity of a `PrivateFile` is not always the object that shows the file: the file of a block of content belongs to
the value of the block, and the block is shown on a page. A voter that decides the access from the object that shows
the file (the protection of the URL of a page, with seo-bundle) asks it with the event
`Austral\EntityFileBundle\Event\FileOwnerEvent` (`austral.entity_file.file_owner`, `FileOwnerEvent::NAME`).
entity-file-bundle does not dispatch it.

| Method | Effect |
|--------|--------|
| `getPrivateFile()` | The file asked: its entity, its field and its mapping |
| `addOwner(object $owner, bool $public = false)` | Adds an object that holds the file; an object already given is kept once |
| `getOwners()` | The owners, in the order they were given |
| `isPublicOwner(object $owner)` | Whether the owner was given as public; an owner given once as public stays public |

A file used by several objects has several owners. Give an owner as public (`$public = true`) when its files are open
to everyone, for example an object shown on several pages. With seo-bundle, a public owner without URL opens the file
to everyone, and an owner with a URL always follows the rules of its URL.

A listener of the application:

```php
use App\Entity\Attachment;
use Austral\EntityFileBundle\Event\FileOwnerEvent;

final class AttachmentFileOwnerListener
{
    public function __invoke(FileOwnerEvent $event): void
    {
        $object = $event->getPrivateFile()->object;
        if ($object instanceof Attachment && null !== $object->getArticle()) {
            $event->addOwner($object->getArticle());
        }
    }
}
```

```yaml
# config/services.yaml
services:
    App\Listener\AttachmentFileOwnerListener:
        tags:
            - { name: kernel.event_listener, event: austral.entity_file.file_owner }
```

### Firewall

A firewall must cover the routes `/thumbnail` and `/download`. Without it, a refused access is a 500 instead of the
login page (anonymous user) or a 403 (authenticated user). The firewall must share the security context of the admin
(or of the firewall where your users log in): otherwise the user is not authenticated on these routes.

With the admin on its own firewall, let a `main` firewall cover the rest of the site (`/thumbnail` and `/download`
included), and give both firewalls the same `context`. Without a shared context, an admin who is logged in is seen as
anonymous on `/thumbnail` and `/download`, and is sent to the login page.

```yaml
# config/packages/security.yaml
security:
    firewalls:
        austral_admin:
            pattern:    ^%austral_admin.path%
            context:    austral         # same context: the user of one firewall is known by the other
            # ...
        main:
            pattern:    ^/              # covers /thumbnail and /download
            context:    austral
            lazy:       true
            # ...
```

### Responses

| | Public field | Private field |
|---|---|---|
| `Cache-Control` | thumbnail: `public, max-age=31536000, must-revalidate`; download: `must-revalidate, private` | `private, no-cache` |
| CORS (`Access-Control-Allow-Origin: *`) | thumbnail only | never |
| `X-Content-Type-Options: nosniff` | yes | yes |
| `Content-Security-Policy` | `default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox` | same |

These headers are set by `FileController` (`FileController::CONTENT_SECURITY_POLICY`). The public originals served
directly by the web server from `public/uploads` do not go through the controller and do not get them.

A private thumbnail is sent `inline`, a private download as `attachment`. For a public field, a missing entity, empty
field or missing file is a 404 (logged), never a 500. For a private field, the same cases answer like a refused access
(login page or 403), so that the response does not tell which ids exist; a user who has `private.access_role` gets the
404. Without SecurityBundle (no authorization checker), they answer 403. The paths of the files never appear in the responses, except in the `X-Accel-Redirect`
header read by nginx. The access is voted before a cached thumbnail is read.

The width and the height of a thumbnail must be between 1 and 4000 pixels (`ImageRender::MAX_DIMENSION`), for a public
or a private field; another value answers 404. The `?force` query parameter (regenerate the thumbnail) is honoured
only for a [signed address](#signed-thumbnails), when `kernel.debug` is true or for a user who has
`private.access_role`; otherwise it is ignored.

### nginx

With `x_accel_redirect.enabled: true`, PHP sends an empty response with `X-Accel-Redirect: <prefix>/<path relative to
private.path>`, and nginx sends the file. Add an internal location whose alias is the private folder:

```nginx
location /protected-uploads/ {
    internal;
    alias /var/www/html/storage/;
    add_header X-Content-Type-Options nosniff always;
    add_header Cache-Control "private, no-cache" always;
    add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
}
```

Enable `x_accel_redirect` only once this location exists. Without it, PHP sends the file (`BinaryFileResponse`). A file
outside of `private.path` (a `#[Path]` attribute) is always sent by PHP.

### Docker

Keep `storage/` in a volume, like `public/uploads/`, so the private files survive a new container.

### Changing the visibility of a field

The files are not moved when the configuration changes. A private field whose files are still in the public folder
answers 404 (with an error in the log). Move the files (originals, croppings, thumbnails) to the storage expected by the
current configuration:

```bash
php bin/console austral:entity-file:visibility --dry-run         # list the files to move
php bin/console austral:entity-file:visibility                   # every file field
php bin/console austral:entity-file:visibility "App\Entity\Invoice"
php bin/console austral:entity-file:visibility invoice document  # entity (class or slugger), field
```

A file already present in the target storage is kept, and the command fails: compare the files and move them by hand.
A field with a `#[Path]` attribute is not moved.

### Templates

For a private field, the Twig function and the filter `austral_entity_file_path` return
`null`, and `file.path.absolute` of `austral_entity_file_parameters` is `null`. The URLs (`image()`,
`download()`) point to the routes of the controller.

### Administration

The configuration page of the admin shows the visibility of each rule and field, and a card "Private storage". When at
least one field is private, it warns when the private folder does not exist or is not writable, when no `access_role`
is set, and when `x_accel_redirect` is disabled outside of the `dev` and `test` environments.

## Documentation

The full documentation is available at https://austral.dev.

## Versions

| Bundle | Symfony | PHP | Branch |
|--------|---------|-----|---------|
| 4.x    | 7.4     | ≥ 8.4 | `4.x` |
| 3.1    | 5.4 / 6.4 | ≥ 8.0 | `3.1` (maintenance) |

See the [CHANGELOG](CHANGELOG.md) and, to upgrade from 3.1, [UPGRADE-4.0](UPGRADE-4.0.md).

## Contributing

Contributions are welcome: see the [contributing guide](https://github.com/austral-project/.github/blob/master/CONTRIBUTING.md). To report a security issue, follow the [security policy](https://github.com/austral-project/.github/blob/master/SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).

## Credits

Created by [Matthieu Beurel](https://www.mbeurel.com). Sponsored by [Yipikai Studio](https://yipikai.studio).

Austral V4 is designed and maintained by Matthieu Beurel. Parts of the code, tests and documentation were written with the assistance of Claude (Anthropic); every change is reviewed by the maintainer.
