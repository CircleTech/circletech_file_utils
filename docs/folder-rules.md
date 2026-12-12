<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Folder file-type rules

[Back to the README](../README.md)

## Overview

Some folders are meant for one kind of file. A contracts folder holds PDFs and Office documents, a photo archive holds
images, and nobody should park an installer among the board's papers. A check of file names alone will not keep it
that way: renaming a file gets around it.

A folder rule says which file types a folder accepts: only the types on its list, or anything but them. For the types
the app knows, it checks the content of a file, not only its name, so a program renamed to `.pdf` is caught. A file
that breaks the rule is refused with a message that names the rule, or let through if the rule only reports. Either
way the administrators get a report.

The tool is for administrators who want folders to stay what they are meant to be. It is protection in depth, not a
guarantee that a folder holds no unwanted file: it catches mistakes and carelessness, not someone who disguises a file
on purpose. [What a rule does not do](#what-a-rule-does-not-do) lists the limits.

![The settings page: the table of rules, with the rule "Office documents and PDF only" opened](../screenshots/1-rules.png)

## What it does

### Rules and their folders

Rules are made on the app's page in the administration settings, under "Folder rules". A rule reaches folders through
a restricted system tag: one that users see and only administrators can assign. It covers every folder that carries
the tag and everything stored below it, including what other users write there through a share or a public link. A
Team Folder is covered when its own folder carries the tag.

A folder gets the tag on the settings page ("Add a folder…", which offers your own Files, with the folders shared with
you and the Team Folders of your groups), in Files (the folder's menu, "Manage tags"), or on the
[command line](#commands). "Preview" beside a rule's folder lists the files directly in it and marks those whose names
break the rule; it judges names only and reports nothing.

No rule can use the tag of [Kraken's Sandboxes](sandbox-marks.md).

### What a rule checks

These are the types the app recognises by their content: Office documents (current and 97-2003 formats, OpenDocument),
PDF, RTF, images (JPEG, PNG, GIF, WebP, TIFF, HEIC), Windows programs and installers, archives (ZIP, 7z, RAR, gzip,
tar), XML and formats built on it (SVG, XSD, XSLT, KML, GPX, draw.io, XHTML, the Office 2003 XML formats), HTML, and
CryptoCult containers. Other extensions are judged by name.

Sometimes the check cannot decide: the file is damaged, cut short or laid out unusually. Such a file is let through
and reported, unless the rule is set to refuse it.

A folder that accepts only some types still takes the lock and temporary files that Office, LibreOffice, Windows and
macOS write beside documents (`~$*`, `.~lock.*#`, `~*.tmp`, `._*`, `.DS_Store`, `Thumbs.db`, `desktop.ini`; the rule's
list can be changed). With the content check on, such a file passes when its content is of an accepted type, or of no
type the app knows and at most 1 MiB; with the check off, the name alone decides. A pattern ending in `*` still needs
an extension the rule accepts.

### Refuse, or only report

A rule either refuses a file that breaks it or only reports it. New rules refuse. A refusal names the file and the
rule:

> "meeting-notes.txt" is not allowed here: the folder rule "Office documents and PDF only" does not accept this file
> type.

![Files: the upload of "meeting-notes.txt" into /Contracts is refused with the app's message](../screenshots/2-refused-upload.png)

A rule judges what is written through Nextcloud: uploads (whole or in pieces, also through public links), overwrites,
moves, copies, and restores from the trash or from versions. What programs get, and the API behind the settings page,
are in [For client developers](api.md#folder-rules).

### Reports

What a rule refuses is reported, and so is what it lets through although it breaks the rule. A report goes to the
Nextcloud log, to the administrators' notifications (grouped; they can be switched off) and to the list under
"Reports" on the settings page.

A daily job deletes the reports older than the age limit: 90 days, unless you set another on the page (7 days to 2
years, or none). Without a limit, reports stay until an administrator deletes them, and their table grows with every
report. Reports can be deleted sooner on the page: those chosen in the list, or all that match its filter.

So an empty list says that no report is kept, not that no file broke a rule. The list and the counts cover the reports
within the age limit; older ones that wait for the daily job are neither listed nor deleted by hand.

### Exempt administrators

A rule can exempt administrators that have to write files it would refuse, such as a service that replaces a file's
content with a CryptoCult container and renames the file afterwards. It then does not judge what Nextcloud writes into
its folders as that account, whatever does the writing: a sync client, an app that acts as the account, an editing
session it opened, or a command or background job that acts as it (`occ trashbin:restore` for the account, for
example). That includes an app that writes in the account's name for someone else, such as a guest on one of its
public links.

Such a write is neither refused nor reported, and the app records nothing about it: no report, no notification, no
line in the log. Other apps, such as Activity or the audit log, may still record it. Instead, Files in the browser
tells the exempt administrator when a file was accepted only because of the exemption, for rules that refuse files.
Sync clients and other programs get no such message.

Only an administrator can be exempt, and only while it is one. An account that has lost the right, or that writes from
an address outside Nextcloud's `allowed_admin_ranges`, is judged like any other; made an administrator again, it is
exempt again on every rule that still lists it. A deleted account leaves every rule.

### Switching off, and the trail in the log

A rule can be switched off. It then judges and reports nothing, as if it did not exist, but keeps its tag, its
folders, its exempt administrators and its mode. Switching it on again does not judge what was written meanwhile. The
tool's own switch on the app's page stops every rule at once; unlike a rule's switch, it writes no line to the log.

Switching a rule on or off, changing its mode or its exempt administrators, and deleting it each write a warning to
the Nextcloud log that names the rule and the administrator. So do a change of the age limit made on the page and
every deletion of reports. All of these are written unless `loglevel` is above 2.

### Folders of CryptoCult containers

Some clients keep the files of a folder as CryptoCult containers, stored as `.cedc` files. A rule that accepts only
some types refuses them unless it also accepts the type "CryptoCult container" (or the extension `cedc`). A ban of ZIP
archives does not catch containers.

A rule that accepts only "CryptoCult container" refuses files whose names are not `.cedc`, so a document that reaches
the folder under its own name is refused, unless Nextcloud writes it as an exempt administrator. With the content
check on, a file named `.cedc` must also have the form of a container: a ZIP whose directory lists `header.pgp`, the
last entry of a container. Empty files named `.cedc` pass, and so do the lock and temporary files named above.

That is protection in depth, not proof that the folder holds no plaintext. A container passes by its form: the check
does not decrypt it, so a ZIP of plain files that also lists `header.pgp` passes too.

## What a rule does not do

- It does not scan the files that were in the folder before the rule.
- It does not see a file that reaches the storage outside Nextcloud: one written by another program to external
  storage, or copied into the data folder and found by a scan.
- It does not look inside archives.
- It catches mislabelled files, not intent: a file disguised on purpose can get past a ban.
- A folder mounted below a tagged folder (another share, a Team Folder, external storage) needs the tag itself.
- A folder shared from another server: only uploads, by their names, and moves and copies into it are judged.
- A whole folder moved or copied in: the content of its first 500 files is checked, within 30 seconds, then only
  names. A folder of more than 10,000 files is let through and reported.
- Object storage as the primary storage, or a folder where the writer may change files but not create them: an
  overwrite that breaks a rule is reported, not refused. On object storage, an overwrite uploaded in pieces is judged
  by its name only.
- What its exempt administrators write is not judged. Files does not show its message for every such write, so a
  missing message does not mean that the file fits the rule.
- Another server of a cluster, or a server without a distributed cache, can apply a change of a rule up to a minute
  late, a withdrawn exemption included.

## Examples

### Office documents and PDFs only

The rule in the screenshots keeps `/Contracts` and `/Board meetings` to Office documents and PDFs.

1. On the app's page, under "Folder rules", press "New rule" and name it "Office documents and PDF only".
2. Leave "This folder accepts" at "only the types ticked below", tick the Word, Excel and PowerPoint types, "ODT
   document", "ODS spreadsheet", "ODP presentation", "Rich Text document" and "PDF document", and press "Save".
3. Click the rule's name in the table, press "Add a folder…" and choose `/Contracts`, then `/Board meetings`.
4. Press "Preview" beside each folder. The files it marks stay: the rule judges only what is written from now on.

Whoever uploads `meeting-notes.txt` into `/Contracts` now gets the message shown above, and the attempt is in the list
under "Reports".

### Watching a folder first

To get programs out of a shared folder without surprising its users, make a rule that accepts "anything but the types
ticked below", tick the types under "Programs", and set "When a file breaks the rule" to "let it through and report
it". The reports show who writes such files. Later, edit the rule and choose "refuse it and report it".

## Troubleshooting

### A file that breaks the rule was accepted

Most often the file was there before the rule, the rule only reports or is switched off, or the writer is an exempt
administrator. Otherwise see [What a rule does not do](#what-a-rule-does-not-do).

### "Add a folder…" does not offer the folder

The page takes folders that you can open in your own Files, and not one shared from another server. For a folder of
another user, have it shared with you or use the command line.

### Files or a client shows another error than the app's message

After a refused upload, Files shows the app's message and then "Unknown error during upload": Nextcloud's upload code
reports the whole batch as failed, and the server cannot change that. For a rename and a restore from the trash, Files
shows its own text, not the app's message. Going by their source code, the desktop client shows the app's message, and
the mobile apps show an upload error of their own.

### The Nextcloud log shows an error for a refused file

A refusal is not an error of the server, and the app logs it as a warning. Nextcloud itself still logs an error for an
overwrite refused by its content and for a file of a bulk upload (the desktop client sends small files that way).

## Commands

```
occ tag:files:add <user>/files/<folder> "<tag>" restricted
occ config:app:set circletech_file_utils report_retention_days --value=45 --type=integer
occ config:app:delete circletech_file_utils report_retention_days
```

The first puts a rule's tag on any folder; it can take up to a minute to have an effect, and it cannot take a tag
whose name contains a comma. The second sets an age limit that the page's list does not offer (0: no limit). Unlike
the page, it does not ask before the daily job deletes the reports older than the new limit. It can also store a value
that is not valid; no report is then deleted by age, and the page says so. The third removes the stored value: the
limit is 90 days again.
