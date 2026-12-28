# digiKam Sync for Nextcloud

Syncs tags, labels and named faces between [digiKam](https://www.digikam.org) and Nextcloud.

The app only uses the metadata inside the photos. It does not need the digiKam database and does not run any face
recognition. Other apps are optional: with Recognize, people also appear in the Photos app.

| In digiKam | In Nextcloud |
| --- | --- |
| Your own tags, e.g. `Places/Cologne` | Tag with the same path, usable in Files and other apps |
| Rating, color label, pick label | Sections in this app |
| Confirmed faces and the tags digiKam creates for them | People section in this app |

Tags that digiKam only uses internally are ignored.

## Install

Requires Nextcloud 35. There is no build step:

```sh
cd /path/to/nextcloud/custom_apps
git clone -b dev https://github.com/l0drex/nextcloud-digikam.git digikamsync
php /path/to/nextcloud/occ app:enable digikamsync
```

The directory has to be called `digikamsync`.

Open **digiKam** in Nextcloud, go to **Settings** and choose the photo folder. The first sync runs in the background,
which needs [cron](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/background_jobs_configuration.html).
To run it right away, use `php occ digikamsync:sync`.

### Group folders

One member chooses the folder. All other members see its people and labels without any setup, limited to the files they can access.
Members with write access can also change names and labels, if the member who chose the folder allows writing.

### Photos app

The Photos app shows people if the [Recognize](https://apps.nextcloud.com/apps/recognize) app is enabled. Face recognition
in Recognize has to stay **off** (`occ config:app:get recognize faces.enabled` must not be `true`).

The member who chose the folder turns on **Show people in the Photos app** in the settings. Everyone who can access the
photos then sees the people there. New members can take up to an hour, and need to have logged in once.

With writing turned on, renaming a person or moving a face to another person in Photos also changes the photos. Removing a
face or a person in Photos has no lasting effect, use this app or digiKam for that.

This uses the internal tables of Recognize, because it has no interface for adding faces. It was tested with Recognize
13.2. People with only digits as their name cannot be shown. If you turn on face recognition in Recognize, this app removes
its faces from Photos. The same happens if you turn the setting off or remove this app.

Memories only shows people while face recognition is on, so it cannot show them this way.

### digiKam

In the metadata settings, let digiKam write tags, labels and face tags **to the files**, not only to sidecars.

To get changes from Nextcloud, digiKam also has to read files again after they changed: enable rescanning of modified
files in the metadata settings. To also get removed tags and faces, enable cleaning up the metadata in the database when
rescanning.

## Two-way sync

Writing to photos is **off** by default. digiKam then decides, and Nextcloud only shows its data.

When it is on, changes on both sides are merged. If a name, rating or label was changed in this app, that
change wins. The first
sync only adds tags and never removes any. Before a photo is replaced, the app checks that only metadata changed, and
afterwards that it was written completely. Keep a backup anyway.

## Good to know

- Nextcloud tags are shared by the whole server. Other users can see the **names** of your tags, even if they cannot access
  the photos. People and labels are only visible to users who can access the photos.
- A tag counts as a person if it has the same name as a face on one of the photos.
- Only JPEG files are written. RAW, PNG, WebP and other files are read, from the file itself or from a sidecar named
  `photo.arw.xmp`.
- Deleting a tag from Nextcloud entirely does not remove it from photos, it comes back with the next sync. Remove it from
  the photos instead, or delete it in digiKam.
- Nextcloud limits tag names to 64 bytes. Longer paths get a shortened name, the photo keeps the full path.
- New faces cannot be drawn in Nextcloud, only renamed and removed.
- Files changed directly on an external storage are found once Nextcloud has scanned them (`occ files:scan`).

## Tests

```sh
composer install && composer test
```

`tests/integration/run.py` tests a complete server including group folders. It creates users and files, so only use it with
a throwaway instance.

## License

AGPL-3.0-or-later
