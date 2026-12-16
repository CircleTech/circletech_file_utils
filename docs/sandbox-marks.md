<!--
  - SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Kraken Sandbox marks

[Back to the README](../README.md)

## Overview

Kraken, an administration tool by CircleTech, keeps Team Folders for training. It calls them Sandboxes, and their
contents can be deleted for good at any time. That is a bad surprise for anyone who keeps real work there.

So the app warns whoever opens such a folder in Files in the browser: a Sandbox's folder is brown with a castle, it
carries a badge, "Training Sandbox", and a banner above its list says: "Training Sandbox: everything here can be deleted for good
at any time."

This is for servers that Kraken manages, and it is not one of the five switchable tools: it has no switch. The app
itself deletes nothing.

![Files: the Team Folder "Training Sandbox" with the app's banner above the list](../screenshots/3-sandbox.png)

## What it does

### The marks

Kraken puts a restricted system tag on the folder of each Sandbox and stores the tag's id in this app. The app then
warns those who work there in Files:

- In Files, the icon of a Sandbox's folder is brown, as Sandboxes are in Kraken, and shows a castle in place of
  Nextcloud's Team Folder icon (or its link or share icon), in list and grid view. Resting the pointer on it, or reaching
  its row with the Tab key, shows the warning in a box, with the folder rules that refuse files there.
- In list view, the folder of a Sandbox carries the badge beside its tags.
- In the Sandbox and in every folder below it, the banner stands above the list. A screen reader is told once, on
  entering the Sandbox.
- Shared with a user or a group, a Sandbox's folder carries the badge there too, and a folder shared out of a Sandbox
  shows the banner. So do a public link and a file drop into one, after their password.

Some places show no mark. The desktop and mobile clients show none: the marks are part of the Files web page.
Nextcloud draws such badges in the list only, not in grid view, where the castle shows. Neither shows in the folder
tree, the folder dialog, the Team folders view or the Shares views. A single file shared or linked on its own has none
(its page has no list), nor do the trash, versions, and a share to another server.

Nextcloud has no interface for marks on folder icons, so the app draws the castle with the page's style, keyed to
attributes of Files' own rows. A Nextcloud version that changes those shows its own icon instead; the badge and the
banner keep working.

### What makes a Sandbox

A folder is a Sandbox when it is a Team Folder's own folder and carries the stored tag; the tag on any other folder
marks nothing. The tag counts only while it is restricted (visible to users, assignable by administrators only) and no
group may assign it.

The app never makes a folder a Sandbox or stops it being one: Kraken does, with the tag. A tag stored by hand, without
Kraken, only shows the warning. The app reads at most the first 1000 files and folders that carry the tag; should the
tag be on more, a daily job writes a warning, as some Sandboxes may then go unmarked.

The stored setting is `sandbox_tag_id`, which Kraken writes through the [API](api.md#sandbox-api). A stored value that
names no tag marks nothing; the settings page then says so, and the daily job writes a warning to the Nextcloud log.

### The Sandbox tag and folder rules

No [folder rule](folder-rules.md) may use the stored tag: a new rule on it is refused, by the tag's id or by its name.
A rule can still come to use it, when the id is stored on the command line or when the rule is created at the moment
Kraken stores the id. Such a rule keeps its folders, and none can be added or removed. The settings page then says to
delete the rule, or to take the tag off its folders, which also ends the Sandbox there.

## Examples

### A training folder

Kraken keeps a Team Folder for a training, here "Training Sandbox", puts its tag on that folder and stores the tag's
id in the app. From then on the members of the Team see the badge on the folder in Files and the banner inside it, as
in the screenshot.

### Kraken leaves the server

Kraken removes the stored tag through the API when it leaves. To remove the value by hand:

```
occ config:app:delete circletech_file_utils sandbox_tag_id
```

## Troubleshooting

### A Sandbox shows neither badge nor banner

Some places never show a mark: see [The marks](#the-marks). Elsewhere, open the app's page in the administration
settings: when the tag does not count, the page says why.
