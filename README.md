# Metadata for Nextcloud

Shows the metadata that is stored inside your files: tags, ratings, labels, people, titles, authors and more. It works with
photos, videos, documents and any other file that has a sidecar. The app only reads your files and never changes them.

| In the file | In Nextcloud |
| --- | --- |
| Tags of the top level, e.g. `Holidays` | Nextcloud tags, for Files and other apps. Also shown in this app |
| Nested tags, e.g. `Places/Cologne` | Shown as a tree in this app |
| Rating, color label, pick label | Sections in this app. Files with 5 stars can become favorites |
| Named faces | People section in this app, and optionally in the Photos app |
| Title, description, author, copyright, date | Shown for every file, and available to other clients over WebDAV |

### Where the metadata comes from

| Files | Source |
| --- | --- |
| JPEG | XMP in the file, as written by [digiKam](https://www.digikam.org), Lightroom and others |
| Any other file | A sidecar named like the file, e.g. `song.mp3.xmp`. If there is one, only the sidecar counts |
| Other images (RAW, PNG, WebP, …), videos, audio, PDF, PostScript | XMP in the file |
| OpenDocument (LibreOffice) and Microsoft Office (`.docx`, `.xlsx`, `.pptx`) | Document properties. Keywords are tags |

XMP is found in the first megabyte of a file, in PDF files also in the last one. Files without any metadata are not listed.
The camera and dimensions of photos come from the Photos app, if it is enabled.

In digiKam's metadata settings, let it write tags, labels and face tags **to the files**, not only to sidecars. Tags that
digiKam only uses internally are ignored, and no face recognition runs on the server.

## Install

Requires Nextcloud 35. The interface has to be built, which needs [Node.js](https://nodejs.org) 22 or newer:

```sh
cd /path/to/nextcloud/custom_apps
git clone -b dev https://github.com/l0drex/nextcloud-metadata-sync.git filemetadata
(cd filemetadata && npm ci --ignore-scripts && npm run build)
php /path/to/nextcloud/occ app:enable filemetadata
```

The directory has to be called `filemetadata`. If the server has no Node.js, build on another computer and copy the `js` and
`css` folders. `node_modules` is only needed for building.

To update, run `git pull`, build again, and then run `php occ upgrade`.

Open **Metadata** in Nextcloud, go to **Settings** and choose a folder. The first sync runs in the background,
which needs [cron](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/background_jobs_configuration.html).
To run it right away, use `php occ filemetadata:sync`.

### Update from digiKam Sync

Up to version 0.7 this app was called digiKam Sync. Rename its folder, and the new app takes over all settings, tags, people
and favorites:

```sh
cd /path/to/nextcloud/custom_apps
mv digikamsync filemetadata
(cd filemetadata && git pull && npm ci --ignore-scripts && npm run build)
php /path/to/nextcloud/occ app:enable filemetadata
```

Do **not** disable or remove digiKam Sync before that. Nextcloud would run its cleanup, which removes the favorites and the
people in Photos.

### Group folders

One member chooses the folder. All other members see the metadata of its files without any setup, limited to the files they can access.

### Photos app

The Photos app shows people if the [Recognize](https://apps.nextcloud.com/apps/recognize) app is enabled. Face recognition
in Recognize has to stay **off** (`occ config:app:get recognize faces.enabled` must not be `true`).

The member who chose the folder turns on **Show people in the Photos app** in the settings. Everyone who can access the
photos then sees the people there. New members can take up to an hour, and need to have logged in once.

Changes made to people in Photos are undone within a few minutes. Change them in the program that wrote them instead.

This uses the internal tables of Recognize, because it has no interface for adding faces. It was tested with Recognize
13.2. People with only digits as their name cannot be shown. If you turn on face recognition in Recognize, this app removes
its faces from Photos. The same happens if you turn the setting off or remove this app.

Memories only shows people while face recognition is on, so it cannot show them this way.

### Favorites

**Add files with 5 stars to my favorites** is personal, so every member decides for themselves. If a file loses its fifth
star, it is no longer a favorite. Favorites that you add yourself are kept, and one that you remove does not come back.

Photos only lists favorites from its own media folders, which is just `/Photos` at first. Add your folder in the settings of
the Photos app if it has another name. People are shown either way.

### WebDAV

The general fields are kept in Nextcloud's own metadata storage. Other apps and clients can request them as
`nc:metadata-filemetadata-title`, `-description`, `-creators`, `-copyright` and `-created`.

## Good to know

- Nextcloud tags are shared by the whole server. Other users can see the **names** of your top-level tags, even if they cannot access
  the files. Everything else is only visible to users who can access the files.
- A tag counts as a person if it has the same name as a face on one of the photos.
- Tags that you add in Nextcloud stay there, but are not written to the file. Tags that come from the file and are
  removed in Nextcloud come back when the file changes.
- Nextcloud cannot nest tags, so nested ones like `Places/Cologne` are only shown in this app.
- Nextcloud limits tag names to 64 bytes. Longer names are shortened there, but not in this app.
- Files changed directly on an external storage are found once Nextcloud has scanned them (`occ files:scan`).

## Tests

```sh
composer install && composer test
```

`tests/integration/run.py` tests a complete server including group folders. It creates users and files, so only use it with
a throwaway instance.

## License

AGPL-3.0-or-later
