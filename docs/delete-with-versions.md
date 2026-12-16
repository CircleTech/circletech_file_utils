<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Delete with versions and previews

[Back to the README](../README.md)

## Overview

Somebody uploads a file to the wrong folder: a contract, a list of passwords. Deleting it in Nextcloud moves it to the
trash, together with its older versions, and small pictures of it stay among the previews. Emptying the trash removes
the names, while the bytes stay on the disk until something else is written over them.

This tool deletes such a file in one step: the file, its versions, its previews and what the Text editor stores of it.
They do not go to the trash. On the server's local storage, each copy is then overwritten with random bytes before its
space is freed.

It cannot promise that nothing is left. [What it does not reach](#what-it-does-not-reach) says what can be.

## What it does

### Who can use it

Only members of the groups that an administrator chooses on the app's settings page can use the tool. Until a group is
chosen, nobody can. The tool also has a switch there, as the others do.

They can use it on their own files, on files in Team Folders and on external storage that they may delete, and on deleted
files in their trash or a Team Folder's. Not on a file that was shared with them: its versions belong to its owner. Not
on folders, and not on files in an end-to-end encrypted folder.

Members of these groups can then delete files for good, also on a server whose setting `files.trash.delete` keeps users
from deleting in the trash. In the trash itself the tool respects that setting.

In Files, the menu of a file has the action "Delete with versions and previews", also for several selected files and
in "Deleted files". It asks first, and then says what became of each file. Programs use the
[API](api.md#delete-with-versions-and-previews).

### What happens to the copies

1. Each copy gets a second name (a hard link) in a hidden folder on the same storage.
2. Nextcloud deletes the file as it always does, past the trash. Folder permissions, locks and other apps can still stop
   it. The file then stays, with its versions and previews. Only of a file in the trash can the versions be gone already,
   because Nextcloud deletes them first; the app then says how many.
3. Each copy that has no other name left is overwritten with random bytes, written out to the disk and deleted.

When the server cannot finish the third step, for example because it was restarted, an hourly job does. Until then the
copy stays hidden, where no user can open it. A copy that failed three times stands on the app's settings page, with the
reason, and an administrator can delete it without overwriting it.

### Where copies are deleted but not overwritten

- On object storage, and the file itself on external storage, also when that is a folder of the server. Its versions are
  among the user's own files and are overwritten.
- When the copy has another name on the disk, for example in a backup made with hard links. The overwrite would
  destroy the backup, too.
- When the server cannot write to the copy, or its file system has no hard links.

### With server-side encryption

Nextcloud then keeps a key for each file, and Team Folders keep more for the versions. The tool overwrites the copies as
above and these keys, too. Previews are not encrypted: they are overwritten like the others.

When somebody has copied the file on the server, the copy has a key file of its own that holds the same key. As long as
it is there, it also opens what the disk may still hold of the deleted file.

Nextcloud deletes a file's key first and then the file. When the second step fails, the tool puts the key back, so that
the file can still be opened. When that fails as well, the app says so, writes the reason into Nextcloud's log and tries
again every hour, also when the file was renamed, moved or put in the trash meanwhile.

A Team Folder gives a file a new id when it goes to the trash, and forgets the old one when the file is restored.
Nextcloud then no longer lists the versions from before, and neither can this tool find them, nor the previews: they stay
on the disk. So do not restore such a file in order to delete it: use the tool on it in the trash. In these folders the
app tells the user that older versions can be left.

### The audit log

With Nextcloud's "Auditing / Logging" app switched on, each use leaves two lines: what was asked for, before anything is
deleted, and what became of the file and its copies. The hourly job adds one when it finishes what a request has
left, and so does an administrator who ends the work on a copy. A request that the app refuses at once leaves none, for
example when the file was shared with the user. The app's settings page says whether the lines are recorded.

## What it does not reach

- Other devices and servers: copies that sync clients, document servers and the servers it was shared with keep.
- Backups and snapshots of the server.
- Unfinished uploads, temporary files, and the copy in the trash of a person who deleted the file from a share.
- Files that belong to it, such as the video of a Live Photo or the attachments of a text document: they go to the
  trash.
- On external storage that several people use: the versions that Nextcloud keeps for the others.
- In a Team Folder with server-side encryption: versions and previews from before the file was restored from the trash
  ([why](#with-server-side-encryption)), and the keys of versions that other people made. Nextcloud leaves those keys
  behind; the versions themselves are overwritten.
- When the server stops in the very moment in which Nextcloud deletes the file: its versions and previews, if nothing
  proves afterwards that the file was deleted and not moved. Nextcloud's log then names the file.
- Versions that stayed behind because the Versions app was off when the file was put in the trash.
- After an update from an older Nextcloud, previews that its background job has not moved to their new place yet. The job
  is done when `occ config:app:get core previewMovedDone` answers `1`.
- Copies that still wait for the hourly job when their Team Folder is deleted: they go with it, without being overwritten.
- The file's name in logs and in the activity list, and its text in a full-text index.
- Older data on the disk: earlier saves of the file freed space without overwriting it.
- What the disk itself keeps. SSDs, copy-on-write file systems (Btrfs, ZFS) and virtual disks often write new data to
  another place, and the old bytes stay until the disk uses that place again. The server cannot tell. The app's settings
  page shows on which file systems and disks the files are, as far as the server reports it.

If the storage itself must not reveal old data, encrypt the disks. This tool does not replace that.

## Examples

### A file in the wrong folder

Alice has uploaded `salaries.xlsx` to a Team Folder that the whole company reads. In Files she opens the file's menu,
chooses "Delete with versions and previews" and confirms. The file is gone for everyone, and no member of the team
finds it in the folder's trash. Whoever has downloaded it meanwhile still has it.

### A file that is already in the trash

Alice deleted the file the ordinary way first. She opens "Deleted files", finds the file there and uses the same action
on it. This works for a file that was deleted by itself. For a file inside a deleted folder, she restores the folder
first, but not in a Team Folder with server-side encryption: [the versions would be left](#with-server-side-encryption).

## Troubleshooting

### The action is not in the menu

The tool is off, the account is in none of the allowed groups, or the file is of a kind the tool does not take: see
[Who can use it](#who-can-use-it). After a change on the settings page, reload Files.

### "This needs file locking"

The server has `filelocking.enabled` set to `false`. Without locks the app cannot keep others from changing a file while
it is being deleted, so it refuses.

### "The folder … is named like a version of this file"

Nextcloud finds the versions of `report` by names such as `report.v1700000000`, and takes a folder `report.v2` beside it
for one of them, with the versions of every file in it. The app refuses rather than lose those. Rename the folder. For a
file in the trash, restore the file first, rename the folder, and then delete the file again.

### "The name of this file is so long that …"

Nextcloud shortens names over 250 bytes in the trash and then no longer finds the versions that belong to the file, also
when it is restored. Emptying the whole trash deletes the file and them, without overwriting.

### "It cannot be opened at the moment, because its encryption key is missing"

Nextcloud deleted the file's key and then failed to delete the file, and the app could not put the key back. Nextcloud's
log says where the key was, where it is kept, and what failed, often a full or read-only disk. Once that is repaired, the
hourly job puts the key back. After three failures the key is also on the app's settings page. Do not delete the hidden
folder meanwhile: the only copy of the key is there. And do not put such a file of a Team Folder in the trash: Nextcloud
then empties it.

### A copy waits on the settings page

The page says why: Nextcloud could not delete the copy, the server could not write to it, or its hidden folder is missing.
The first two often come from the disk: a file system mounted read-only, or wrong permissions. On a copy-on-write file
system, a full disk is enough, because an overwrite needs new space there. Once that is repaired, the hourly job finishes
by itself. "Remove from this list" leaves the copy where it is, and the job no longer tries: use it only when the hidden
folder is gone for good.
It needs Nextcloud's [background jobs](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/background_jobs_configuration.html).

### The hidden folder `circletech_file_utils_delete.part`

The copies wait there, beside a user's files, in a Team Folder's storage and among the server's own data. It is empty
when none waits. After the database was restored from a backup, files can be in it that the app no longer knows, and it
leaves them there. This command lists what has been there for more than a day and has no other name; put your data folder
in place of `/var/www/html/data`:

```
find /var/www/html/data -path '*/circletech_file_utils_delete.part/*' -type f -links 1 -ctime +0
```

Once the settings page shows no copy that waits, these are copies of deleted files, and you can delete them. Not so if
server-side encryption is or ever was on: the only key of a file that still exists can be among them. Leave them there.
