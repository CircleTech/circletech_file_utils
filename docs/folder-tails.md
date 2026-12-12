<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Folder tails

[Back to the README](../README.md)

## Overview

Some file formats keep their index at the end of the file. A ZIP archive does, and so does a CryptoCult container,
which is a ZIP. To learn what the files of a folder hold, a client needs only the last few kilobytes of each. Over
WebDAV that means one ranged download per file.

Folder tails returns those last bytes for every file with a given extension in a folder, in one request, each with the
size and the ETag they belong to.

It is for developers of sync clients and other programs that read many such files.

## What it does

A client names a folder and an extension, and says how many bytes it wants from the end of each file: 64 KiB unless it
asks otherwise, at most 4 MiB.

```
GET /ocs/v2.php/apps/circletech_file_utils/api/v1/tails?path=Projects&extension=cedc&bytes=65536
OCS-APIRequest: true
```

The answer lists the matching files of that folder, ordered by file id; its subfolders are not read. Each file comes
with its id, name, ETag, size and modification time, and with its last bytes in base64. A file that cannot be read is
listed with an `error` in place of the bytes, and the other files come as usual.

A client that already knows the folder can ask for certain files only, by their file ids (`ids`). The answer then also
lists the ids that are not such a file of the folder (`missing`).

One answer holds at most 200 files and 16 MiB of tail bytes, read within about 25 seconds. When more remain, `next`
holds the id to pass as `after` for the next page.

Each file is locked for reading while its size, ETag and tail are read, so the three belong together.

The tool has a switch on the app's page in the administration settings. Switched off, the request answers 403 with the
header `X-CFU-Feature: off`. The exact parameters and fields are in [For client developers](api.md#folder-tails).

### What it does not promise

Treat the ETag and the size together as the version of a file: Nextcloud can record a new size under an old ETag, and
it may not notice a change that keeps the size. These limits come from Nextcloud's own records and locks;
[What the ETag and the size tell](api.md#what-the-etag-and-the-size-tell) has them in full.

## Examples

### The tails of every `.cedc` file in a folder

```
curl -u alice:APP-PASSWORD -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
  'https://cloud.example.com/ocs/v2.php/apps/circletech_file_utils/api/v1/tails?path=Projects&extension=cedc'
```

The `ocs.data` part of the answer, with sample values:

```json
{
  "files": [
    {
      "id": 5124, "name": "budget-2027.cedc", "etag": "6753f1a2c9b4e", "size": 1482211, "mtime": 1796123456,
      "offset": 1416675, "length": 65536, "data": "<base64 of the last 65536 bytes>"
    },
    { "id": 5141, "name": "shared-report.cedc", "error": "download-forbidden" }
  ],
  "next": null
}
```

The second file is shared without the right to download, on a server where "Allow users to preview files even if
download is disabled" is off, so it comes without its bytes. With that setting on, Nextcloud's default, its tail comes
as any other: the rule is that of a WebDAV download.

### Only the files that changed

A client that has listed the folder over WebDAV asks only for the files whose ETags are new to it:
`...&extension=cedc&ids=5124,5999`. If the answer has `"missing": [5999]`, file 5999 is no longer such a file of the
folder.

## Troubleshooting

### 403

With the header `X-CFU-Feature: off`, an administrator has switched Folder tails off: read the capability again.
Without the header, the user may not read the folder.

### A file comes with an `error`

`locked` or `changed`: something else holds the file, or it changed while it was being read. Ask again a little later;
`ids` asks for that file alone. `gone`: Nextcloud lists the file, but its storage does not have it, and the server's
administrator has to look at the storage.

### Writes to the folder's files fail while a page is read

The server uses the database lock provider (no Redis or other memory cache is configured for locking), which keeps
read locks until the request ends: the files of a page stay locked against writes for as long as the page takes, up to
about 25 seconds.
