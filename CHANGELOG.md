<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

## 0.7.5 – 2026-12-15

The app works the same as 0.7.4, the first public release, for Nextcloud 35. The changes from 0.7.4: This description is slightly altered, and the build script has a small fix (removal of Incomplete multi-character sanitization caught by automatic GitHub QL scanner).

- **Folder file-type rules**: an administrator decides which file types a folder accepts, only some or anything but some, and attaches the rule to folders with a restricted system tag. For the types the app knows, it checks the content, not only the name, so a program renamed to `.pdf` is caught. Each rule either refuses a file or only reports it; the settings page lists the reports, and a daily job deletes them after an age limit (90 days unless changed). A rule can exempt administrators; Files tells such an administrator when a rule would have refused a file. In Files, in list and grid view, the icons of a rule's folders carry a filter, or the CryptoCult mark where the rule accepts only CryptoCult containers; a box on the icon names the rules and what they let in. The open rule on the settings page says which mark and why, and WebDAV clients read it as `nc:circletech-folder-rule`.
- **Folder tails**: one request returns the last bytes of every file of a type in a folder, for clients that keep an index at the end of their files. (For example, you can quickly list contents of all ZIP files in a given folder using this).
- **Range hash**: the server computes a hash of a byte range of a file (QuickXorHash, SHA-256 or SHA-1), so a client can check a large file without downloading it.
- **Compose**: on local storage, a client builds a new version of a file from byte ranges of the current version plus a few uploaded bytes, without uploading the whole file again. Analogous to partial updates on other clouds.

Each of the four tools is switched on or off on the admin settings page; clients find the tools that are on in the capability `circletech_file_utils`.

The interface and the App Store texts are translated; the README lists the languages.

Note: the _Folder file-type rules_ tool is a "best effort" tool, but a very carefully crafted file could probably bypass it. It is meant to catch honest mistakes and crude attacks, not attacks by a determined, resourceful adversary.

Not a tool:

- Kraken Sandbox marks (only for organizations that use CircleTech Kraken keyserver): Files marks the Team Folders whose contents Kraken may delete for good, with a brown folder and a castle on their icons, a box with the warning, and a "Training Sandbox" badge and banner.

## 0.7.4 – 2026-12-15

First public release, for Nextcloud 35. Versions before it were internal test versions.

- Folder file-type rules: an administrator decides which file types a folder accepts, only some or anything but
  some, and attaches the rule to folders with a restricted system tag. For the types the app knows, it checks the
  content, not only the name, so a program renamed to `.pdf` is caught. Each rule either refuses a file or only
  reports it; the settings page lists the reports, and a daily job deletes them after an age limit (90 days unless
  changed). A rule can exempt administrators; Files tells such an administrator when a rule would have refused a file.
  In Files, in list and grid view, the icons of a rule's folders carry a filter, or the CryptoCult mark where the
  rule accepts only CryptoCult containers; a box on the icon names the rules and what they let in. The open rule on
  the settings page says which mark and why, and WebDAV clients read it as `nc:circletech-folder-rule`.
- Folder tails: one request returns the last bytes of every file of a type in a folder, for clients that keep an
  index at the end of their files.
- Range hash: the server computes a hash of a byte range of a file (QuickXorHash, SHA-256 or SHA-1), so a client
  can check a large file without downloading it.
- Compose: on local storage, a client builds a new version of a file from byte ranges of the current version plus
  a few uploaded bytes, without uploading the whole file again.
- Kraken Sandbox marks: Files marks the Team Folders whose contents Kraken may delete for good, with a brown folder
  and a castle on their icons, a box with the warning, and a "Training Sandbox" badge and banner.
- Each of the four tools is switched on or off on the admin settings page; clients find the tools that are on in
  the capability `circletech_file_utils`.
- The interface and the App Store texts are translated; the README lists the languages.
