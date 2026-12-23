<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# CircleTech File Utils

A Nextcloud app with six tools: one for administrators who want a say in what a folder may hold, one for people who
must get rid of a file together with everything Nextcloud keeps of it, three for clients that work with large files, and
one for management servers.
Each tool has its own switch on the app's page in the administration settings. The
app also marks, in Files, the training folders of Kraken that can be emptied for good.

**Status: early version for testing.** Interfaces may still change. Use it on a test server first.

## The six tools

### Folder file-type rules

An administrator decides which file types a folder accepts: only some, or anything but some. For the types it knows,
the app checks the content, not only the name, so a program renamed to `.pdf` is caught. Say `/Contracts` takes Office
documents and PDFs only: whoever uploads `meeting-notes.txt` there is refused with a message that names the rule, and
the administrators find the attempt in their reports. A rule can also only report. In Files, the icons of a rule's
folders carry a small mark: a filter, or the CryptoCult mark where the rule accepts only CryptoCult containers. This
is protection in depth, not a guarantee that a folder holds no unwanted file.

More: [Folder file-type rules](docs/folder-rules.md)

### Delete with versions and previews

Somebody uploads a list of passwords to the wrong folder. Deleting it moves it to the trash, with its older versions, and
small pictures of it stay among the previews. This tool deletes all of them in one step, past the trash, and on the
server's local storage it overwrites each with random bytes before its space is freed. It is an action in Files, for
members of the groups an administrator chooses. Copies elsewhere stay, such as in backups and on other devices, and the
disk itself can keep old data.

More: [Delete with versions and previews](docs/delete-with-versions.md)

### Folder tails

One request returns the last bytes of every file with a given extension in a folder. It helps clients whose files keep
an index at their end, as ZIP archives do: such a client reads the indexes of a whole folder in one request (a long
folder comes in pages) instead of one request per file, and gets each tail with the size and ETag it belongs to.

More: [Folder tails](docs/folder-tails.md)

### Range hash

The server computes a hash of a byte range of a file: QuickXorHash (the hash OneDrive uses), SHA-256 or SHA-1. A
client that has just uploaded a 5 GB file can compare the server's hash with its own instead of downloading the file
to be sure. A matching hash says only that the server holds those bytes now.

More: [Range hash](docs/range-hash.md)

### Compose

A client builds a new version of a file from byte ranges of the current version plus a few uploaded bytes. When only
the end of a 400 MB file changes, the client uploads the new end and tells the server which part of the old file to
keep. The file keeps its id and its shares. This version works on local storage only.

More: [Compose](docs/compose.md)

### Inventory

A management server that keeps an overview of a Nextcloud reads its accounts, Teams, Team Folders and file trees in one or
two requests, instead of asking account by account, Team by Team and folder by folder. What has not changed since the last time is left out.
Only an administrator's account can use it, and it reads nothing that such an account could not read before.

More: [Inventory](docs/inventory.md)

## Kraken Sandbox marks

An addition without a switch, for servers that Kraken manages. Kraken, an administration tool by CircleTech, keeps
Team Folders for training, called Sandboxes, whose contents can be deleted for good at any time. The app warns those
who open such a folder in Files in the browser: its icon shows a castle, the folder carries a "Training Sandbox" badge,
and a banner above its list says that everything in it can be deleted. The desktop and mobile clients show no warning.
Until Kraken stores its tag in the app, nothing is shown.

More: [Kraken Sandbox marks](docs/sandbox-marks.md)

## Capability

For client developers: the capability `circletech_file_utils` lists the tools that are switched on, each with a
`version` and its limits. [For client developers](docs/api.md) describes it, with the requests of every tool, their
answers and statuses, and the API of the settings page.

## Translations

The interface and the App Store texts are translated into Arabic, Bulgarian, Chinese (Simplified, and Traditional for
Hong Kong and Taiwan), Czech, Danish, Dutch, Estonian, Finnish, French, German (informal and formal), Greek,
Hungarian, Indonesian, Italian, Japanese, Korean, Lithuanian, Norwegian Bokmål, Polish, Portuguese (Brazil and
Portugal), Romanian, Russian, Slovak, Slovenian, Spanish (Spain and Mexico), Swedish, Turkish, Ukrainian and
Vietnamese.

They are machine translations (DeepL); the Czech and Slovak ones have been read through and corrected. In the list of
apps, Chinese shows the English texts, and Mexican Spanish, Brazilian Portuguese and formal German show those of
Spain, Portugal and informal German, because the App Store's language codes do not match Nextcloud's there.

Corrections are welcome: change the `msgstr` lines in `translationfiles/<language>/circletech_file_utils.po`, keep
placeholders such as `%s`, `%1$s`, `%n` and `{name}` as they are, and send a pull request. The files in `l10n/` are
generated from the `.po` files; a translation changed by hand is kept when the texts are translated again.

## Requirements

Nextcloud 35, on 64-bit PHP.

## Installation

In Nextcloud, open Apps as an administrator, search for "CircleTech File Utils" and choose "Download and enable", or run
`occ app:install circletech_file_utils`.

From this repository: copy this folder into an apps directory of the server under the name
`circletech_file_utils`, then run `occ app:enable circletech_file_utils`. A copy of `main` can differ from the release
of its version, and Nextcloud does not offer that release as an update to it.

## Tests

The standalone tests run without Nextcloud (PHP 8.1 or later):

```
php tests/standalone/check_test.php [--samples <folder>] [<container.cedc> ...]
php tests/standalone/quickxor_test.php [<file to time>]
php tests/standalone/range_test.php
php tests/standalone/compose_test.php
php tests/standalone/l10n_test.php
php tests/standalone/settings_test.php
php tests/standalone/inventory_test.php
php tests/standalone/inventory_tree_test.php
php tests/standalone/disk_facts_test.php
php tests/standalone/audit_status_test.php
php tests/standalone/hidden_links_test.php
php tests/standalone/sandbox_test.php
php tests/standalone/exempt_notes_test.php
php tests/standalone/marks_test.php
```

`tests/standalone/make_samples.ps1` generates the sample files on a Windows PC with Microsoft Office and 7-Zip.

Each test prints one line per check: `ok` or `FAIL`, the check's name and a message, separated by tabs. It ends with a
line that starts with `END` and gives the counts, and exits with the number of failed checks
(`tests/standalone/report.php` describes the format).

## Building the Files script

`js/files.js`, which shows the Kraken Sandbox marks, the folder rules' marks and the action "Delete with versions and
previews" in Files, is built from `src/files.js` and `src/delete.js` with Node.js 24, and the built file is part of the app:

```
npm ci
npm run build
```

It bundles `@nextcloud/files` and the packages it needs; `js/files.js.license` lists each with its copyright holders,
version and licence, and their licence texts are in `LICENSES/`. `node build.mjs --check` writes nothing and exits
with 1 when the two files are not what the build makes. The other scripts of the app run as they are written.

## Contributing

Issues and pull requests are welcome. This repository mirrors our own source tree: a pull request is applied there,
arrives here with the next update, and is then closed instead of merged.

## Licence

AGPL-3.0-or-later. See [LICENSES/AGPL-3.0-or-later.txt](LICENSES/AGPL-3.0-or-later.txt). The bundled packages of
`js/files.js` keep their own licences (`js/files.js.license`).

CryptoCult and the CryptoCult mark that Files shows on folders are trademarks of CircleTech, s.r.o.; the licence of
the code does not grant rights to them.
