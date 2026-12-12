<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Compose

[Back to the README](../README.md)

## Overview

Some large files change only a little, as when a container gets a new directory at its end. Over WebDAV, a sync client
then uploads the whole file again for every such change.

With Compose a client describes the new version as a list of byte ranges: these from the file the server already has,
those from the request's body. The server puts the new file together and replaces the old one with it. The client
uploads only what is new.

Where Compose cannot handle a file, the server says so, and the client uploads that file whole.

## What it does

A compose is a `PATCH` on the file's WebDAV address:

```
PATCH /remote.php/dav/files/<user>/<path>
Content-Type: application/vnd.circletech.compose
If-Match: "<ETag>"
X-CFU-Expected-Size: <the size the client saw>
X-CFU-Compose: old:0-374671037,new:0-25411
```

`X-CFU-Compose` lists the ranges of the new file in order, with inclusive ends: `old` ranges come from the current
file, `new` ranges from the request body. The line above keeps the first 374,671,038 bytes and puts 25,412 uploaded
bytes behind them. A compose takes at most 16 MiB of uploaded bytes and 64 ranges. `If-Match` and
`X-CFU-Expected-Size` give the ETag and the size of the file the client saw. Rules, statuses and limits are in
[For client developers](api.md#compose).

The new file is written as a part file beside the old one and moved onto it only when complete, as an upload is. Until
the move the old file is only read. The file keeps its id and its shares, and the [folder rules](folder-rules.md)
judge the new content at the move. Before the move, the versions app keeps the previous content as a version, as for
an upload; an administrator can switch that off for Compose on the app's settings page.

Every compose gives the file a new ETag, also within the same second. The client takes it from the answer: it cannot
be derived from the content or the time. Only one compose per user and one per file run at a time, so a client
composes one file at a time per account, across all its devices.

Where Compose does not work for a file, it answers 403 with the header `X-CFU-Refused` and the reason, and the client
uploads the file whole instead. A 415 with `X-CFU-Rule: refused` is something else: a folder rule refused the new
content, and it judges a whole upload too.

When the current file has the form of a CryptoCult container, a compose can rewrite the container's header and
directory, but not move or replace its data.

Switched off on the app's page in the administration settings, Compose answers 501 with the header
`X-CFU-Feature: off`.

### What it does not promise

- This version works on local storage only: the server's data folder, Team Folders kept there, and local external
  storage.
- The quota and the free space are checked against the whole new size, as for an upload.
- A compose answers only when its copy is done. A 5 GiB compose can take more than a minute on a busy server.
- With versions switched off for Compose, a file that has no version record makes the versions app log an error at
  each compose, and apps that listen for the write, such as the audit log, may not be told of it. The compose itself
  succeeds.

## Examples

### A new end for a large file

`archive.bin` is 400,000,000 bytes long. The client keeps the first 399,990,000 bytes and replaces the rest with the
12,000 bytes of `tail.bin`, having read the file's ETag and size with a `PROPFIND`:

```
curl -i -u alice:APP-PASSWORD -X PATCH \
  -H 'Content-Type: application/vnd.circletech.compose' \
  -H 'If-Match: "6753f8c4e21b9"' \
  -H 'X-CFU-Expected-Size: 400000000' \
  -H 'X-CFU-Compose: old:0-399989999,new:0-11999' \
  --data-binary @tail.bin \
  'https://cloud.example.com/remote.php/dav/files/alice/Projects/archive.bin'
```

The answer is 204 with the new `ETag`.

### The answer never arrived

After a lost answer, a timeout or a 5xx other than 507, the client reads the file's ETag and size again before
anything else: the file may already be the new one. A blind retry fails safely, with 429 or 423 while the first
request still runs and with 412 after it.

## Troubleshooting

### 504 from the web server, then 429

nginx waits 60 seconds for PHP's answer unless `fastcgi_read_timeout` says otherwise, then answers 504 while PHP goes
on and finishes the compose; until it ends, the account's next compose gets 429. Where large files are composed, raise
that limit, for example to `fastcgi_read_timeout 300s;`, and the same limit of any proxy in front of the server.

### After a crash or a restart, a file refuses changes

A request that was killed keeps its locks until they expire: `filelocking.ttl` after they were last taken, once
Nextcloud's lock cleanup job has run. Until then the file refuses changes with 423, its folder cannot be renamed or
deleted, and the user's composes get 429. A client that keeps getting 429 uploads the file whole. With the database
lock provider the wait can be longer: reading the file or its folders takes the locks again.

### A part file stays beside a file

An hourly job removes a part file left by a killed request, once it is older than `filelocking.ttl` plus an hour and
no compose of the user is running. It logs a warning and leaves the part file when its folder was renamed, deleted or
unshared since, when it still cannot remove it after a week, or when it may hold the only copy: the storage no longer
has the file it was to replace.

### A file is missing after a failed compose

On local storage the move removes the old file, then renames the part file. If the rename fails, or the process dies
between the two, the new content stays in the part file, and the log names it. The file can then be missing while
Nextcloud still lists it; uploading it whole repairs it.
