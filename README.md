<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# CircleTech File Utils

A Nextcloud app with four tools for administrators and for clients that work with large files. It also marks, in
Files, the training folders of Kraken that can be emptied for good (Kraken Sandbox marks).

**Status: early version for testing.** Interfaces may still change. Use it on a test server first.

## Features

### Folder file-type rules

- An administrator creates rules on the admin settings page and attaches each to folders with a restricted
  system tag. A rule covers the folder and everything stored below it, including what other users write there
  through a share or a public link, except what Nextcloud writes as one of its exempt administrators (below). A
  Team Folder is covered when its own folder carries the tag.
- The settings page attaches a rule to a folder chosen in Nextcloud's folder dialog, from the administrator's own
  Files (folders shared with the administrator and Team Folders of the administrator's groups included; not a
  folder shared from another server, which is stored there). Other folders get the tag in Files (the folder's menu,
  "Manage tags") or on the command line (`occ tag:files:add <user>/files/<folder> "<tag>" restricted`). The page
  lists each rule's folders as the administrator finds them: a link into Files, or, for a folder the administrator
  cannot open, its owner and path, or where it is (in a user's trash, elsewhere, or gone).
- A preview lists the files directly in a folder and marks those whose names break the rule, for a writer the rule
  does not exempt. It judges names only and reports nothing.
- A rule cannot use the tag Kraken stores for its Sandboxes (Kraken Sandbox marks, below).
- A rule either allows only some file types or bans some.
- For the types the app knows, it checks the content, not only the name: Office documents (current and 97-2003
  formats, OpenDocument), PDF, RTF, images (JPEG, PNG, GIF, WebP, TIFF, HEIC), Windows programs and installers,
  archives (ZIP, 7z, RAR, gzip, tar), XML and formats built on it (SVG, XSD, XSLT, KML, GPX, draw.io, XHTML,
  the Office 2003 XML formats), HTML, and CryptoCult containers. Other extensions are judged by name.
- A folder that allows only some types still takes the lock and temporary files Office, LibreOffice, Windows and
  macOS write beside documents (`~$*`, `.~lock.*#`, `~*.tmp`, `._*`, `.DS_Store`, `Thumbs.db`, `desktop.ini`; the
  administrator can change the list). With the content check on, such a file passes when its content is of an
  allowed type, or of no type the app knows and at most 1 MiB; with the check off, the name alone decides. A pattern
  ending in `*` still needs an extension the rule allows.
- Each rule either refuses a file that breaks it or only reports it. New rules refuse.
- A rule can be switched off, with the switch in its row of the settings page or in its editor. A switched-off rule
  judges and reports nothing: what is written into its folders passes as if the rule did not exist, and the app
  records nothing about it. It keeps its tag, its folders, its exempt administrators and its mode, and its preview
  still marks what it would refuse. Switching it on again does not judge what was written while it was off. Another
  rule on the same folder still applies.
- Switching a rule on or off, changing its mode and deleting it each write a warning to the Nextcloud log that names
  the rule and the administrator (kept unless `loglevel` is above 2).
- The settings page lists the rules in a table: name, mode, folders, exempt administrators, reports within the age
  limit (below), who created the rule, when and by whom its settings or its switch were last changed (adding or removing a
  folder does not count), and the switch. Each column sorts the table. A
  click on a rule's name opens its details and folders under its row, one rule at a time; the page's address names
  the open rule (`#rule-<id>`). A rule whose author is not recorded says "Not recorded". A deleted account is shown
  by its id.
- A rule can exempt administrators. It does not judge what Nextcloud writes as an exempt administrator into its
  folders, whatever writes as that account: its desktop or sync clients, a client holding one of its app passwords,
  an external app that acts as it, a Text session saved from its browser, a direct-editing session it opened,
  `occ trashbin:restore` for it, Nextcloud's filename-sanitizing job. An app that writes in the account's name for
  someone else, for a guest on one of its public links for example, makes such a write too. Such a write is neither
  refused nor reported, and the app records nothing about it: no row in the report list, no notification, no line
  in the log (other apps, such as Activity or the audit log, may still record it). It is meant for an account that
  converts files in place, such as a service that replaces a file's content with a CryptoCult container and renames
  it afterwards. Only an administrator can be exempt, and only while it is one: an account that has lost the right,
  or that writes from an address outside Nextcloud's `allowed_admin_ranges`, is judged like any other. Each change of
  a rule's exempt administrators writes a warning to the Nextcloud log (kept unless `loglevel` is above 2), and a
  deleted account leaves every rule.
- Files in the browser shows an exempt administrator a message when a file was accepted only because of the exemption,
  with the names of the file and the rule: after an upload, a new file, a rename, a move, a copy, a restore or a save
  in Text there, and only for rules that refuse files, not for those that only report. Several files give one message
  per rule with their number, a folder counts as one item, and a file is told once until the page is loaded again. A
  Files page that was open when the administrator was exempted has to be loaded again first. The message is all there
  is: nothing is recorded. The server sends it to Nextcloud's own pages (requests with
  `X-Requested-With: XMLHttpRequest`) in the header `X-CFU-Exempt` of the answer to the write; sync clients and other
  programs do not get it.
- A refusal over WebDAV answers 415 Unsupported Media Type with a message that names the file and the rule, for
  uploads (whole or in chunks, and through public links), overwrites, moves, copies, and restores from the trash or
  from versions. The answer carries the header `X-CFU-Rule: refused`, which tells it from a 415 of another app (an
  antivirus app, for example). A file of a bulk upload gets the message in the answer's list of files instead.
  Nextcloud's Files page shows that message for an upload (for a 403 it would show a fixed text), a move and a
  copy. After a refused upload it also shows a second message, "Unknown error during upload": Nextcloud's upload
  code reports the whole batch of the upload as failed, without the server's answer, and the server cannot change
  that. For a rename and a restore from the trash it shows its own text. A refused chunked upload loses its uploaded
  pieces. Other writers, such as apps that save through Nextcloud's files API, get
  `OCP\Files\ForbiddenException` with the same message.
- A chunked upload (the way the desktop client, the mobile apps and the Files page send large files) whose file name
  a rule refuses is refused when it starts, before any piece is uploaded, if the request that creates its upload
  folder names the file in its `Destination` header; that request gets the same 415. Going by their source code,
  the desktop client and the mobile apps name the file there and stop the upload when it is refused; the desktop
  client shows the message, the mobile apps an upload error of their own. Uploads from Nextcloud's web pages, which
  send `X-Requested-With: XMLHttpRequest` (the Files page, a public link's page), are refused only after their last
  piece: Nextcloud's uploader does not handle a refused start and would show the upload as running for ever. The
  content of a chunked upload is judged after its last piece, as is the name of one whose client does not name the
  file at the start. A client that goes on after a refused start and gets its upload folder another way (Nextcloud's
  `X-NC-WebDAV-Auto-Mkcol` header) is refused after its last piece, and the refusal is reported twice.
- A refusal is not an error of the server: the app logs it as a warning and keeps it out of Nextcloud's exception
  log. Nextcloud itself still logs an error for two routes, before the app's answer reaches it: an overwrite refused
  by its content, and a file of a bulk upload (the desktop client sends small files that way).
- Reports go to the Nextcloud log, to the administrators' notifications (grouped, can be switched off) and to a
  list on the admin settings page. A daily background job deletes the reports older than the age limit, 90 days
  unless an administrator sets another on the settings page (7 days to 2 years, or none) or on the command line:
  `occ config:app:set circletech_file_utils report_retention_days --value=30 --type=integer`. 0 means no limit:
  reports stay until an administrator deletes them, and the reports' table grows with every report.
  - A valid limit is a whole number of days from 0 to 36500 (100 years), as the page and the API take it. The
    command line checks less: `--type=integer` refuses a value that is no whole number, but it stores a negative
    number or one above 36500, and without `--type=integer` it stores any text while the app is disabled. A stored
    limit that is not valid deletes no report by age; the daily job writes a warning that says so, and the page
    says it under the list. A limit stored as text (`--type=string` while the app was disabled) makes Nextcloud
    refuse the command once the app is enabled ("stored as string but was requested as integer"): save a limit on
    the page, or remove the stored one first with `occ config:app:delete circletech_file_utils report_retention_days`.
  - The page shows a limit its list does not offer as the list's last choice, "Custom: 45 days", or "Custom:
    invalid value" for one that is not valid; the command line form is under the list.
  - A choice in the list takes effect with "Save"; "Saved" then shows beside it. A change on the page under which kept
    reports are older than the new limit first asks, with their number; on the command line it does not. After a
    count or save that failed, the choice stays for "Save" to try again; the browser asks before the page is left
    with a choice not saved.
  - A change made on the page and each deletion by the daily job write a warning to the Nextcloud log. The list
    and the counts on the page cover the reports within the limit.
- "Refresh" beside the heading of the reports reads the list and the counts again without loading the page: the
  filter, the place in the list and the chosen reports stay, as does a rule being edited.
- An administrator can delete reports sooner, on the settings page: those chosen in the list, or all that match the
  list's filter (a rule, also one deleted since, and "made before" a day). The page asks first, with the number of
  reports. Each deletion writes a warning to the Nextcloud log with the administrator, the number and the criteria;
  the reports' own lines in the log are not touched (both are written unless `loglevel` is above 2; how long the log
  keeps them is Nextcloud's log rotation). An empty list or a count of 0
  therefore says that no report is kept, not that no file broke a rule. Reports older than the age limit that wait for
  the daily job are neither listed nor deleted by hand.

What a rule does not do:
- It does not scan files that were already in the folder when the rule appeared.
- It does not look inside archives.
- It catches mislabelled files, not intent: a user who disguises a file on purpose (for example by adding the
  parts of another format to an archive) can get it past a ban. Types the app does not know are judged by name.
- A file whose content the check cannot decide on (damaged, cut short, or laid out unusually) is let through and
  reported, unless the rule is set to refuse such files.
- Where the storage cannot keep a temporary file beside the file (object storage as the primary storage), an
  overwrite that breaks a rule is reported, not refused, because the old content is already gone. Elsewhere an
  overwrite is checked before it replaces the file.
- On object storage, an existing file overwritten by an upload in pieces is judged by its name only: its new content
  is neither refused nor reported. Nextcloud takes large files in pieces this way when it has a distributed cache.
- A folder mounted below a tagged folder (another share, Team Folder or external storage) is not covered unless it
  carries the tag itself.
- A folder shared from another server is stored there, so the storage check never sees what is written to it. A
  rule on it judges only what reaches it through this server's WebDAV: uploads by their names, not their content,
  and moves and copies into it. The settings page does not take such a folder, and lists one that got the tag in
  Files or on the command line with that note.
- When a whole folder is moved or copied in, the content of its first 500 files is checked, within 30 seconds; after
  that only the names. A folder of more than 10,000 files is let through and reported.
- It does not judge what its exempt administrators write (see above). An account that is made an administrator
  again is exempt again on every rule that still lists it (the settings page lists such an account as not exempt,
  with a button that takes it off). An account removed outside Nextcloud, in LDAP for example, stays listed until
  Nextcloud deletes it.
- No message in Files is no proof that what an exempt administrator wrote fits the rule. A folder moved or copied in
  is checked for the message for about 5 seconds at most, within the limits above. A file on a storage that gives
  Nextcloud no way to jump within a file is judged for the message by its name only, whether it is uploaded there or
  arrives from there. Where many rules on one folder exempt the administrator, the message may leave some out. Pages of
  other apps, and online office apps whose server writes the file, show none.
- Another server of a cluster, or a server without a distributed cache, can apply a change of a rule up to a minute
  late, a withdrawn exemption included. A background-job process (`occ background-job:worker`, or a long cron run)
  keeps the rules and the administrator rights it has read until it ends.

Folders whose files a client encrypts into CryptoCult containers (stored as `.cedc` files):
- A rule that allows only some types refuses every encrypted file there unless it also allows the type "CryptoCult
  container" (or the extension `cedc`). A rule that bans that type does the same. A ban of ZIP files does not catch
  containers.
- A rule that allows only "CryptoCult container" refuses files whose names are not `.cedc`, so a document that
  reaches the folder unencrypted under its own name is refused, unless Nextcloud writes it as an exempt
  administrator. With the content check on, a file named `.cedc` must also be a ZIP whose directory lists
  `header.pgp`, the last entry of a container. A file the check cannot decide on
  (a ZIP cut short, for example) is let through and reported, unless the rule refuses such files. Empty files named
  `.cedc`, and small files of no type the app knows under the always-allowed names, also pass (see above). A whole
  folder moved in is checked within the limits above.
- That is protection in depth, not proof that the folder holds no plaintext. A container passes by its form: the
  check does not decrypt it, so a ZIP of plain files that also lists `header.pgp` passes too. Files that were in the
  folder before the rule are not checked.

The settings page uses an OCS API under `/ocs/v2.php/apps/circletech_file_utils/api/v1`, for administrators only
(send `OCS-APIRequest: true` and a JSON body). A client that manages rules can use it too:
- `GET /rules`: every rule, switched off or on, each with its settings, its folders, `exemptAccounts` (user ids),
  `exemptAccountDetails` (`id`, `name`, and `administrator`, false when the exemption no longer applies), `enabled`,
  `reports` (how many reports it has within the age limit), `createdAt` and `updatedAt` (Unix time), `createdBy`
  and `updatedBy` (user ids, null when not recorded, such as a change Nextcloud made when an account was deleted),
  and `createdByName` and `updatedByName` (display names, empty when the account no longer exists). The answer's
  `deletedRules` lists the rules deleted since that still have reports within the age limit: `id`, `name` (as their
  newest report gives it) and `reports`.
- `POST /rules`, `PUT /rules/{id}`: create or change a rule. A change gives every setting, except `exemptAccounts`
  and `enabled`. `exemptAccounts` left out or null keeps the list as it is; `[]` clears it. An id not yet on the rule
  must name an administrator, otherwise the answer is 400 with the reason; an id already on it stays when its
  account is no longer one (it is then not exempt). At most 50. `enabled` (true or false) left out or null keeps a
  rule as it is, and makes a new rule switched on; any other value is answered with 400. The answer is the rule,
  without its folders and its count of reports.
- `PUT /rules/{id}/enabled` with `{"enabled": true}` or `false`: switches the rule on or off. The answer is the rule,
  as for a change. A rule that already is in that state stays as it is and logs nothing.
- `DELETE /rules/{id}`.
- `POST /rules/{id}/folders` with either `path`, in the calling administrator's Files, or `fileId`, Nextcloud's file
  id (`oc:fileid`; for a Team Folder the file id of its root, which the Team Folders API calls `root_id`, not its
  `id`). Either way the folder must be one the calling administrator sees in their Files. The answer's `path` says
  what was tagged.
- `DELETE /rules/{id}/folders/{fileId}`.
- `GET /administrators`: the members of the group `admin` (`id`, `name`), at most 200. An administrator by a user
  backend outside that group is not listed, but a rule takes its id.
- `GET /violations` with `limit` (at most 200), `offset`, `ruleId`, `userId` and `before` (Unix time): the reports within
  the age limit, newest first, of that rule and user, made before that time.
- `GET /violations/summary` with `ruleId` and `before`, as above: `count`, how many of those reports there are, and
  `maxId`, the highest id among them (0 when none). `olderThanDays`, a whole number from 1 to 36500, counts only
  those made more than that many days ago by the server's clock (with `before` too: the earlier of both); another
  value is answered with 400. Any other field (`userId` included) is answered with 400.
- `POST /violations/delete` with a JSON body in one of two forms. `{"ids": [...]}`: these reports, 1 to 200 ids;
  ids that are gone already, or of reports older than the age limit, are skipped. `{"maxId": ..., "count": ..., "ruleId": ..., "before": ...}`, every key
  given, `ruleId` and `before` null for any rule and any time: the reports within the age limit that match, with an
  id up to `maxId`, as the summary gave them; when more match than `count`, the answer is 409 and nothing is
  deleted. Any other body, a value of another type (a string, a decimal) or a field of neither form included, is
  answered with 400 and deletes nothing. The answer's `deleted` is the number deleted. Each deletion writes a warning to the Nextcloud log.
- `GET /settings` gives the age limit of the reports as `reportRetentionDays` (0: no limit), and
  `reportRetentionInvalid`: true when the stored limit is not valid, which deletes no report by age
  (`reportRetentionDays` is 0 then). `PUT /settings` with `{"reportRetentionDays": 30}` sets it, 0 to 36500;
  null leaves it as it is. Another value or type is answered with 400 and changes nothing. The answer is the
  settings as `GET /settings` gives them.

### Folder tails

One request returns the last bytes of every file with a given extension in a folder. It is meant for clients whose
files keep an index at their end, so they need not ask for each file separately.

```
GET /ocs/v2.php/apps/circletech_file_utils/api/v1/tails?path=Projects&extension=cedc&bytes=65536&after=0
OCS-APIRequest: true
```

- `path` is a folder in the user's files; empty or `/` is the user's root folder. Its subfolders are not read.
- `extension` is matched without regard to case, and is given without the dot.
- `bytes` is at most 4 MiB; 64 KiB when not given.
- `ids` (optional) names the files wanted, by file id, at most 200, separated by commas. The answer then lists only
  those, and `missing` lists the ids that are not such a file of the folder. An empty `ids=` asks for no file.
- The answer lists the matching files ordered by file id. Each file has `id`, `name`, `etag` (as WebDAV lists it,
  without quotes), `size`, `mtime`, `offset` (0 when the whole file is returned), `length` and `data` (base64).
- A file that cannot be read has an `error` instead of the bytes:
  - `download-forbidden`: shared without the right to download;
  - `locked`;
  - `changed`: changed while being read;
  - `gone`: Nextcloud lists the file, but its storage does not have it;
  - `not-seekable`;
  - `read-failed`.
- At most 200 files and 16 MiB of tail bytes come in one answer, read within about 25 seconds. When more remain,
  `next` holds the id to pass as `after` for the next page; otherwise it is null.
- Each file is locked for reading while its size, ETag and tail are read, so the three belong together. Where the
  storage reports another size than Nextcloud records (a write that broke off), Nextcloud's record is refreshed
  from the storage first, after the access check, as a WebDAV download does.

### Range hash

The server computes a hash of a byte range of a file: QuickXorHash (the hash OneDrive uses), SHA-256 or SHA-1. A
client can check a large file on the server without downloading it.

```
GET /ocs/v2.php/apps/circletech_file_utils/api/v1/hash?path=Projects/big.bin&algo=quickxor&offset=0&length=1048576
OCS-APIRequest: true
```

- Without `length`, the hash runs to the end of the file.
- The answer has `algorithm`, `offset`, `length` (the bytes actually hashed), `complete`, `hash` (base64 for
  QuickXorHash, lower-case hex for SHA), `etag` and `size`.
- A request stops reading after 25 seconds, below the 60 seconds that proxies commonly allow. It then answers `complete: false` and the hash of the bytes it reached.
  The client continues with a request from `offset + length`.
- The range is hashed as data of its own. A client therefore joins the QuickXorHash digests of consecutive ranges,
  which this hash allows. SHA digests cannot be joined: ask for ranges that finish within the time.
- While a hash runs, the file is locked for reading: it can be read, but a delete, move or overwrite of it is
  refused, usually with 423 Locked.
- Each user runs one hash at a time; a second request gets 429 with `Retry-After`.
- The record is checked against the storage and refreshed as for tails.
- Other answers: 403 for a file shared without the right to download, 416 for a range past the end, 409 when the
  file changed while being read, and 503 when Nextcloud lists the file but its storage does not have it (as a
  WebDAV download answers then).

Both features can be switched off on the admin settings page. The capability `circletech_file_utils` lists the
features that are on, with their limits. Switched off, each answers 403 with the header `X-CFU-Feature: off` and
`error` "off" in the answer's data (`ocs.data.error`, with the message beside it). Their other 403 answers (a folder
the user may not read, a file shared without the right to download) have no such header.

What both features do not promise:
- **Treat the ETag and the size together as the version of a file.** When a file changes within the same second as
  its last recorded write (a write that broke off, or a change made outside Nextcloud), Nextcloud records the new
  size but keeps the old ETag. Both features answer what Nextcloud records.
- A change that keeps the size (made outside Nextcloud, or a write that broke off) is noticed only as far as
  Nextcloud's own change check notices it, under the `filesystem_check_changes` setting (never, by default). Until
  then a download, the tails and the hash all give the new bytes under the old ETag.
- On object storage as the primary storage, Nextcloud reports sizes from its own records, so a write that broke off
  cannot be noticed.
- Without file locking (`filelocking.enabled` false), nothing keeps a file from changing while it is read, and the
  one-hash-per-user limit does not apply.
- With the database lock provider (no Redis or other memory cache configured for locking), Nextcloud keeps read
  locks until the request ends, so the files of a tails page stay locked against writes for as long as the page
  takes, up to about 25 seconds.
- Nextcloud itself, 35.0.3 for example, refuses a rename of a locked file within its folder with 500 instead of 423,
  unless it has the fix of its [pull request 66756](https://github.com/nextcloud/server/pull/66756).

### Compose

A client builds a new version of a file from byte ranges of the current version plus a few uploaded bytes, for
example to change the end of a large file without uploading all of it again.

```
PATCH /remote.php/dav/files/<user>/<path>
Content-Type: application/vnd.circletech.compose
If-Match: "<ETag>"
X-CFU-Expected-Size: <the size the client saw>
X-CFU-Compose: old:0-374671037,new:0-25411
X-OC-Mtime: <unix time>                      (optional)
Content-Length: <body length>
```

- `X-CFU-Compose` lists the ranges of the new file in order, with inclusive ends: `old` ranges from the current
  file, `new` ranges from the request body.
  - `old` ranges ascend and do not overlap.
  - `new` ranges follow each other from byte 0 and take the whole body.
  - At most 64 ranges; the body at most 16 MiB. The capability gives both limits.
- `If-Match` must be the ETag of the file, in quotes, and `X-CFU-Expected-Size` its size. Every compose gives the
  file a new ETag, also within the same second, so a client that lost an answer (a timeout) asks for the ETag
  again. A blind retry fails safely: with 429 or 423 while the first request still runs, with 412 after it.
- `X-OC-Mtime`, when given, is read as for an upload: a Unix time later than the first day of 1970; a decimal
  value is cut to whole seconds.
- The new file is written as a part file beside the old one and moved onto it only when complete, as an upload
  is: the file keeps its id and shares, and the folder rules judge the new content at the move. Until the move the
  old file is only read; the move replaces it as an upload's move does.
- Before the move, the versions app keeps the previous content as a version, as for an upload. The administrator
  can switch that off for compose on the admin settings page.
- One compose per user and one per file run at a time.
- The answer is 204 with `ETag`, `OC-ETag` and `OC-FileId`, and `X-OC-MTime: accepted` when `X-OC-Mtime` was set.
- Other answers:
  - 400: a header is missing or malformed, the body is over the limit or of another length than the ranges say;
  - 403 with `X-CFU-Refused`: compose does not work for this file; the client uploads it whole instead. Reasons:
    - `storage`: not local storage, a share of a single file (the part file cannot go beside it), or the server
      keeps part files outside the storage (`part_file_in_storage`);
    - `encrypted`: server-side encryption is on;
    - `e2ee`: the file is in an end-to-end encrypted folder;
    - `permissions`: the user may not both create and delete files in the folder, for example in a shared folder
      without the right to delete;
    - `locking`: file locking is off on the server;
    - `container`: see below;
  - 403 without `X-CFU-Refused`: the user may not change or read the file;
  - 415 with `X-CFU-Rule: refused`: a folder rule refused the new content (the message names the file and the
    rule). Unlike the reasons of `X-CFU-Refused`, it is no cue to upload the whole file instead: the rule judges
    that upload too;
  - 409: the file has another size than `X-CFU-Expected-Size`, or changed while it was being read, also by a
    program outside Nextcloud;
  - 412: the ETag does not match;
  - 416: an `old` range ends past the end of the file;
  - 423: the file is locked, for example by a running download, or another compose of it is running;
  - 429 with `Retry-After`: another compose of the same user is running;
  - 507: not enough space or quota for the new file;
  - 501 with `X-CFU-Feature: off`: compose is switched off;
  - errors of a storage or of another app answer as they do for an upload, for example 415 when an antivirus app
    refuses the content, or 503 when the storage is not available.
- **CryptoCult containers.** When the current file has the form of a CryptoCult container, the first range must be
  `old`, start at 0 and keep everything before its `header.pgp` entry. A compose can then rewrite the container's
  header and directory, but not move or replace its data. A container whose `header.pgp` is not its last entry is
  refused with `container`. The check knows the layouts CryptoCult writes: a file with other bytes after the ZIP
  than the padding CryptoCult adds is not recognised as a container.

What compose does not promise:
- Version 1 works on local storage only: the server's data folder, Team Folders kept there, and local external
  storage.
- The quota and free space are checked against the whole new size, as for an upload.
- A request that was killed (a crash, a restart) keeps its locks until they expire: `filelocking.ttl` after they
  were last taken, and only once Nextcloud's lock cleanup job has run. Until then the file refuses changes (423; a
  rename within its folder can get 500, as with the hash), its folder cannot be renamed or deleted, and the user's
  composes get 429. With the database lock provider, every
  read of the file takes its lock again, and every read of anything in its folders takes theirs, which keeps them
  from expiring. Nextcloud does the same after any killed request.
- A part file left by a killed request is removed by an hourly job, once it is older than `filelocking.ttl` plus an
  hour and no compose of the user is running. The job logs a warning and leaves the part file when:
  - its folder was renamed, deleted or unshared since: the job no longer finds it;
  - Nextcloud still lists the file it was to replace but the storage no longer has it (the request died in the
    move): the part file may hold the only copy;
  - it still cannot remove it after a week, for example where the user lost the right to delete.
- In a Team Folder with advanced permissions, a file whose own rule allows deleting while its folder's does not
  passes the check for `permissions`; a part file such a compose cannot remove stays for the hourly job, which gives
  it up after a week.
- The move replaces the file as an upload's move does: on local storage it removes the old file, then renames the
  part file. If the rename fails, or the process dies between the two, the new content stays in the part file,
  and the log names it.
- With versions switched off for compose, a file that has no version record (one that Nextcloud found by a scan)
  makes the versions app log an error at each compose. Apps that listen for the write after it, such as the audit
  log or Text, may then not be told of the write. The compose itself succeeds. Nextcloud's own rule
  "Block versioning" causes the same.
- A compose answers only when its copy is done. nginx waits 60 seconds for PHP's answer unless
  `fastcgi_read_timeout` says otherwise, then answers 504 while PHP goes on and finishes the compose; until it ends,
  the account's next compose gets 429. Where large files are composed, raise that limit, for example to
  `fastcgi_read_timeout 300s;`, and the same limit of any proxy in front of the server. A 5 GiB compose can take
  more than a minute on a busy server.

For client authors:
- Take the new ETag from the 204; it cannot be derived from the content or the time.
- After a lost answer, a timeout or a 5xx other than 507, read the file's ETag and size again before anything else:
  the file may already be the new one.
- Run one compose at a time per account, also across devices. A 429 that lasts can mean a killed request of the
  user's whose lock has not expired yet: after a few tries, upload the file whole.
- `encrypted`, `locking`, and `storage` for `part_file_in_storage`, hold for the whole server, but the capability
  still offers compose; a client may remember them until it signs in again.
- After a failed move the file can be missing while Nextcloud still lists it; uploading it whole repairs it.

### Kraken Sandbox marks

Kraken, an administration tool by CircleTech, keeps Team Folders for training, Sandboxes, whose contents can be
deleted for good at any time. It puts a restricted system tag on the folder of each and stores the tag's id in this
app. The app then warns everyone who works there:

- In Files, the folder of a Sandbox carries a badge, "Training Sandbox", beside its tags. Nextcloud draws such marks
  in the list only: not in grid view, the folder tree or the folder dialog.
- In the Sandbox and in every folder below it, a banner above the list says "Training Sandbox: everything here can be
  deleted for good at any time." A screen reader is told once, on entering the Sandbox.
- Shared with a user or a group, a Sandbox's folder carries the badge there too, and a folder shared out of a Sandbox
  shows the banner. So do a public link and a file drop into one, after their password.
- No mark: a single file shared or linked on its own (its page has no list), grid view, the folder tree, the folder
  dialog, the trash and versions, and a share to another server.

What makes a Sandbox:
- A folder is a Sandbox when it is a Team Folder's own folder and carries the stored tag. The tag on any other folder
  marks nothing.
- The tag counts only while it is restricted (visible to users, assignable by administrators only) and no group may
  assign it. Otherwise the settings page says why it marks nothing.
- The app never makes a folder a Sandbox or stops it being one: Kraken does, with the tag. The app itself deletes
  nothing; a tag stored by hand, without Kraken, only shows the warning.
- The app reads at most the first 1000 files and folders that carry the tag. Kraken puts it on one folder per Team;
  should it be on more, the daily job writes a warning, as some Sandboxes may then go unmarked.

No folder rule may use the stored tag. A new rule on it is refused, by the tag's id or by its name. A rule can still
come to use it: when the id is stored on the command line, or when the rule is created at the moment Kraken stores the
id. Such a rule keeps its folders: none can be added or removed. The settings page and the daily job then say to
delete the rule, or to take the tag off its folders, which also ends the Sandbox there.

The stored setting is `sandbox_tag_id`, a whole number from 1 to 4294967295. Any other value (text, 0, a larger
number) marks nothing and guards no rule: the settings page shows it as not valid, and a daily job writes a warning
to the Nextcloud log. The id of a tag that no longer exists marks nothing either, with the same page note and
warning. To remove the stored value (Kraken does it through the API when it leaves the server):

```
occ config:app:delete circletech_file_utils sandbox_tag_id
```

The API, for administrators (OCS, under `ocs/v2.php/apps/circletech_file_utils/api/v1`):
- `GET /sandbox`: `tagId`, `tagName`, `valid`, `honoured`, `reason` (null when honoured; else `none`, `invalid`,
  `missing`, `not_restricted` or `groups`), `stored` (the stored text of a value that is not valid), `ruleId` and
  `ruleName` (a folder rule that uses the tag).
- `PUT /sandbox` with `{"tagId": <id>}`: 200 with the same fields, also for the id already stored. A refusal stores
  nothing: 400 for anything but a whole number from 1 to 4294967295, 404 for an id that names no tag, 409 with
  `reason: "rule_uses_tag"`, `ruleId`, `ruleName` and `message` for a tag that a folder rule uses.
- `DELETE /sandbox`: 200; nothing stored.
- The rules API refuses the stored tag with 409 and `reason: "sandbox_tag"`: a new rule on it, and a folder added to
  or removed from a rule that uses it.

## Capability

The capability `circletech_file_utils` lists the features that are switched on (`folder_filter`, `tails`,
`range_hash`, `compose`), each with a `version` and its limits. A feature's `version` rises only for a change that
breaks clients written for the previous version. Additions that such clients can ignore, such as a new header or a
new field in an answer, keep the version. A client can therefore use a feature when it knows that version, and
leave it alone otherwise. The capability's own `version` follows the same rule for its layout.

Besides its `version`, `folder_filter` announces parts of the rules API with flags:
- `exempt_accounts: true`: the rules API takes exempt administrators, and folders given by their file id;
- `rule_switch: true`: a rule can be switched off, and the rules API takes and gives `enabled`, its authors and its
  count of reports;
- `report_delete: true`: the API has `GET /violations/summary` and `POST /violations/delete`, `GET /violations` takes
  `before`, and `GET /rules` gives `deletedRules`.

The capability also carries `sandbox` with a `version` (1): the Sandbox API of the Kraken Sandbox marks, there
whether a tag is stored or not. `GET /rules` gives `sandboxTag: true` for a rule that uses the stored tag.

Folder tails, Range hash and Compose, switched off, answer with the header `X-CFU-Feature: off` (see their sections),
so a client that called one of them before reading the capability again can tell that answer from a refusal. The mark
is on the feature's own answer only: what Nextcloud answers before the request reaches the feature (a 412 for an
outdated ETag, a 401, maintenance mode) has none. The folder filter has no such mark: switched off, it refuses nothing.

## Translations

The interface and the App Store texts are translated into Arabic, Bulgarian, Chinese (Simplified, and Traditional
for Hong Kong and Taiwan), Czech, Danish, Dutch, Estonian, Finnish, French, German (informal and formal), Greek,
Hungarian, Indonesian, Italian, Japanese, Korean, Lithuanian, Norwegian Bokmål, Polish, Portuguese (Brazil and
Portugal), Romanian, Russian, Slovak, Slovenian, Spanish (Spain and Mexico), Swedish, Turkish, Ukrainian and
Vietnamese.

They are machine translations (DeepL); the Czech and Slovak ones have been read through and corrected. Where
Nextcloud itself translates the name of a file type or the words Cancel, Edit, Save and Name, the app uses Nextcloud's
translation, so that it says them as Nextcloud does. The names of the features (Compose,
Folder tails, Range hash) stay in English, as do "Kraken" and "Sandbox", the words Kraken's own interface uses. The app's name keeps "CircleTech" and translates the rest, as Nextcloud's
own apps do (Czech: "CircleTech – nástroje pro soubory"); in a sentence it stands beside the word for "app", which
carries the grammar. In the list of apps, Nextcloud matches the languages of `appinfo/info.xml` to the user's
language code exactly or by its part before `_`, while the App Store writes regional codes with a hyphen (`es-mx`,
`pt-br`, `zh-hans`, `zh-hant`) and has none for formal German. There Chinese shows the English name, summary and
description, and Mexican Spanish, Brazilian Portuguese and formal German show those of Spain, Portugal and informal
German, while the settings and the app's page show the translated name.

Corrections are welcome: change the `msgstr` lines in `translationfiles/<language>/circletech_file_utils.po`, keep
placeholders such as `%s`, `%1$s`, `%n` and `{name}` as they are, and send a pull request. The files in `l10n/` are
generated from the `.po` files; a translation changed by hand is kept when the texts are translated again.

## Requirements

Nextcloud 35, on 64-bit PHP.

## Installation

Until the app is in the App Store: copy this folder into an apps directory of the server under the name
`circletech_file_utils`, then run `occ app:enable circletech_file_utils`. A copy of `main` can differ from the
release of its version, and Nextcloud does not offer that release as an update to it.

## Tests

The content checks run without Nextcloud (PHP 8.1 or later):

```
php tests/standalone/check_test.php [--samples <folder>] [<container.cedc> ...]
php tests/standalone/quickxor_test.php [<file to time>]
php tests/standalone/range_test.php
php tests/standalone/compose_test.php
php tests/standalone/l10n_test.php
php tests/standalone/settings_test.php
php tests/standalone/sandbox_test.php
php tests/standalone/exempt_notes_test.php
```

`tests/standalone/make_samples.ps1` generates the sample files on a Windows PC with Microsoft Office and 7-Zip.

Each test prints one line per check: `ok` or `FAIL`, the check's name and a message, separated by tabs. It ends with a
line that starts with `END` and gives the counts, and exits with the number of failed checks
(`tests/standalone/report.php` describes the format).

## Building the Files script

`js/files.js`, which shows the Kraken Sandbox marks in Files, is built from `src/files.js` with Node.js 24, and the
built file is part of the app:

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
