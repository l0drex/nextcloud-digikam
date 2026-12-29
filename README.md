# Pro Photo for Nextcloud

Shows the tags, labels and named faces from [digiKam](https://www.digikam.org) in Nextcloud. The sync goes one way: digiKam
decides, and the app never changes your photos.

The app only uses the metadata inside the photos. It does not need the digiKam database and does not run any face
recognition. Other apps are optional: with Recognize, people also appear in the Photos app.

| In digiKam | In Nextcloud |
| --- | --- |
| Your own tags, e.g. `Places/Cologne` | Nested tags in this app. Tags of the top level, e.g. `Holidays`, are also Nextcloud tags for Files and other apps |
| Rating, color label, pick label | Sections in this app |
| Confirmed faces and the tags digiKam creates for them | People section in this app |

The app opens with **All images**. It shows every image in the photo folder, grouped by the folder it is in, also without anything from digiKam.
Folders with the latest photos come first, and the photos in each folder start with the earliest one. This uses the date a photo was taken, or the date of the file if it has none.
Select a folder in the list next to the images to only see that one and those below it. The scrollbar shows the date of the
photos; click or drag it to get to another year. While scrolling or pointing at it, a curve is wider where more photos were taken in the same month.

Files with the same name in the same folder, such as `DSC1.jpg` and `DSC1.arw`, are shown as one photo with the number of
files. The JPEG is preferred, and RAW is only shown if there is no other image. Open the photo to see all its files in the
sidebar, next to the people on it, the date, the camera and the lens. The arrow keys show the previous and next photo. The numbers next to people, tags and labels still count every file.

Tags that digiKam only uses internally are ignored.

## Install

Requires Nextcloud 35. The interface has to be built, which needs [Node.js](https://nodejs.org) 22 or newer:

```sh
cd /path/to/nextcloud/custom_apps
git clone -b dev https://github.com/l0drex/nextcloud-pro-photo.git prophoto
(cd prophoto && npm ci --ignore-scripts && npm run build)
php /path/to/nextcloud/occ app:enable prophoto
```

The directory has to be called `prophoto`. If the server has no Node.js, build on another computer and copy the `js` and
`css` folders. `node_modules` is only needed for building.

To update, run `git pull`, build again, and then run `php occ upgrade`.

Open **Pro Photo** in Nextcloud, go to **Settings** and choose the photo folder. The first sync runs in the background,
which needs [cron](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/background_jobs_configuration.html).
To run it right away, use `php occ prophoto:sync`.

### Update from digiKam Sync or Metadata

This app was called digiKam Sync up to version 0.7, and Metadata (`filemetadata`) in version 0.8. Rename its folder, and the
new app takes over all settings, tags, people and favorites:

```sh
cd /path/to/nextcloud/custom_apps
mv digikamsync prophoto  # or: mv filemetadata prophoto
(cd prophoto && git pull https://github.com/l0drex/nextcloud-pro-photo.git dev && npm ci --ignore-scripts && npm run build)
php /path/to/nextcloud/occ app:enable prophoto
```

Do **not** disable or remove the old app before that. Nextcloud would run its cleanup, which removes the favorites and the
people in Photos.

### Group folders

One member chooses the folder. All other members see its people, tags and labels without any setup, limited to the files they can access.

### Photos app

The Photos app shows people if the [Recognize](https://apps.nextcloud.com/apps/recognize) app is enabled. Face recognition
in Recognize has to stay **off** (`occ config:app:get recognize faces.enabled` must not be `true`).

The member who chose the folder turns on **Show people in the Photos app** in the settings. Everyone who can access the
photos then sees the people there. New members can take up to an hour, and need to have logged in once.

Changes made to people in Photos are undone within a few minutes. Change them in digiKam instead.

This uses the internal tables of Recognize, because it has no interface for adding faces. It was tested with Recognize
13.2. People with only digits as their name cannot be shown. If you turn on face recognition in Recognize, this app removes
its faces from Photos. The same happens if you turn the setting off or remove this app.

**Add photos with 5 stars to my favorites** does not need Recognize. Favorites are personal, so every member decides for
themselves. If a photo loses its fifth star, it is no longer a favorite. Favorites that you add yourself are kept, and one
that you remove does not come back. They also show up as favorites in Files.

Photos only lists favorites from its own media folders, which is just `/Photos` at first. Add your photo folder in the
settings of the Photos app if it has another name. People are shown either way.

Memories only shows people while face recognition is on, so it cannot show them this way.

### Contacts

On the page of a person, **Link to a contact** connects them to one of your contacts. If the contact has no photo, it gets
the latest face of the person. **Choose contact photo** uses another face, and also replaces a photo that the contact
already had.

**Link people to contacts with the same name** in the settings does this for everyone whose name is exactly the same as that
of a single contact. It is off at first. New people and contacts are linked within an hour.

- Links are personal, so every member of a group folder has their own. In an address book that is shared with you, the
  photo changes for everyone who uses it.
- The photo is set only once. It stays the same when newer photos are added, and if you remove it, it does not come back.
- If you remove a link, the contact keeps its photo.
- The latest face is the one on the photo that was taken last. If a photo has no such date, the date of the file counts.
- A person who gets a new name in digiKam has to be linked again.

### digiKam

In the metadata settings, let digiKam write tags, labels and face tags **to the files**, not only to sidecars.

## Good to know

- Until Nextcloud has created a preview, the app shows the small picture that most cameras store inside the photo. RAW files
  without a preview are always shown this way.
- Nextcloud tags are shared by the whole server. Other users can see the **names** of your top-level tags, even if they cannot access
  the photos. People, labels and the tags in this app are only visible to users who can access the photos.
- A tag counts as a person if it has the same name as a face on one of the photos.
- Besides JPEG, the app reads RAW, PNG, WebP and other files, from the file itself or from a sidecar named `photo.arw.xmp`.
- Tags that you add to photos in Nextcloud stay there, but do not reach digiKam. Tags that come from digiKam and are
  removed in Nextcloud come back when the photo changes.
- Nextcloud cannot nest tags, so nested ones like `Places/Cologne` are only shown in this app.
- Nextcloud limits tag names to 64 bytes. Longer names are shortened there, but not in this app.
- Files changed directly on an external storage are found once Nextcloud has scanned them (`occ files:scan`).

## Tests

```sh
composer install && composer test
npm test
```

`tests/integration/run.py` tests a complete server including group folders. It creates users and files, so only use it with
a throwaway instance.

## License

AGPL-3.0-or-later
