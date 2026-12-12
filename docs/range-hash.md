<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Range hash

[Back to the README](../README.md)

## Overview

A sync client that has moved a large file to the server would like to know that the server holds the same bytes.
Downloading the file again, only to compare it, is the expensive way to find out.

Range hash has the server do the work: it computes a hash of the whole file or of a byte range, with QuickXorHash (the
hash OneDrive uses), SHA-256 or SHA-1, and answers with the hash, the file's ETag and its size.

A matching hash says only that the server holds those bytes now.

## What it does

A client names a file, an algorithm and, if it wants less than the whole file, a range:

```
GET /ocs/v2.php/apps/circletech_file_utils/api/v1/hash?path=Projects/big.bin&algo=quickxor&offset=0&length=1048576
OCS-APIRequest: true
```

`algo` is `quickxor`, `sha256` or `sha1`. Without `length`, the hash runs to the end of the file. The answer has the
hash (base64 for QuickXorHash, lower-case hex for SHA), the range it covers, and the file's ETag and size.

A request stops reading after 25 seconds. It then answers `complete: false` and the hash of the bytes it reached, and
the client continues with a request from `offset + length`. Each range is hashed as data of its own. A client
therefore joins the QuickXorHash digests of consecutive ranges, which this hash allows (`joinQuickXor()` in
[`range_test.php`](../tests/standalone/range_test.php) shows how). SHA digests cannot be joined: ask for ranges that
finish within the time.

While a hash runs, the file is locked for reading: it can be read, but a delete, move or overwrite of it is refused,
usually with 423 Locked. Each user runs one hash at a time; a second request gets 429 with `Retry-After`.

The tool has a switch on the app's page in the administration settings. Switched off, the request answers 403 with the
header `X-CFU-Feature: off`. Fields and statuses are in [For client developers](api.md#range-hash).

### What it does not promise

Treat the ETag and the size together as the version of a file: Nextcloud can record a new size under an old ETag, and
it may not notice a change that keeps the size. These limits come from Nextcloud's own records and locks;
[What the ETag and the size tell](api.md#what-the-etag-and-the-size-tell) has them in full.

## Examples

The answers show the `ocs.data` part, with sample values. `$API` stands for
`https://cloud.example.com/ocs/v2.php/apps/circletech_file_utils/api/v1`.

### A whole large file, in as many requests as it takes

```
curl -u alice:APP-PASSWORD -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
  "$API/hash?path=Projects/big.bin&algo=quickxor"
```

After 25 seconds the server answers with what it has:

```json
{
  "algorithm": "quickxor", "offset": 0, "length": 2684354560, "complete": false,
  "hash": "w1sj2bFr0Dj/h8q1ZEnFRyvfx0w=", "etag": "6753f8c4e21b9", "size": 5368709120
}
```

The client asks again with `offset=2684354560`, and goes on until an answer says `complete: true`. Then it joins the
digests into the QuickXorHash of the file. If `etag` or `size` differs between two answers, the file changed in
between, and the client starts again.

### A range with SHA-256

SHA digests cannot be joined, so the client asks for a range that the server finishes in one request:

```
curl -u alice:APP-PASSWORD -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
  "$API/hash?path=Projects/big.bin&algo=sha256&offset=5368643584&length=65536"
```

## Troubleshooting

### 429 with `Retry-After`

Another hash of the same user is still running. Wait the seconds that `Retry-After` gives and ask again.

### The answer says `complete: false`

Nothing is wrong: the request ran into its 25 seconds. Continue from `offset + length`; with SHA, ask for a shorter
range.

### 409 or 416

With 409, the file changed while it was being read. With 416, the range ends past the end of the file. Read the file's
ETag and size again and start over.

### Deletes, moves and overwrites of the file fail with 423

A hash of that file is running and holds it for reading, for about 25 seconds per request.
