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
        desktop:    { name: desktop, picto: austral-picto-monitor, ratio: '16/9' }
    image_size:                     # merged with the default sizes (default: 100 to 10000 pixels)
        default:
            width:  { min: 100, max: 10000 }
            height: { min: 100, max: 10000 }
    uploads:                        # merged with the default rules: default_image, default_file (100M)
        default_image:
            size:       { max: '5M' }
            mimeTypes:  [ 'image/jpeg', 'image/png', 'image/webp' ]
```

The configuration of the application is merged with the default values, then with the values declared by the
bundles (the avatar of security-bundle, for example): a list (`mimeTypes`, `croppers`) replaces the list it
overrides, and a value that is not set keeps the default one.

```yaml
# config/routes/austral_entity_file.yaml: thumbnails and downloads
austral_entity_file:
    resource: '@AustralEntityFileBundle/Resources/config/routes.yaml'
```

With the [Austral recipes](https://github.com/austral-project/recipes), Flex creates both files.

## Usage

<!-- Minimal, concrete example. -->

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
only when `kernel.debug` is true or for a user who has `private.access_role`; otherwise it is ignored.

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

For a private field, the Twig function `austral_entity_file.path` (and the filter `austral_entity_file_path`) returns
`null`, and `file.path.absolute` of `austral_entity_file.parameters` is `null`. The URLs (`austral_entity_file.image_url`,
`austral_entity_file.download_url`) point to the routes of the controller.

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
