<?php
/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** @var \OCP\IL10N $l */
/** @var array $_ */
?>
<div id="cfu-admin" data-ocs="<?php p($_['ocsBase']); ?>" data-files-labels="<?php p(json_encode($_['filesLabels'], JSON_FORCE_OBJECT)); ?>">
	<p id="cfu-error" class="cfu-error" role="alert" hidden></p>
	<div class="section">
		<h2><?php p($l->t('CircleTech File Utils')); ?></h2>
		<div id="cfu-features"></div>
		<div id="cfu-sandbox"></div>
	</div>

	<div class="section">
		<?php /* TRANSLATORS: the name of a feature, as a heading: a file is deleted together with its versions and previews */ ?>
		<h2 id="cfu-delete-title"><?php p($l->t('Delete with versions and previews')); ?></h2>
		<p class="settings-hint">
			<?php p($l->t('Deletes a file together with its versions and previews. They do not go to the trash, so Nextcloud cannot restore them. On the server\'s local storage, copies are overwritten with random bytes before their space is freed.')); ?>
		</p>
		<h3><?php p($l->t('Who can use it')); ?></h3>
		<p class="settings-hint">
			<?php p($l->t('Members of these groups, on their own files and on files in Team Folders and on external storage that they may delete, also in the trash. Not on files that were shared with them. They can then delete files for good, also where "files.trash.delete" keeps users from deleting in the trash.')); ?>
		</p>
		<div id="cfu-delete-groups"></div>
		<h3><?php p($l->t('What it does not reach')); ?></h3>
		<ul class="cfu-list">
			<li><?php p($l->t('Other devices and servers: copies that sync clients, document servers and the servers it was shared with keep.')); ?></li>
			<li><?php p($l->t('Backups and snapshots of the server.')); ?></li>
			<li><?php p($l->t('Unfinished uploads, temporary files, and the copy in the trash of a person who deleted the file from a share.')); ?></li>
			<li><?php p($l->t('Files that belong to it, such as the video of a Live Photo or the attachments of a text document: they go to the trash.')); ?></li>
			<li><?php p($l->t('On external storage that several people use: the versions that Nextcloud keeps for the others.')); ?></li>
			<li><?php p($l->t('A copy that has another name on the disk, such as in a backup made with hard links, or that the server cannot write to: it is deleted, not overwritten.')); ?></li>
			<li><?php p($l->t('In a Team Folder with server-side encryption: versions and previews from before the file was restored from the trash, and the keys of versions that other people made.')); ?></li>
			<li><?php p($l->t('The file\'s name in logs and in the activity list, and its text in a full-text index.')); ?></li>
			<li><?php p($l->t('Old data on the disk: each time the file was saved, the space of its previous content was freed, but not overwritten. And on SSDs, copy-on-write file systems and virtual disks, an overwrite can leave old data, too. The server cannot tell.')); ?></li>
		</ul>
		<h3><?php p($l->t('Where the files are')); ?></h3>
		<p class="settings-hint">
			<?php p($l->t('As the server reports it: in a container or a virtual machine, this describes the virtual disk. A file on external storage is deleted, not overwritten.')); ?>
		</p>
		<div id="cfu-delete-disks"></div>
		<?php /* TRANSLATORS: a heading: Nextcloud's record of who did what */ ?>
		<h3><?php p($l->t('Audit log')); ?></h3>
		<div id="cfu-delete-audit"></div>
		<div id="cfu-delete-waiting"></div>
	</div>

	<div class="section">
		<h2 id="cfu-rules-title"><?php p($l->t('Folder rules')); ?></h2>
		<p class="settings-hint">
			<?php p($l->t('A rule decides which file types a folder accepts: only the types it lists, or anything but them. It checks the content of a file, not only its name, so a program renamed to ".pdf" is caught. A rule either refuses such files and reports them, or only reports them.')); ?>
		</p>
		<p class="settings-hint">
			<?php p($l->t('A rule reaches a folder through a tag that only administrators can assign. Add a folder to a rule in the list below, or give the folder the rule\'s tag in Files. The rule covers the folder and everything below it, also what other users write through a share of it.')); ?>
		</p>
		<p class="settings-hint">
			<?php p($l->t('You can choose only folders that you can open in your own Files. For a folder of another user, ask the user to share it with you, then choose it: the rule covers the folder itself, for everyone. For a Team Folder, add yourself to one of its groups.')); ?>
		</p>
		<p class="settings-hint">
			<?php p($l->t('On the server\'s command line, the rule\'s tag can be given to any folder, with the tag\'s name exactly as the rule shows it:')); ?>
		</p>
		<div class="cfu-command"><code dir="ltr">occ tag:files:add &lt;user&gt;/files/&lt;folder&gt; "&lt;tag&gt;" restricted</code></div>
		<p class="settings-hint">
			<?php p($l->t('A tag whose name contains a comma cannot be given this way. A tag given on the command line can take up to a minute to have an effect.')); ?>
		</p>
		<p id="cfu-rule-new"></p>
		<div id="cfu-rule-editor"></div>
		<div id="cfu-rules"></div>
		<h3><?php p($l->t('What a rule does not do')); ?></h3>
		<ul class="cfu-list">
			<li><?php p($l->t('It does not check files that are already in the folder when the rule is made or the folder is tagged.')); ?></li>
			<li><?php p($l->t('It does not look inside archives: a ZIP file is judged as a ZIP file, whatever it holds.')); ?></li>
			<li><?php p($l->t('It catches mislabelled files, not intent: a user who disguises a file on purpose, for example by adding the parts of another format to an archive, can get it past a ban. File types the app does not know are judged by their names only.')); ?></li>
			<li><?php p($l->t('A file whose content the check cannot decide on (damaged, cut short, or laid out unusually) is let through and reported, unless the rule is set to refuse such files.')); ?></li>
			<li><?php p($l->t('A folder mounted inside a tagged folder, such as external storage or a share received there, does not follow the rule of the folder around it. It needs the tag itself.')); ?></li>
			<li><?php p($l->t('When a whole folder is moved or copied in, the content of its first %1$d files is checked, within %2$d seconds; after that only the names. Beyond %3$d files the folder is let through and reported.', [$_['treeMaxContentFiles'], $_['treeMaxSeconds'], $_['treeMaxFiles']])); ?></li>
			<li><?php p($l->t('Where the storage cannot keep a temporary file next to the file (object storage as the primary storage, or a folder whose storage refuses new files), an existing file that is overwritten is checked only after the write. If the new content breaks the rule, the change is reported, not refused, because the old content is already gone. New files are refused there as everywhere.')); ?></li>
			<li><?php p($l->t('On object storage, an existing file that is overwritten by an upload in pieces is judged by its name only: its new content is neither refused nor reported. Nextcloud takes large files in pieces this way when it has a distributed cache.')); ?></li>
		</ul>
	</div>

	<div class="section">
		<?php /* TRANSLATORS: a heading: the list of files that broke a rule */ ?>
		<div class="cfu-heading"><h2 id="cfu-violations-title" tabindex="-1"><?php p($l->t('Reports')); ?></h2></div>
		<?php /* TRANSLATORS: the hint under the heading of the list of files that broke a rule; "loglevel" is the name of a setting, not translated */ ?>
		<p class="settings-hint"><?php p($l->t('Files that broke a rule, newest first. Each report is also written to the Nextcloud log, unless its "loglevel" is set above warnings.')); ?></p>
		<div id="cfu-violations"></div>
	</div>
</div>
