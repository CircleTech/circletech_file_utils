<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# For client developers

[Back to the README](../README.md)

The exact facts for programs that talk to the app. What each tool is for is on its page:
[Folder file-type rules](folder-rules.md), [Folder tails](folder-tails.md), [Range hash](range-hash.md),
[Compose](compose.md), [Kraken Sandbox marks](sandbox-marks.md).

The OCS requests below go to `/ocs/v2.php/apps/circletech_file_utils/api/v1`, with the header `OCS-APIRequest: true`,
and `Accept: application/json` for JSON (the default is XML). Their answers are in `ocs.data`.

## Capability

The capability `circletech_file_utils` lists the tools that are switched on. `sandbox` has no switch and is always
there. With all four tools on:

```json
"circletech_file_utils": {
  "version": 1,
  "sandbox": { "version": 1 },
  "folder_filter": { "version": 1, "exempt_accounts": true, "rule_switch": true, "report_delete": true },
  "tails": {
    "version": 1, "max_files": 200, "max_tail_bytes": 4194304, "max_answer_bytes": 16777216,
    "max_ids": 200, "max_seconds": 25
  },
  "range_hash": { "version": 1, "algorithms": ["quickxor", "sha256", "sha1"], "max_seconds": 25 },
  "compose": {
    "version": 1, "content_type": "application/vnd.circletech.compose", "max_upload_bytes": 16777216,
    "max_ranges": 64
  }
}
```

- A tool's `version` rises only for a change that breaks clients written for the previous version. Additions that such
  clients can ignore, such as a new header or a new field in an answer, keep it. A client can therefore use a tool
  when it knows that version, and leave it alone otherwise. The capability's own `version` follows the same rule for
  its layout.
- `exempt_accounts`: the rules API takes exempt administrators, and folders given by their file id.
- `rule_switch`: a rule can be switched off, and the rules API takes and gives `enabled`, its authors and its count of
  reports.
- `report_delete`: the API has `GET /violations/summary` and `POST /violations/delete`, `GET /violations` takes
  `before`, and `GET /rules` gives `deletedRules`.
- Folder tails, Range hash and Compose, switched off, answer with the header `X-CFU-Feature: off`, so a client that
  called one of them before reading the capability again can tell that answer from a refusal. The header is on the
  tool's own answer only: what Nextcloud answers before the request reaches the tool (a 412 for an outdated ETag, a
  401, maintenance mode) has none. The folder rules have no such mark: switched off, they refuse nothing.

## Folder tails

```
GET /tails?path=Projects&extension=cedc&bytes=65536&after=0
```

| Parameter | Meaning |
|---|---|
| `path` | A folder in the user's files; empty or `/` is the root folder. Its subfolders are not read. |
| `extension` | Given without the dot, matched without regard to case |
| `bytes` | The bytes wanted from the end of each file: at most 4 MiB; 64 KiB when not given |
| `ids` | Optional: the files wanted, by file id, at most 200, separated by commas. An empty `ids=` asks for no file. |
| `after` | Optional: only files with a higher file id |

The answer has `files`, ordered by file id, and `next`: the id to pass as `after` for the next page, or null. With
`ids` it also has `missing`, the ids that are not such a file of the folder. A page holds at most 200 files and 16 MiB
of tail bytes, read within about 25 seconds.

Each file has `id`, `name`, `etag` (as WebDAV lists it, without quotes), `size`, `mtime`, `offset` (0 when the whole
file is returned), `length` and `data` (base64). A file that cannot be read has an `error` instead of the bytes:
`download-forbidden` (shared without the right to download, where "Allow users to preview files even if download is
disabled" is off: the rule of a WebDAV download), `locked`, `changed` (changed while being read), `gone` (Nextcloud
lists the file, but its storage does not have it), `not-seekable` or `read-failed`.

Switched off, the request answers 403 with `X-CFU-Feature: off`, and `ocs.data.error` is `off`, with a message beside
it. A 403 without that header: the user may not read the folder. A missing or malformed parameter, or a path that is
not a folder, answers 400 (the extension is 1 to 32 letters, digits, `_` or `-`); nothing at the path, 404.

## Range hash

```
GET /hash?path=Projects/big.bin&algo=quickxor&offset=0&length=1048576
```

`algo` is `quickxor`, `sha256` or `sha1`. Without `offset` the range starts at 0; without `length` it runs to the end
of the file.

The answer has `algorithm`, `offset`, `length` (the bytes actually hashed), `complete` (false when the request stopped
after 25 seconds: continue from `offset + length`), `hash` (base64 for QuickXorHash, lower-case hex for SHA), `etag`
and `size`. Each range is hashed as data of its own: the QuickXorHash digests of consecutive ranges can be joined,
given each range's length (`joinQuickXor()` in [`range_test.php`](../tests/standalone/range_test.php)); SHA digests
cannot.

An `error` is in `ocs.data.error`, with a message beside it.

| Status | `error` | When |
|---|---|---|
| 400 | | A parameter is missing or malformed, or the path is not a file |
| 403 with `X-CFU-Feature: off` | `off` | Switched off |
| 403 | | The file is shared without the right to download, and "Allow users to preview files even if download is disabled" is off (the rule of a WebDAV download) |
| 404 | | Nothing at this path |
| 409 | `changed` | The file changed while it was being read |
| 416 | `range` | The range ends past the end of the file; the data also has `size` and `etag` |
| 423 | `locked` | The file is being changed |
| 429 with `Retry-After` | `busy` | Another hash of the same user is running |
| 500 | `read-failed` | The file could not be read |
| 501 | `not-seekable` | The storage cannot read from the middle of a file |
| 503 | `gone` | Nextcloud lists the file, but its storage does not have it (as a WebDAV download answers then) |

## What the ETag and the size tell

Folder tails and Range hash answer what Nextcloud records, with the file locked for reading while they read it.

- Treat the ETag and the size together as the version of a file. When a file changes within the same second as its
  last recorded write (a write that broke off, or a change made outside Nextcloud), Nextcloud records the new size but
  keeps the old ETag.
- Where the storage reports another size than Nextcloud records (a write that broke off), Nextcloud's record is
  refreshed from the storage first, as a WebDAV download does.
- A change that keeps the size (made outside Nextcloud, or by a write that broke off) is noticed only as far as
  Nextcloud's own change check notices it, under the `filesystem_check_changes` setting (never, by default). Until
  then the answer gives the new bytes under the old ETag, as a download does.
- On object storage as the primary storage, a write that broke off cannot be noticed.
- Without file locking (`filelocking.enabled` false), nothing keeps a file from changing while it is read, and the
  limit of one hash per user does not apply.
- Nextcloud itself, 35.0.3 for example, refuses a rename of a locked file within its folder with 500 instead of 423,
  unless it has the fix of its [pull request 66756](https://github.com/nextcloud/server/pull/66756).

## Compose

```
PATCH /remote.php/dav/files/<user>/<path>
Content-Type: application/vnd.circletech.compose
If-Match: "<ETag>"
X-CFU-Expected-Size: <the size the client saw>
X-CFU-Compose: old:0-374671037,new:0-25411
X-OC-Mtime: <unix time>                      (optional)
Content-Length: <body length>
```

- `X-CFU-Compose` lists the ranges of the new file in order, with inclusive ends: `old` ranges from the current file,
  `new` ranges from the request body. `old` ranges ascend and do not overlap. `new` ranges follow each other from byte
  0 and take the whole body. At most 64 ranges; the body at most 16 MiB.
- `If-Match` must be the ETag of the file, in quotes, and `X-CFU-Expected-Size` its size.
- `X-OC-Mtime` is read as for an upload: a Unix time later than the first day of 1970; a decimal value is cut to whole
  seconds.
- A file that has the form of a CryptoCult container: the first range must be `old`, start at 0 and keep everything
  before its `header.pgp` entry. A container whose `header.pgp` is not its last entry is refused. The check knows the
  layouts CryptoCult writes: a file with other bytes after the ZIP than the padding CryptoCult adds is not recognised
  as a container.

| Status | When |
|---|---|
| 204 | Done; with `ETag`, `OC-ETag` and `OC-FileId`, and `X-OC-MTime: accepted` when `X-OC-Mtime` was set |
| 400 | A header is missing or malformed, or the body is over the limit or of another length than the ranges say |
| 403 with `X-CFU-Refused` | Compose does not work for this file (reasons below); upload it whole |
| 403 | The user may not change or read the file |
| 409 | The file has another size than `X-CFU-Expected-Size`, or changed while it was being read, also by a program outside Nextcloud |
| 412 | The ETag does not match |
| 415 with `X-CFU-Rule: refused` | A folder rule refused the new content; it judges a whole upload too |
| 416 | An `old` range ends past the end of the file |
| 423 | The file is locked, for example by a running download, or another compose of it is running |
| 429 with `Retry-After` | Another compose of the same user is running |
| 501 with `X-CFU-Feature: off` | Switched off |
| 507 | Not enough space or quota for the new file |

Errors of a storage or of another app answer as they do for an upload, for example 415 when an antivirus app refuses
the content, or 503 when the storage is not available.

| `X-CFU-Refused` | Reason |
|---|---|
| `storage` | Not local storage, a share of a single file (the part file cannot go beside it), or the server keeps part files outside the storage (`part_file_in_storage`) |
| `encrypted` | Server-side encryption is on |
| `e2ee` | The file is in an end-to-end encrypted folder |
| `permissions` | The user may not both create and delete files in the folder, for example in a shared folder without the right to delete |
| `locking` | File locking is off on the server |
| `container` | The container rule above |

`encrypted`, `locking`, and `storage` for `part_file_in_storage`, hold for the whole server, but the capability still
offers Compose; a client may remember them until it signs in again.

## Folder rules

### What a refusal looks like

- Over WebDAV: 415 Unsupported Media Type with a message that names the file and the rule, and the header
  `X-CFU-Rule: refused`, which tells it from a 415 of another app (an antivirus app, for example).
- A file of a bulk upload gets the message in the answer's list of files instead.
- A chunked upload whose file name a rule refuses is refused when it starts, before any piece is uploaded, if the
  request that creates its upload folder names the file in its `Destination` header; that request gets the same 415.
  Going by their source code, the desktop client and the mobile apps name the file there and stop the upload when it
  is refused.
- Uploads from Nextcloud's web pages, which send `X-Requested-With: XMLHttpRequest`, are refused only after their last
  piece.
- The content of a chunked upload is judged after its last piece, as is the name of one whose client does not name the
  file at the start. A refused chunked upload loses its uploaded pieces. A client that goes on after a refused start
  and gets its upload folder another way (Nextcloud's `X-NC-WebDAV-Auto-Mkcol` header) is refused after its last
  piece, and the refusal is reported twice.
- Other writers, such as apps that save through Nextcloud's files API, get `OCP\Files\ForbiddenException` with the
  same message.
- The message for an exempt administrator is in the header `X-CFU-Exempt` of the answer to the write, sent only to
  Nextcloud's own pages (requests with `X-Requested-With: XMLHttpRequest`).

### Rules API

For administrators only, with a JSON body. The settings page uses it.

- `GET /rules`: every rule, switched off or on, each with its settings, its folders, `exemptAccounts` (user ids),
  `exemptAccountDetails` (`id`, `name`, and `administrator`, false when the exemption no longer applies), `enabled`,
  `reports` (how many it has within the age limit), `createdAt` and `updatedAt` (Unix time), `createdBy` and
  `updatedBy` (user ids, null when not recorded, such as a change Nextcloud made when an account was deleted),
  `createdByName` and `updatedByName` (display names, empty when the account no longer exists), and `sandboxTag` (true
  for a rule that uses the stored Sandbox tag). `deletedRules` lists the rules deleted since that still have reports
  within the age limit: `id`, `name` (as their newest report gives it) and `reports`.
- `POST /rules`, `PUT /rules/{id}`: create or change a rule. A change gives every setting, except `exemptAccounts` and
  `enabled`: left out or null, they stay as they are. The answer is the rule, without its folders and its count of
  reports.
- A rule's settings: `name` (at most 200 characters), `list` (`allow` or `deny`), `kinds` (ids from `GET /kinds`),
  `extensions` (further extensions, judged by name), `contentCheck`, `refuseCannotTell`, `alwaysAllowed` (name
  patterns; null for the default list) and `mode` (`enforce` or `report`). `POST /rules` also takes `tagId` (a
  restricted tag) or `tagName`; without either the tag is named after the rule. A restricted tag of that name is used,
  or created when there is none. It answers 201.
- `exemptAccounts`: `[]` clears the list. An id not yet on the rule must name an administrator, otherwise the answer
  is 400 with the reason; an id already on it stays when its account is no longer one (it is then not exempt). A rule
  takes at most 50 ids.
- `enabled` is true or false; any other value is answered with 400. Left out or null, it makes a new rule switched on.
- `PUT /rules/{id}/enabled` with `{"enabled": true}` or `false`: switches the rule on or off and answers as a change
  does. A rule that already is in that state stays as it is and logs nothing.
- `DELETE /rules/{id}`.
- `POST /rules/{id}/folders` with either `path`, in the calling administrator's Files, or `fileId`, Nextcloud's file
  id (`oc:fileid`; for a Team Folder the file id of its root, which the Team Folders API calls `root_id`, not its
  `id`). Either way the folder must be one the calling administrator sees in their Files. The answer's `path` says
  what was tagged.
- `DELETE /rules/{id}/folders/{fileId}`.
- `GET /rules` also gives each rule's `mark`, the mark it gives its folders in Files: `containers` (the CryptoCult
  mark), `types` (a filter) or null; and `markWhy`, null or why: `off` (switched off), `report` (it only reports),
  `tag` (its tag is no longer restricted: hidden from users, or assignable by users or by a group), or for `types` on
  a rule that accepts only containers, what lets other files in: `names_only` (no content check),
  `more_always_allowed` (more than the default always-accepted patterns).
- The stored Sandbox tag is refused with 409 and `reason: "sandbox_tag"`: a new rule on it, and a folder added to or
  removed from a rule that uses it.
- `GET /administrators`: the members of the group `admin` (`id`, `name`), at most 200. An administrator by a user
  backend outside that group is not listed, but a rule takes its id.
- `GET /violations` with `limit` (at most 200), `offset`, `ruleId`, `userId` and `before` (Unix time): the reports
  within the age limit, newest first, of that rule and user, made before that time.
- `GET /violations/summary` with `ruleId` and `before`: `count`, how many of those reports there are, and `maxId`, the
  highest id among them (0 when none). `olderThanDays`, a whole number from 1 to 36500, counts only those made more
  than that many days ago by the server's clock (with `before` too: the earlier of both). Another value, or any other
  field (`userId` included), is answered with 400.
- `POST /violations/delete` takes one of two bodies and answers `deleted`, the number deleted. Any other body, key or
  value type (a string, a decimal) is answered with 400 and deletes nothing. Each deletion writes a warning to the
  Nextcloud log.
  - `{"ids": [...]}`: these reports, 1 to 200 ids. Ids that are gone, or of reports older than the age limit, are
    skipped.
  - `{"maxId": ..., "count": ..., "ruleId": ..., "before": ...}`, every key given: the reports the summary counted
    (`ruleId` and `before` null for any rule and any time). When more match than `count`, the answer is 409 and
    nothing is deleted.
- `GET /settings` gives the age limit of the reports as `reportRetentionDays` (0: no limit), and
  `reportRetentionInvalid`: true when the stored limit is not valid, which deletes no report by age
  (`reportRetentionDays` is 0 then). `PUT /settings` with `{"reportRetentionDays": 30}` sets it, 0 to 36500; null
  leaves it as it is. Another value or type is answered with 400 and changes nothing. They also give and take
  `features` (`folder_filter`, `tails`, `range_hash`, `compose`: true or false), `notifyAdmins` and
  `composeStoresVersion`. The answer is the settings.

### A folder's mark

The WebDAV property `{http://nextcloud.org/ns}circletech-folder-rule` of a folder, given when a client asks for it
(PROPFIND, SEARCH, REPORT), says which mark Files shows on it ([Marks in Files](folder-rules.md#marks-in-files)):
`containers` or `types`, absent when none and on files. It describes the form of the rules over the folder, as the
account that asks sees them (a Team Folder's advanced permissions can give one account the filter where another sees
the CryptoCult mark), not what the folder holds. It is given while the folder rules are switched on, through the
WebDAV endpoint of accounts, not through public links.

`{http://nextcloud.org/ns}circletech-folder-rules`, beside it, names the rules that give the mark, for the box Files
shows on the folder: a JSON list of objects with `name`, `list` (`allow` or `deny`), `containers` (true for a rule that
accepts only CryptoCult containers, in the strict form that earns the CryptoCult mark) and `types` (the type names in
the language of the account that asks, an extension as `.ext`; empty when `containers` is true). Absent where the folder
has no mark.

## Sandbox API

For administrators only.

| Request | What it does |
|---|---|
| `GET /sandbox` | The stored tag and its state |
| `PUT /sandbox` with `{"tagId": <id>}` | Stores the tag's id; 200 with the fields of `GET`, also for the id already stored |
| `DELETE /sandbox` | 200; nothing is stored afterwards |

The fields are `tagId`, `tagName`, `valid`, `honoured`, `reason` (null when honoured; else `none`, `invalid`,
`missing`, `not_restricted` or `groups`), `stored` (the stored text of a value that is not valid), and `ruleId` and
`ruleName` (a folder rule that uses the tag).

A refused `PUT` stores nothing: 400 for anything but a whole number from 1 to 4294967295, 404 for an id that names no
tag, and 409 with `reason: "rule_uses_tag"`, `ruleId`, `ruleName` and `message` for a tag that a folder rule uses.
