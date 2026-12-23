<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Inventory

[Back to the README](../README.md)

## Overview

A management server that keeps an overview of a Nextcloud asks for it again and again: the accounts, the Teams and
their members, the Team Folders and what is in them. A client that asks account by account, Team by Team and folder by
folder sends about 7,000 requests each time for 2,000 accounts and 5,000 folders.

The inventory answers the same questions in one or two requests, and leaves out the accounts, Teams and file trees that
have not changed since the client last asked.

It is for developers of management software. The client signs in with an administrator's account.

## What it does

The client names the parts it wants:

```
POST /ocs/v2.php/apps/circletech_file_utils/api/v1/inventory
OCS-APIRequest: true
Accept: application/json
Content-Type: application/json

{ "version": 1, "parts": ["users", "teams", "groupFolders"], "known": { "users": "<fingerprint>" } }
```

| Part | What it holds |
|---|---|
| `users` | Every account: names, contact details, language, quota, whether it is enabled, and the last login |
| `teams` | Every Team, personal and hidden ones included, with its direct members |
| `groupFolders` | Every Team Folder, with its groups and their permissions |
| `rules` | The [folder file-type rules](folder-rules.md), as the rules API gives them |
| `sandbox` | The stored [Sandbox tag](sandbox-marks.md) and the Team Folders that carry a tag |
| `trees` | The files and folders of the Team Folders the client names, with the values WebDAV gives |

`users`, `teams` and each tree come with a fingerprint. A client that sends it back the next time gets `unchanged`
instead of the data, as long as the data is the same.

All fields are in [For client developers](api.md#inventory).

## Who sees what

Only administrators may ask, and nothing is answered that they could not read through Nextcloud's own interfaces. File trees
are read as the signed-in account sees them in Files: a Team Folder the account does not reach is not listed, and
advanced permissions apply.

An answer holds the contact details of all accounts and the names of files. The app writes none of it into the log. A
client should treat it with the same care.

## Limits

- An answer holds at most 50,000 files and folders, about 26 MB. A larger tree is not sent.
- After 25 seconds no further folder is read. A tree that was not reached is marked `deferred`: ask for it first next time.
- Trees are read down to 32 levels below the Team Folder.
- Reading the accounts and Teams has no time limit.
- `unchanged` saves the transfer and the client's work. Nextcloud reads the data every time to know that.
- A folder that Nextcloud has never scanned completely gets a new ETag whenever it is read, so its tree always counts as
  changed. `occ groupfolders:scan <folder id>` puts that right.

### What it does not promise

- **It says what this server answers now.** A matching fingerprint says that the data is the same as before, not that
  nobody changed it in between and back.
- **The parts are read one after another,** not at one moment. An account created meanwhile can be a member of a Team in
  the answer and be missing from the accounts.
- **An incomplete answer is marked, never shortened in silence.** A client that removes what is missing from an answer
  must do so only for a part without `error` and a tree with `complete: true`.

## Examples

The answers show the `ocs.data` part, shortened, with sample values. `$API` stands for
`https://cloud.example.com/ocs/v2.php/apps/circletech_file_utils/api/v1`.

### The first time

The client asks for the accounts, Teams and Team Folders:

```
curl -u admin:APP-PASSWORD -H 'OCS-APIRequest: true' -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{"version": 1, "parts": ["users", "teams", "groupFolders"]}' "$API/inventory"
```

```json
{
  "version": 1,
  "capability": { "version": 1, "inventory": { "version": 1, "max_items": 50000, "max_seconds": 25 } },
  "users": {
    "fingerprint": "b576a428e4ab3a92…",
    "unchanged": false,
    "matched": false,
    "items": [
      { "id": "alice", "displayname": "Alice", "email": "alice@example.com", "phone": "", "address": "",
        "language": "en", "quota": 5368709120, "enabled": true }
    ],
    "lastLogins": { "alice": 1797893179 }
  },
  "teams": { "fingerprint": "eba7f271a37b4ac3…", "unchanged": false, "matched": false, "items": [] },
  "groupFolders": {
    "available": true,
    "items": [
      { "id": 7, "mount_point": "Contracts", "groups": { "staff": 31 }, "team_circle_id": null, "rootFileId": "2101" }
    ]
  }
}
```

It keeps the two fingerprints. Then it asks for the files of the Team Folder:

```
curl -u admin:APP-PASSWORD -H 'OCS-APIRequest: true' -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{"version": 1, "parts": ["trees"], "trees": [{"folderId": 7}]}' "$API/inventory"
```

### The next time

The client sends the fingerprints back:

```
{ "version": 1, "parts": ["users", "teams", "groupFolders"],
  "known": { "users": "b576a428e4ab3a92…", "teams": "eba7f271a37b4ac3…" } }
```

Nothing changed, so the accounts and Teams come without `items`. The last logins always come, because the client's own
account signs in with every request, and Team Folders always come in full:

```json
{
  "users": { "fingerprint": "b576a428e4ab3a92…", "unchanged": true, "lastLogins": { "alice": 1797896840 } },
  "teams": { "fingerprint": "eba7f271a37b4ac3…", "unchanged": true }
}
```

### Several large Team Folders

The client asks for three trees and gets one, because the others did not fit into the answer or the time:

```json
{
  "trees": [
    { "folderId": 7, "fingerprint": "764841e273f732ea…", "unchanged": false, "matched": false, "complete": true, "items": ["…"] },
    { "folderId": 9, "deferred": true },
    { "folderId": 12, "deferred": true }
  ]
}
```

It asks for 9 and 12 first in its next request. The first tree of a request is never deferred, so every request gets on.

## Switching it on and off

It is on after the installation. An administrator switches it off on the app's page in the administration settings.

## Troubleshooting

### 400

`reason` names the field of the body that is wrong. `format` means that the request did not ask for JSON: send
`Accept: application/json`.

### 403

With the header `X-CFU-Feature: off`, an administrator has switched the inventory off. Without it, the account is no
administrator, or the server's `allowed_admin_ranges` do not hold the client's address.

### A part has an `error`

- `unsupported`: the version of Teams or Team Folders on this server is not one the app knows. Read that part through
  Nextcloud's own interfaces.
- `teams_app_missing`: the Teams app is not enabled.
- `failed`: the Nextcloud log says where the reading failed.

### A tree is always `too_slow` or `too_many`

The Team Folder is too large for one answer on this server. Read it folder by folder over WebDAV. `too_many` also comes when
PHP's `memory_limit` leaves no room for the answer: an answer with 50,000 items took about 110 MB.
