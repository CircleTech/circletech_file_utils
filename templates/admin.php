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
