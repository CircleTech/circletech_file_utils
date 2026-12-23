/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The administration page. Plain script, no build step: it talks to the app's OCS API and builds the page with
 * DOM calls only (names, paths and user ids are shown as text, never parsed as HTML).
 */
(function () {
	'use strict'

	const APP = 'circletech_file_utils'
	// Nextcloud's t(), named and called as Nextcloud's tools expect (t(APP, '...')) so that they find every string. The
	// page shows every string as text (textContent), so the translation must not escape the values it inserts.
	const t = (app, text, vars) => window.t(app, text, vars, undefined, { escape: false, sanitize: false })
	// the user's Nextcloud locale (Personal settings), not the browser's
	const LOCALE = (document.documentElement.dataset.locale || '').replace(/_/g, '-') || undefined
	const LANGUAGE = document.documentElement.lang || undefined

	/** The features of this version, each with its switch. */
	const FEATURES = {
		// TRANSLATORS: the label of a switch that turns a feature of the app on; the feature's name
		folder_filter: () => t(APP, 'Folder file-type rules'),
		// TRANSLATORS: the label of a switch that turns a feature of the app on; before the colon, the feature's name
		tails: () => t(APP, 'Folder tails: the last bytes of many files of a folder in one request'),
		// TRANSLATORS: the label of a switch that turns a feature of the app on; before the colon, the feature's name
		range_hash: () => t(APP, 'Range hash: the server computes the hash of a byte range of a file'),
		// TRANSLATORS: the label of a switch that turns a feature of the app on; before the colon, the feature's name
		compose: () => t(APP, 'Compose: a new version of a file from parts of the current one and a few uploaded bytes'),
		// TRANSLATORS: the label of a switch that turns a feature of the app on; before the colon, the feature's name
		delete_with_versions: () => t(APP, 'Delete with versions and previews: a file is deleted together with its versions and previews, not moved to the trash'),
		// TRANSLATORS: the label of a switch that turns a feature of the app on; before the colon, the feature's name; Teams and Team folders are Nextcloud's
		inventory: () => t(APP, 'Inventory: a management server reads accounts, Teams and Team folders in one request, with an administrator\'s account'),
	}

	const CODES = {
		'refuse-name': () => t(APP, 'Its type is not accepted here (judged by its name)'),
		'refuse-content': () => t(APP, 'Its content does not fit the rule'),
		'cannot-tell': () => t(APP, 'Its content could not be checked'),
		'refuse-size': () => t(APP, 'A name kept for small helper files, on a file too large for a helper file'),
	}

	/** why a file that broke a rule was let through, as the outcome column says it */
	const LET_THROUGH = {
		// TRANSLATORS: the outcome of a file that broke a rule: it was not refused; after the colon, why
		'report-mode': () => t(APP, 'Not refused: the rule only reports'),
		// TRANSLATORS: the outcome of a file that broke a rule: it was not refused; after the colon, why
		'cannot-tell': () => t(APP, 'Not refused: the rule lets such files through'),
		// TRANSLATORS: the outcome of a file that broke a rule: it was not refused; after the colon, why
		'direct-overwrite': () => t(APP, 'Not refused: an existing file was overwritten in place, and removing the file would lose it'),
		// TRANSLATORS: the outcome of a file that broke a rule: it was not refused; after the colon, why
		'no-part-files': () => t(APP, 'Not refused: the storage writes in place, and removing the file would lose it'),
		// TRANSLATORS: the outcome of a file that broke a rule: it was not refused; after the colon, why
		'folder-cap': () => t(APP, 'Not refused: too many files were moved in at once to check them all'),
	}

	const PAGE = 50

	let root
	let base
	/** the words of the Files page that tags a folder, in the user's language (Settings\Admin); {} when tags are off */
	let filesLabels = {}
	let kinds = []
	let defaultAlwaysAllowed = []
	let rules = []
	/** the members of the group "admin" ({id, name}), offered as exempt accounts */
	let administrators = []
	let administratorsMore = false
	/**
	 * the open rule editor, or null: {ruleId (a string, or null for a new rule), form, name (the rule's name, or null),
	 * dirty() (true when the form differs from what it opened with), followEnabled(on) (the rule was switched elsewhere)}
	 */
	let editor = null
	/** the id (a string) of the rule whose details are open under its row, or null */
	let openRuleId = null
	/** the order of the rules table: a column's key and 1 (ascending) or -1 (descending) */
	let sortBy = { key: 'name', dir: 1 }
	/** the ids (strings) of the rules whose switch has a request on its way */
	const switching = new Set()
	let violationsOffset = 0
	/** the rule (an id, a string) whose reports the list shows; '' for all rules */
	let violationsRule = ''
	/** the "Made before" day of the list, as the date field gives it ("2026-11-04"); '' for no limit */
	let violationsDay = ''
	/** the rules deleted since that still have reports ({id, name, reports}), from the server's list of rules */
	let deletedRules = []
	/** the criteria of the list that is drawn ({ruleId, day, before}); null while it is being read */
	let violationsShown = null
	/** the newest list of reports asked for: an older answer is not drawn */
	let violationsSeq = 0
	/** the ids (strings) of the reports chosen in the list that is drawn */
	const chosenReports = new Set()
	/** true from the click on a delete button until its deletion is done or given up */
	let deletingReports = false
	/** true while a deletion is sent to the server: the buttons and the filter wait */
	let postingReports = false
	/** true while "Refresh" reads the reports again */
	let refreshingReports = false
	/** counts the texts of the status line under the filter, so that a slower action does not write over a newer one */
	let statusSeq = 0
	/** the age limit of the reports in days as the server has it (0: no limit); null until it is read */
	let reportDays = null
	/** true when the server's stored limit is not valid (set on the command line), which deletes no report by age */
	let reportDaysInvalid = false
	/** true while a change of the age limit is counted, asked about or saved */
	let savingReportDays = false
	/** the groups that may delete with versions, as the server has them ({id, name, exists}) */
	let deleteGroups = []
	/** true when the server's stored list of those groups is not valid, so that nobody may */
	let deleteGroupsInvalid = false
	/** true while the switch of "Delete with versions and previews" is on */
	let deleteOn = false
	/** true while a change of those groups is on its way */
	let savingDeleteGroups = false
	/** the newest search for a group: an older answer is not drawn */
	let groupSearchSeq = 0

	function el(tag, attrs, ...children) {
		const node = document.createElement(tag)
		for (const [key, value] of Object.entries(attrs || {})) {
			if (value === undefined || value === null || value === false) {
				continue
			}
			if (key === 'class') {
				node.className = value
			} else if (key.startsWith('on')) {
				node.addEventListener(key.slice(2), value)
			} else if (key === 'checked' || key === 'disabled' || key === 'hidden') {
				node[key] = Boolean(value)
			} else if (key === 'value') {
				node.value = value
			} else {
				node.setAttribute(key, value === true ? '' : String(value))
			}
		}
		// to any depth: a part of the page may be a list of parts (foldersTable, the folder section of renderRule)
		for (const child of children.flat(Infinity)) {
			if (child !== null && child !== undefined && child !== false) {
				node.append(child instanceof Node ? child : document.createTextNode(String(child)))
			}
		}
		return node
	}

	async function api(method, path, body) {
		const response = await fetch(base + path, {
			method,
			credentials: 'same-origin',
			headers: {
				'OCS-APIRequest': 'true',
				Accept: 'application/json',
				'Content-Type': 'application/json',
				requesttoken: document.head.dataset.requesttoken || (window.OC && window.OC.requestToken) || '',
			},
			body: body === undefined ? undefined : JSON.stringify(body),
		})
		let json = null
		try {
			json = await response.json()
		} catch (e) {
			// no JSON: reported below by the status
		}
		if (!response.ok) {
			const message = (json && json.ocs && json.ocs.meta && json.ocs.meta.message)
				|| (json && json.ocs && json.ocs.data && json.ocs.data.message)
			throw new Error(message || t(APP, 'The server answered with status {status}.', { status: response.status }))
		}
		return json.ocs.data
	}

	/** Errors are shown at the top of the page, in the page: a dialog would block it. */
	function showError(error) {
		const message = error instanceof Error ? error.message : String(error)
		const box = root && root.querySelector('#cfu-error')
		if (!box) {
			console.error(message)
			return
		}
		box.replaceChildren(el('span', {}, message), ' ', el('button', { type: 'button', onclick: () => { box.hidden = true } }, t(APP, 'Close')))
		box.hidden = false
		box.scrollIntoView({ block: 'nearest' })
	}

	function kindLabel(id) {
		const kind = kinds.find((k) => k.id === id)
		return kind ? kind.label : id
	}

	/* --- features ------------------------------------------------------------------------------------- */

	async function renderFeatures() {
		const box = root.querySelector('#cfu-features')
		const settings = await api('GET', '/settings')
		// drawn in the section of the reports
		reportDays = settings.reportRetentionDays
		reportDaysInvalid = settings.reportRetentionInvalid === true
		renderReportDays()
		const invalid = settings.invalid || []
		takeDeleteSettings(settings)
		renderDeleteGroups()
		const rows = Object.entries(FEATURES).map(([id, label]) =>
			featureSwitch('cfu-feature-' + id, label(), settings.features[id], (on) => ({ features: { [id]: on } }), invalid.includes(id)))
		// TRANSLATORS: the label of a switch: an option that is on when switched on; not a command
		rows.push(featureSwitch('cfu-compose-versions', t(APP, 'Keep the previous content of a file as a version when Compose replaces it, as an upload does'),
			settings.composeStoresVersion, (on) => ({ composeStoresVersion: on }), invalid.includes('composeStoresVersion')))
		// TRANSLATORS: the label of a switch: an option that is on when switched on; not a command
		rows.push(featureSwitch('cfu-notify', t(APP, 'Notify administrators of files that break a rule (at most once an hour per rule)'),
			settings.notifyAdmins, (on) => ({ notifyAdmins: on }), invalid.includes('notifyAdmins')))
		box.replaceChildren(...rows)
		renderSandbox().catch(showError)
		renderServerFacts().catch(showError)
		renderWaiting().catch(showError)
	}

	/**
	 * Kraken's Sandbox tag, as Kraken stored it (PUT /sandbox). Nothing when none is stored: an administrator without
	 * Kraken sees nothing of it.
	 */
	async function renderSandbox() {
		const box = root.querySelector('#cfu-sandbox')
		const sandbox = await api('GET', '/sandbox')
		const lines = []
		if (sandbox.reason !== 'none') {
			lines.push(sandboxLine(sandbox))
		}
		if (sandbox.ruleId !== null) {
			// a rule on the stored tag comes from a write around the API or a race with Kraken's PUT, which Kraken may
			// have taken as stored: deleting the rule keeps the marks where Kraken may clean
			// TRANSLATORS: a warning on the settings page; Kraken is an administration tool; a Sandbox is a Team folder for training whose contents can be deleted; "Files" is Nextcloud's Files app
			lines.push(el('p', { class: 'cfu-off-note' }, t(APP, 'The folder rule "{rule}" uses the Sandbox tag, which no folder rule may use. Delete the rule, or take the tag off its folders in Files.', { rule: sandbox.ruleName })))
		}
		box.replaceChildren(...lines)
	}

	function sandboxLine(sandbox) {
		switch (sandbox.reason) {
		case null:
			// TRANSLATORS: on the settings page; Kraken is an administration tool; "Files" is Nextcloud's Files app
			return el('p', {}, t(APP, 'Sandbox tag (Kraken): "{tag}". In the Team folders that carry it, Files warns that everything can be deleted for good.', { tag: sandbox.tagName }))
		case 'invalid':
			// TRANSLATORS: a warning on the settings page; {value} is what is stored, as it is stored
			return el('p', { class: 'cfu-off-note' }, t(APP, 'The stored Sandbox tag "{value}" is not a tag id, so Files shows no Sandbox warning.', { value: sandbox.stored }))
		case 'missing':
			// TRANSLATORS: a warning on the settings page; {id} is the number of a tag in Nextcloud
			return el('p', { class: 'cfu-off-note' }, t(APP, 'The stored Sandbox tag (id {id}) does not exist in Nextcloud, so Files shows no Sandbox warning.', { id: sandbox.stored }))
		case 'groups':
			return el('p', { class: 'cfu-off-note' }, t(APP, 'The Sandbox tag "{tag}" has no effect while groups may assign it.', { tag: sandbox.tagName }))
		default:
			// not_restricted
			return el('p', { class: 'cfu-off-note' }, t(APP, 'The Sandbox tag "{tag}" has no effect while users may assign it or cannot see it.', { tag: sandbox.tagName }))
		}
	}

	/**
	 * A setting's switch with its label, saved on each change: body(on) is what PUT /settings gets. A switch whose
	 * change could not be saved goes back to what it was; one whose change is on its way takes no other. With invalid,
	 * what the server stores is neither true nor false, and the switch shows what counts instead: a note says so, with a
	 * button that stores it as shown.
	 */
	function featureSwitch(id, label, on, body, invalid) {
		const button = el('button', { type: 'button', role: 'switch', class: 'cfu-switch', id, 'aria-checked': on ? 'true' : 'false' },
			el('span', { class: 'cfu-switch-knob', 'aria-hidden': 'true' }))
		let note = null
		const store = async (want) => {
			if (button.getAttribute('aria-busy') === 'true') {
				return
			}
			const was = button.getAttribute('aria-checked') === 'true'
			button.setAttribute('aria-checked', want ? 'true' : 'false')
			button.setAttribute('aria-busy', 'true')
			try {
				const settings = await api('PUT', '/settings', body(want))
				if (settings.features) {
					deleteOn = settings.features.delete_with_versions === true
					renderDeleteOff()
				}
				if (note) {
					// its button goes with it: the switch takes the focus
					const focused = note.contains(document.activeElement)
					note.remove()
					note = null
					button.removeAttribute('aria-describedby')
					if (focused) {
						button.focus()
					}
				}
			} catch (e) {
				button.setAttribute('aria-checked', was ? 'true' : 'false')
				showError(e)
			} finally {
				button.removeAttribute('aria-busy')
			}
		}
		button.addEventListener('click', () => store(button.getAttribute('aria-checked') !== 'true'))
		const row = el('p', { class: 'cfu-setting' }, button, el('label', { for: id, id: id + '-label' }, label))
		if (!invalid) {
			return row
		}
		const text = on
			// TRANSLATORS: under a switch of the settings page; "this" is the switch's setting; a "Save" button follows, which stores it as on
			? t(APP, 'The value stored on the server is not valid, so this counts as on.')
			// TRANSLATORS: under a switch of the settings page; "this" is the switch's setting; a "Save" button follows, which stores it as off
			: t(APP, 'The value stored on the server is not valid, so this counts as off.')
		// the button is named "Save" and the switch's label: there may be several
		note = el('p', { class: 'cfu-off-note' }, el('span', { id: id + '-invalid' }, text), ' ',
			el('button', { type: 'button', id: id + '-save', 'aria-labelledby': id + '-save ' + id + '-label', onclick: () => store(button.getAttribute('aria-checked') === 'true') }, t(APP, 'Save')))
		button.setAttribute('aria-describedby', id + '-invalid')
		return el('div', {}, row, note)
	}

	/* --- delete with versions and previews --------------------------------------------------------------- */

	/** Takes the switch and the allowed groups from an answer of /settings. */
	function takeDeleteSettings(settings) {
		deleteGroups = settings.deleteWithVersionsGroupDetails || []
		deleteGroupsInvalid = (settings.invalid || []).includes('deleteWithVersionsGroups')
		deleteOn = settings.features ? settings.features.delete_with_versions === true : deleteOn
	}

	/** Says above the groups that the switch is off, or nothing. */
	function renderDeleteOff() {
		const off = root.querySelector('#cfu-delete-off')
		if (off) {
			off.hidden = deleteOn
		}
	}

	/**
	 * The groups that may delete with versions, each with a button that removes it, and the search for another. The search
	 * field and the status line stay when the list is drawn again: a screen reader hears only changes of a line it knows.
	 */
	function renderDeleteGroups() {
		const box = root.querySelector('#cfu-delete-groups')
		if (!box) {
			return
		}
		if (!box.querySelector('#cfu-delete-group-search')) {
			const search = el('input', { type: 'search', id: 'cfu-delete-group-search', autocomplete: 'off' })
			let timer = null
			search.addEventListener('input', () => {
				clearTimeout(timer)
				timer = setTimeout(() => searchGroups(search.value).catch(showError), 300)
			})
			box.replaceChildren(
				// TRANSLATORS: above the list of groups that may use a feature, while the feature's switch (higher on the page) is off
				el('p', { id: 'cfu-delete-off', class: 'cfu-off-note', hidden: true }, t(APP, 'This feature is switched off above: nobody can use it.')),
				el('div', { class: 'cfu-group-list' }),
				el('p', { class: 'cfu-group-search' }, el('label', { for: 'cfu-delete-group-search' }, t(APP, 'Add a group')), search),
				el('ul', { class: 'cfu-group-results' }),
				el('p', { class: 'cfu-hint', id: 'cfu-delete-group-status', role: 'status' }))
		}
		renderDeleteOff()
		const list = box.querySelector('.cfu-group-list')
		if (deleteGroupsInvalid) {
			// TRANSLATORS: a warning above the list of groups; a "Clear the list" button follows
			list.replaceChildren(el('p', { class: 'cfu-off-note' }, t(APP, 'The list of groups stored on the server is not valid, so nobody can use this.'), ' ',
				el('button', { type: 'button', onclick: () => saveDeleteGroups(() => []) }, t(APP, 'Clear the list'))))
			return
		}
		list.replaceChildren(deleteGroups.length === 0
			? el('p', { class: 'cfu-empty' }, t(APP, 'No group yet: nobody can use it.'))
			: el('ul', { class: 'cfu-groups' }, deleteGroups.map((group) => el('li', {},
				el('span', {}, accountLabel(group)),
				// TRANSLATORS: after the name of a group that was chosen, and that Nextcloud does not know (any more)
				group.exists === false ? el('span', { class: 'cfu-warning' }, t(APP, 'This group does not exist.')) : null,
				// TRANSLATORS: the name of a button, for screen readers: {group} is the name of a group on a list
				el('button', { type: 'button', 'aria-label': t(APP, 'Remove {group}', { group: accountLabel(group) }), onclick: () => saveDeleteGroups((ids) => ids.filter((id) => id !== group.id)) }, t(APP, 'Remove'))))))
	}

	function setGroupStatus(text) {
		root.querySelector('#cfu-delete-group-status').textContent = text
	}

	/** Draws the groups that match, without those already chosen, as buttons that add one. */
	async function searchGroups(text) {
		const seq = ++groupSearchSeq
		const results = root.querySelector('.cfu-group-results')
		if (text.trim() === '') {
			results.replaceChildren()
			setGroupStatus('')
			return
		}
		const answer = await api('GET', '/groups?search=' + encodeURIComponent(text.trim()))
		if (seq !== groupSearchSeq) {
			return
		}
		const others = answer.groups.filter((group) => !deleteGroups.some((g) => g.id === group.id))
		results.replaceChildren(...others.map((group) => el('li', {},
			// TRANSLATORS: the name of a button, for screen readers: {group} is the name of a group found by a search
			el('button', { type: 'button', 'aria-label': t(APP, 'Add {group}', { group: accountLabel(group) }), onclick: () => saveDeleteGroups((ids) => ids.includes(group.id) ? ids : ids.concat([group.id])) }, accountLabel(group)))))
		// TRANSLATORS: under a search field for groups, when the list above is cut short
		setGroupStatus(answer.more ? t(APP, 'More groups match. Type more of the name.')
			// TRANSLATORS: under a search field for groups: no group with that name, or all of them are chosen already
			: others.length === 0 ? t(APP, 'No other group matches.')
				// TRANSLATORS: under a search field for groups, below the groups it found
				: t(APP, 'Groups found: {count}', { count: formatCount(others.length) }))
	}

	/**
	 * Changes the list of groups: change(ids) gives the new ids from those the server has now, so that a change another
	 * administrator made meanwhile stays. The list is then drawn as the server answers it. The buttons wait meanwhile.
	 */
	async function saveDeleteGroups(change) {
		if (savingDeleteGroups) {
			return
		}
		savingDeleteGroups = true
		const box = root.querySelector('#cfu-delete-groups')
		const used = document.activeElement
		const buttons = [...box.querySelectorAll('button')]
		buttons.forEach((b) => { b.disabled = true })
		setGroupStatus('')
		let failed = true
		try {
			const now = await api('GET', '/settings')
			takeDeleteSettings(await api('PUT', '/settings', { deleteWithVersionsGroups: change(now.deleteWithVersionsGroups || []) }))
			// an answer to an earlier search is not drawn over the new list
			groupSearchSeq++
			failed = false
		} catch (e) {
			showError(e)
		} finally {
			savingDeleteGroups = false
		}
		if (failed) {
			buttons.forEach((b) => { b.disabled = false })
			if (box.contains(used)) {
				used.focus()
			}
			return
		}
		renderDeleteGroups()
		const search = root.querySelector('#cfu-delete-group-search')
		search.value = ''
		root.querySelector('.cfu-group-results').replaceChildren()
		// the button that was used is gone
		search.focus()
		setGroupStatus(t(APP, 'Saved'))
	}

	/**
	 * The copies that the hourly job has not finished with, when there are any. One that has failed says why, and can be
	 * deleted without being overwritten. A key that has to go back to its file has no button: its only copy is there.
	 */
	async function renderWaiting() {
		const box = root.querySelector('#cfu-delete-waiting')
		if (!box) {
			return
		}
		const { total, copies } = await api('GET', '/delete-pending')
		if (total === 0) {
			box.replaceChildren()
			return
		}
		const kinds = {
			// TRANSLATORS: one of the copies Nextcloud keeps of a file: the file itself
			file: t(APP, 'File'),
			// TRANSLATORS: one of the copies Nextcloud keeps of a file: an older version of it
			version: t(APP, 'Version'),
			// TRANSLATORS: one of the copies Nextcloud keeps of a file: a small picture of it
			preview: t(APP, 'Preview'),
			// TRANSLATORS: one of the copies Nextcloud keeps of a file: what the text editor stores of it
			editor: t(APP, 'Text editor data'),
			// TRANSLATORS: kept beside a file by Nextcloud's server-side encryption: the key that the file is read with
			key: t(APP, 'Encryption key'),
		}
		const why = {
			// TRANSLATORS: why a copy of a deleted file could not be overwritten
			name: t(APP, 'Nextcloud could not delete it.'),
			// TRANSLATORS: why a copy of a deleted file could not be overwritten
			write: t(APP, 'The server could not write to it.'),
			// TRANSLATORS: why a copy of a deleted file could not be overwritten
			read: t(APP, 'Its hidden folder is missing or cannot be read.'),
			// TRANSLATORS: below the words "Encryption key": why this key of a file is in the list
			key: t(APP, 'The file that it belongs to was not deleted, but the server could not put the key back. Nobody can open the file until it does.'),
		}
		box.replaceChildren(el('div', {},
			// TRANSLATORS: a heading, above a list of copies of files whose deletion has not finished
			el('h3', {}, t(APP, 'Unfinished deletions')),
			// TRANSLATORS: under the heading "Unfinished deletions"
			el('p', { class: 'settings-hint' }, t(APP, 'An hourly job tries to finish them.')),
			el('ul', { class: 'cfu-waiting' }, copies.map((copy) => el('li', {},
				// TRANSLATORS: a copy of a deleted file: {kind} is "File", "Version", "Preview" or "Encryption key", {user} the account that asked to delete it, {time} when
				el('p', {}, t(APP, '{kind}, requested by {user}, {time}', { kind: kinds[copy.kind] || copy.kind, user: copy.user, time: formatTime(copy.createdAt) })),
				el('p', { class: 'cfu-path' }, el('code', { dir: 'ltr' }, copy.link)),
				copy.failed
					? el('p', { class: 'cfu-off-note' }, why[copy.error] || why.write, ' ',
						copy.error === 'key' ? null : el('button', { type: 'button', onclick: (event) => giveUpWaiting(copy, event.currentTarget) },
							// a copy that cannot be reached cannot be deleted either, and one of a file that is still there must not be
							copy.error === 'read' || !copy.deleted ? t(APP, 'Remove from this list') : t(APP, 'Delete without overwriting')))
					: null))),
			// TRANSLATORS: below a list that shows only the first entries; {count} is how many more there are
			total > copies.length ? el('p', {}, t(APP, 'And {count} more.', { count: formatCount(total - copies.length) })) : null))
	}

	async function giveUpWaiting(copy, button) {
		button.disabled = true
		try {
			await api('DELETE', '/delete-pending/' + copy.id)
			await renderWaiting()
			const next = root.querySelector('#cfu-delete-waiting button')
			if (next) {
				next.focus()
			}
		} catch (e) {
			button.disabled = false
			button.focus()
			showError(e)
		}
	}

	/** What the server says of its disks and its audit log. */
	async function renderServerFacts() {
		const disks = root.querySelector('#cfu-delete-disks')
		const audit = root.querySelector('#cfu-delete-audit')
		if (!disks || !audit) {
			return
		}
		let facts
		try {
			facts = await api('GET', '/server-facts')
		} catch (e) {
			disks.replaceChildren(el('p', {}, t(APP, 'Unknown')))
			audit.replaceChildren(el('p', {}, t(APP, 'Unknown')))
			throw e
		}
		disks.replaceChildren(...diskLines(facts.storage))
		audit.replaceChildren(...auditLines(facts.audit))
	}

	function diskLines(storage) {
		if (storage.type === 'object') {
			return [el('p', {}, t(APP, 'Nextcloud keeps its files in object storage. Copies are deleted there, not overwritten.'))]
		}
		const unknown = () => t(APP, 'Unknown')
		const rows = storage.places.map((place) => el('tr', {},
			el('td', { class: 'cfu-path' }, place.path),
			el('td', {}, place.fileSystem || unknown(),
				// TRANSLATORS: under the name of a file system such as btrfs or ZFS, which writes changes to a new place on the disk
				place.kind === 'copy_on_write' ? el('span', { class: 'cfu-sub' }, t(APP, 'Copy-on-write: an overwrite can leave the old data on the disk until its space is used again.')) : null,
				// TRANSLATORS: under the name of a network file system such as nfs
				place.kind === 'remote' ? el('span', { class: 'cfu-sub' }, t(APP, 'On another machine, whose disks cannot be seen from here.')) : null),
			el('td', {}, place.rotating === null ? unknown() : place.rotating ? t(APP, 'Yes') : t(APP, 'No'),
				// TRANSLATORS: under "No" in the column "Rotating disk"
				place.rotating === false ? el('span', { class: 'cfu-sub' }, t(APP, 'An SSD can keep the old data after an overwrite.')) : null)))
		return [
			el('div', { class: 'cfu-scroll' }, el('table', { class: 'cfu-table' },
				el('thead', {}, el('tr', {},
					el('th', { scope: 'col' }, t(APP, 'Folder')),
					// TRANSLATORS: column heading: the kind of file system a folder is on, such as ext4
					el('th', { scope: 'col' }, t(APP, 'File system')),
					// TRANSLATORS: column heading: whether the disk is a hard disk with rotating platters (yes, no or unknown)
					el('th', { scope: 'col' }, t(APP, 'Rotating disk')))),
				el('tbody', {}, rows))),
			storage.more > 0 ? el('p', { class: 'cfu-hint' }, t(APP, 'More file systems, not listed: {count}', { count: formatCount(storage.more) })) : null,
		].filter(Boolean)
	}

	function auditLines(audit) {
		if (audit.app && audit.level) {
			return [el('p', {}, t(APP, 'Nextcloud records each use in its audit log.'))]
		}
		const commands = []
		if (!audit.app) {
			commands.push('occ app:enable admin_audit')
		}
		if (!audit.level) {
			commands.push('occ config:system:set log.condition apps ' + audit.nextCondition + ' --value=admin_audit')
		}
		// the app's name as Nextcloud's list of apps shows it
		const app = 'Auditing / Logging'
		const why = audit.app
			// TRANSLATORS: {app} is the name of a Nextcloud app; a command for the server's command line follows
			? t(APP, 'Not every use may be recorded: the server\'s log level can drop the entries of the app "{app}". This command lets them through:', { app })
			: audit.level
				// TRANSLATORS: {app} is the name of a Nextcloud app; a command for the server's command line follows
				? t(APP, 'No use is recorded: the app "{app}" is off. This command turns it on:', { app })
				// TRANSLATORS: {app} is the name of a Nextcloud app; two commands for the server's command line follow
				: t(APP, 'No use is recorded: the app "{app}" is off, and the server\'s log level could drop its entries. These commands change both:', { app })
		return [el('p', {}, why), ...commands.map(commandBlock)]
	}

	/* --- rules ---------------------------------------------------------------------------------------- */

	/* the newest list of rules asked for, and how many switch answers the page has drawn: an older list must not undo them */
	let loadSeq = 0
	let newestLoad = null
	let switchesDrawn = 0

	/** Reads the rules and draws them. A list overtaken by a newer one, or by a switch's answer, is not drawn. */
	function loadRules() {
		const seq = ++loadSeq
		const switches = switchesDrawn
		const load = api('GET', '/rules').then((data) => {
			if (seq !== loadSeq) {
				// a newer list is on its way: that one is drawn, and this caller waits for it
				return newestLoad
			}
			if (switchesDrawn !== switches) {
				// a switch's answer was drawn while this list was on its way: the list may be older than it
				return loadRules()
			}
			rules = data.rules
			deletedRules = data.deletedRules || []
			renderRules()
			renderViolationFilter()
		})
		newestLoad = load
		return load
	}

	function describe(rule) {
		const names = rule.kinds.map(kindLabel)
		const extensions = rule.extensions.map((e) => '.' + e)
		const all = listOf(names.concat(extensions))
		return rule.list === 'allow' ? t(APP, 'Accepts only: {types}', { types: all }) : t(APP, 'Accepts anything but: {types}', { types: all })
	}

	/** A list in the user's language: commas, or what the language uses instead. */
	function listOf(items) {
		try {
			return new Intl.ListFormat(LANGUAGE, { style: 'narrow', type: 'conjunction' }).format(items)
		} catch (e) {
			return items.join(', ')
		}
	}

	/** An account as the page names it: its display name, with the user id when they differ. */
	function accountLabel(account) {
		return account.name && account.name !== account.id ? account.name + ' (' + account.id + ')' : account.id
	}

	function renderRules() {
		const box = root.querySelector('#cfu-rules')
		const newBox = root.querySelector('#cfu-rule-new')
		// an editor inside a rule leaves the page while the list is drawn again: where the focus was in it, to put it back
		const active = editor && editor.form.contains(document.activeElement) ? document.activeElement : null
		const selection = active && typeof active.selectionStart === 'number' ? [active.selectionStart, active.selectionEnd] : null
		// a button of the table or the rule's details had the focus: the same button of the new table gets it back
		const focusKey = !active && document.activeElement && document.activeElement.dataset ? document.activeElement.dataset.focus : undefined
		// the open rule was deleted (here or by another administrator): nothing is open
		if (openRuleId !== null && !rules.some((r) => String(r.id) === openRuleId)) {
			openRuleId = null
			setAddress(null)
		}
		if (newBox) {
			newBox.replaceChildren(newRuleButton())
		}
		// in a narrow window the table scrolls sideways: the new table keeps the place, so the column just used stays in view
		const scrolled = box.querySelector('.cfu-rules-scroll')
		const scrollLeft = scrolled ? scrolled.scrollLeft : 0
		box.replaceChildren(rules.length === 0 ? el('p', { class: 'cfu-empty' }, t(APP, 'No rules yet.')) : rulesTable())
		const scroller = box.querySelector('.cfu-rules-scroll')
		if (scroller && scrollLeft) {
			scroller.scrollLeft = scrollLeft
		}
		const edited = editor && editor.ruleId !== null ? rules.find((r) => String(r.id) === editor.ruleId) : null
		if (edited) {
			editor.followEnabled(edited.enabled !== false)
		}
		placeEditor()
		if (active && editor && editor.form.contains(active) && document.activeElement !== active) {
			active.focus({ preventScroll: true })
			if (selection) {
				active.setSelectionRange(selection[0], selection[1])
			}
		} else if (focusKey) {
			const again = root.querySelector('[data-focus="' + focusKey + '"]')
			if (again && document.activeElement !== again) {
				again.focus({ preventScroll: true })
			}
		}
	}

	/* the columns of the rules table: key, heading, how a rule sorts in it, and which order a first click gives */
	const COLUMNS = [
		// TRANSLATORS: column heading of the table of folder rules: the rule's name
		{ key: 'name', label: () => t(APP, 'Rule'), first: 1, value: (r) => r.name },
		// TRANSLATORS: column heading of the table of folder rules: what the rule does with a file that breaks it (it refuses and reports it, or it only reports it)
		{ key: 'mode', label: () => t(APP, 'Mode'), first: 1, value: modeLabel },
		// TRANSLATORS: column heading of the table of folder rules: how many folders the rule covers
		{ key: 'folders', label: () => t(APP, 'Folders'), first: -1, value: (r) => r.tagMissing ? -1 : folderCount(r) + (r.foldersMoreAtLeast ? 1 : 0) },
		// TRANSLATORS: column heading of the table of folder rules: how many administrators the rule does not judge
		{ key: 'exempt', label: () => t(APP, 'Exempt administrators'), first: -1, value: exemptCount },
		// TRANSLATORS: column heading of the table of folder rules: how many reports of files that broke the rule are kept (within the age limit; an administrator may have deleted some)
		{ key: 'reports', label: () => t(APP, 'Reports'), first: -1, value: (r) => r.reports || 0 },
		// TRANSLATORS: column heading of the table of folder rules: the administrator who created the rule
		{ key: 'createdBy', label: () => t(APP, 'Created by'), first: 1, value: (r) => r.createdBy ? (r.createdByName || r.createdBy) : null },
		// TRANSLATORS: column heading of the table of folder rules: when the rule was last changed, and by whom
		{ key: 'updated', label: () => t(APP, 'Last changed'), first: -1, value: (r) => r.updatedAt || 0 },
		// TRANSLATORS: column heading of the table of folder rules: whether the rule is switched on; the column holds a switch per rule
		{ key: 'enabled', label: () => t(APP, 'On'), first: 1, value: (r) => r.enabled ? 1 : 0 },
	]

	function modeLabel(rule) {
		// TRANSLATORS: what the rule does with a file that breaks it (it refuses and reports it, or it only reports it); not a command
		return rule.mode === 'enforce' ? t(APP, 'Refuses and reports') : t(APP, 'Only reports')
	}

	/** How many files and folders carry the rule's tag, as far as the server counted them. */
	function folderCount(rule) {
		return rule.folders.length + (rule.foldersMore || 0)
	}

	/** How many administrators the rule exempts now (an id it keeps that is not exempt now does not count). */
	function exemptCount(rule) {
		return (rule.exemptAccountDetails || []).filter((a) => a.administrator).length
	}

	function formatCount(count) {
		try {
			return new Intl.NumberFormat(LANGUAGE).format(count)
		} catch (e) {
			return String(count)
		}
	}

	/** The rules in the table's order: by the chosen column, a value that is missing ("Not recorded") last either way; ties by name. */
	function sortedRules() {
		const column = COLUMNS.find((c) => c.key === sortBy.key) || COLUMNS[0]
		let collator
		try {
			collator = new Intl.Collator(LANGUAGE, { numeric: true, sensitivity: 'base' })
		} catch (e) {
			collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' })
		}
		const compare = (a, b) => typeof a === 'number' && typeof b === 'number' ? a - b : collator.compare(String(a), String(b))
		return rules.slice().sort((x, y) => {
			const a = column.value(x)
			const b = column.value(y)
			if ((a === null) !== (b === null)) {
				return a === null ? 1 : -1
			}
			const order = a === null ? 0 : sortBy.dir * compare(a, b)
			return order || collator.compare(x.name, y.name) || x.id - y.id
		})
	}

	function sortTable(key) {
		const column = COLUMNS.find((c) => c.key === key)
		sortBy = sortBy.key === key ? { key, dir: -sortBy.dir } : { key, dir: column.first }
		renderRules()
	}

	function rulesTable() {
		const head = COLUMNS.map((c) => {
			const sorted = sortBy.key === c.key
			return el('th', { scope: 'col', 'aria-sort': sorted ? (sortBy.dir === 1 ? 'ascending' : 'descending') : null },
				el('button', { type: 'button', class: 'cfu-sort', 'data-focus': 'sort-' + c.key, onclick: () => sortTable(c.key) },
					el('span', { id: 'cfu-col-' + c.key }, c.label()),
					el('span', { class: 'cfu-sort-mark', 'aria-hidden': 'true' }, sorted ? (sortBy.dir === 1 ? ' ▲' : ' ▼') : '')))
		})
		const body = []
		for (const rule of sortedRules()) {
			body.push(ruleRow(rule))
			if (String(rule.id) === openRuleId) {
				body.push(el('tr', { class: 'cfu-details-row' + (rule.enabled ? '' : ' cfu-off') },
					el('td', { colspan: COLUMNS.length, id: 'cfu-rule-details-' + rule.id }, renderRule(rule))))
			}
		}
		return el('div', { class: 'cfu-scroll cfu-rules-scroll' }, el('table', { class: 'grid cfu-table cfu-rules-table', 'aria-labelledby': 'cfu-rules-title' },
			el('thead', {}, el('tr', {}, head)),
			el('tbody', {}, body)))
	}

	/** A rule's row: its name opens its details; the last cell holds its switch. */
	function ruleRow(rule) {
		const id = String(rule.id)
		const open = openRuleId === id
		const exact = (seconds) => seconds ? formatTime(seconds) : null
		const createdBy = !rule.createdBy
			// TRANSLATORS: in the column "Created by", for a rule made before the app recorded who made it
			? el('span', { class: 'cfu-hint' }, t(APP, 'Not recorded'))
			: rule.createdByName || rule.createdBy
		return el('tr', { class: 'cfu-rule-row' + (rule.enabled ? '' : ' cfu-off') + (open ? ' cfu-open' : '') },
			el('th', { scope: 'row' },
				el('button', {
					type: 'button',
					class: 'cfu-rule-name',
					id: 'cfu-rule-name-' + id,
					'aria-expanded': open ? 'true' : 'false',
					'aria-controls': open ? 'cfu-rule-details-' + id : null,
					'data-focus': 'open-' + id,
					onclick: () => toggleRule(rule),
				}, rule.name),
				// TRANSLATORS: under a rule's name in the table of folder rules: the rule is switched off
				rule.enabled ? null : el('span', { class: 'cfu-sub' }, t(APP, 'Switched off'))),
			el('td', {}, modeLabel(rule)),
			el('td', { class: 'cfu-num' }, rule.tagMissing
				// TRANSLATORS: in the column "Folders": the rule's tag was deleted in Nextcloud, so the rule covers no folder
				? el('span', { class: 'cfu-warning' }, t(APP, 'Tag deleted'))
				: rule.foldersMoreAtLeast
					// TRANSLATORS: in the column "Folders": there are more folders than the page counts
					? t(APP, 'more than {count}', { count: formatCount(folderCount(rule)) })
					: formatCount(folderCount(rule))),
			el('td', { class: 'cfu-num' }, formatCount(exemptCount(rule))),
			el('td', { class: 'cfu-num' }, rule.reports > 0
				? el('button', {
					type: 'button',
					class: 'cfu-link-button',
					'data-focus': 'reports-' + id,
					// TRANSLATORS: the tooltip of a number of reports: a click shows them in the list of reports below
					title: t(APP, 'Show the reports of this rule'),
					onclick: () => showReportsOf(rule),
				}, formatCount(rule.reports))
				: formatCount(0)),
			el('td', { title: exact(rule.createdAt) }, createdBy),
			el('td', { title: exact(rule.updatedAt) },
				el('span', { class: 'cfu-nowrap' }, rule.updatedAt ? formatWhen(rule.updatedAt) : ''),
				rule.updatedBy ? el('span', { class: 'cfu-sub' }, rule.updatedByName || rule.updatedBy) : null),
			el('td', {}, el('button', {
				type: 'button',
				role: 'switch',
				class: 'cfu-switch',
				'aria-checked': rule.enabled ? 'true' : 'false',
				'aria-labelledby': 'cfu-rule-name-' + id,
				// TRANSLATORS: the tooltip of a rule's switch: the rule is switched on, or it is switched off
				title: rule.enabled ? t(APP, 'Switched on') : t(APP, 'Switched off'),
				'aria-busy': switching.has(id) ? 'true' : null,
				'data-focus': 'switch-' + id,
				onclick: () => switchRule(rule, !rule.enabled),
			}, el('span', { class: 'cfu-switch-knob', 'aria-hidden': 'true' }))))
	}

	/** Opens the rule's details under its row, closing whatever else was open; closes them when they are open. */
	function toggleRule(rule) {
		const id = String(rule.id)
		if (!mayCloseEditor(openRuleId === id ? null : id)) {
			return
		}
		openRuleId = openRuleId === id ? null : id
		setAddress(openRuleId)
		renderRules()
	}

	/**
	 * The open editor may close: it is not open, it belongs to the rule that stays open (keepRuleId), it holds nothing
	 * typed, or the administrator agrees to lose what was typed. It is then closed.
	 */
	function mayCloseEditor(keepRuleId) {
		if (!editor || (keepRuleId !== null && editor.ruleId === keepRuleId)) {
			return true
		}
		if (editor.dirty()) {
			const question = editor.name === null
				// TRANSLATORS: asked before the editor of a new rule closes with what was typed in it
				? t(APP, 'Discard the new rule?')
				// TRANSLATORS: asked before a rule's editor closes with changes that were not saved
				: t(APP, 'Discard what you changed in the rule "{name}"?', { name: editor.name })
			if (!window.confirm(question)) {
				return false
			}
		}
		editor = null
		placeEditor()
		return true
	}

	/** The open rule in the page's address (#rule-12), so that a reload or a link opens it again; no history entry. */
	function setAddress(ruleId) {
		try {
			const url = new URL(window.location.href)
			const next = url.pathname + url.search + (ruleId === null ? '' : '#rule-' + ruleId)
			// compared with the address as it is: an emptied one ends in a bare "#", which location.hash does not show
			if (next !== window.location.href.slice(url.origin.length)) {
				window.history.replaceState(window.history.state, '', next)
			}
		} catch (e) {
			// the address stays as it is
		}
	}

	/** The rule id the address names (#rule-12), or null. */
	function addressedRule() {
		const match = /^#rule-(\d+)$/.exec(window.location.hash)
		return match ? match[1] : null
	}

	/**
	 * Follows an address changed on the page: opens the rule it names; one that names no existing rule is put back; one
	 * without a rule (emptied, or Back to the address before a rule was opened) closes the open rule.
	 */
	function openAddressedRule() {
		const id = addressedRule()
		if (id === openRuleId) {
			return
		}
		if (id === null) {
			if (!mayCloseEditor(null)) {
				setAddress(openRuleId)
				return
			}
			openRuleId = null
			setAddress(null)
			renderRules()
			return
		}
		if (!rules.some((r) => String(r.id) === id)) {
			setAddress(openRuleId)
			return
		}
		if (!mayCloseEditor(id)) {
			setAddress(openRuleId)
			return
		}
		openRuleId = id
		renderRules()
		const row = root.querySelector('#cfu-rule-name-' + id)
		if (row) {
			row.closest('tr').scrollIntoView({ block: 'start' })
		}
	}

	/** Switches a rule on or off from its row; off asks first. The editor of the rule follows. */
	async function switchRule(rule, on) {
		const id = String(rule.id)
		if (switching.has(id)) {
			return
		}
		// TRANSLATORS: asked before a rule is switched off; {name} is the rule's name
		if (!on && !window.confirm(t(APP, 'Switch off the rule "{name}"? Files in its folders will be neither refused nor reported until it is switched on again.', { name: rule.name }))) {
			return
		}
		switching.add(id)
		const button = root.querySelector('[data-focus="switch-' + id + '"]')
		if (button) {
			button.setAttribute('aria-busy', 'true')
		}
		let saved = null
		try {
			saved = await api('PUT', '/rules/' + rule.id + '/enabled', { enabled: on })
		} catch (e) {
			showError(e)
		} finally {
			switching.delete(id)
			// a redraw replaces the button; when none comes (a refusal, then a failed reload), this one is not busy any more
			if (button) {
				button.removeAttribute('aria-busy')
			}
		}
		if (saved && saved.id !== undefined) {
			// the answer is the rule's settings and authors; its folders and counts stay as the page has them
			rules = rules.map((r) => String(r.id) === id ? Object.assign({}, r, saved) : r)
			switchesDrawn++
			renderRules()
			return
		}
		// refused or unclear: the page shows what the server has
		try {
			await loadRules()
		} catch (e) {
			showError(e)
		}
	}

	/** The list of reports, filtered to the rule. */
	function showReportsOf(rule) {
		violationsRule = String(rule.id)
		violationsDay = ''
		const day = root.querySelector('#cfu-violations-before')
		if (day) {
			day.value = ''
		}
		violationsOffset = 0
		setViolationsStatus('')
		renderViolationFilter()
		renderViolations().then(() => {
			const select = root.querySelector('#cfu-violations-rule')
			if (select) {
				select.scrollIntoView({ block: 'start' })
				select.focus({ preventScroll: true })
			}
		}).catch(showError)
	}

	/** The place for the editor of a rule, in the rule's box; null when the list has no such rule. */
	function ruleSlot(ruleId) {
		return ruleId === null ? null : Array.from(root.querySelectorAll('.cfu-rule-editor-slot')).find((s) => s.dataset.rule === ruleId) || null
	}

	/**
	 * Puts the open editor where it belongs: in the details of the rule it edits, or under "New rule" for a new rule.
	 * The editor of a rule that is gone (deleted by another administrator) goes under "New rule" too, so that what was
	 * typed stays; saving it gets the server's answer.
	 */
	function placeEditor() {
		const slot = editor ? ruleSlot(editor.ruleId) || root.querySelector('#cfu-rule-editor') : null
		for (const other of root.querySelectorAll('.cfu-rule-editor-slot, #cfu-rule-editor')) {
			if (other !== slot) {
				other.replaceChildren()
			}
		}
		if (slot && editor.form.parentNode !== slot) {
			slot.replaceChildren(editor.form)
		}
	}

	function closeEditor() {
		editor = null
		placeEditor()
	}

	/** After an editor closes, the focus goes back to the button that opened it: the rule's Edit, or New rule. */
	function focusOpener(ruleId) {
		const button = (ruleId !== null && root.querySelector('[data-focus="edit-' + ruleId + '"]')) || root.querySelector('[data-focus="new"]')
		if (button) {
			button.focus()
		}
	}

	function newRuleButton() {
		return el('button', { type: 'button', class: 'primary', 'data-focus': 'new', onclick: () => openEditor(null) }, t(APP, 'New rule'))
	}

	/** When and by whom: the exact time, and below it the administrator, if one is known. */
	function when(seconds, uid, name) {
		return [el('dd', {}, seconds ? formatTime(seconds) : ''), uid ? el('dd', {}, name || uid) : null]
	}

	function offNote() {
		// TRANSLATORS: at the top of a switched-off rule's details and of its folder preview
		return t(APP, 'Switched off: this rule judges and reports nothing until it is switched on again.')
	}

	/**
	 * The mark the rule gives its folders' icons in Files, and why (the API's "mark" and "markWhy"); null for a rule that
	 * is switched off or whose tag was deleted, which their own notes explain.
	 */
	function markLine(rule) {
		if (rule.tagMissing || rule.markWhy === 'off') {
			return null
		}
		let text = null
		if (rule.mark === 'containers') {
			// TRANSLATORS: in a folder rule's details. "Files" is Nextcloud's Files app; the CryptoCult mark is CryptoCult's logo, a small picture on the icons of the rule's folders; a filter is a funnel picture
			text = t(APP, 'In Files, its folders show the CryptoCult mark; where an overwrite cannot be refused, they show a filter.')
		} else if (rule.mark === 'types' && rule.markWhy === 'names_only') {
			// TRANSLATORS: in a folder rule's details. "Files" is Nextcloud's Files app; a filter is a funnel picture on the icons of the rule's folders, the CryptoCult mark is CryptoCult's logo
			text = t(APP, 'In Files, its folders show a filter, not the CryptoCult mark, because the content is not checked.')
		} else if (rule.mark === 'types' && rule.markWhy === 'more_always_allowed') {
			// TRANSLATORS: in a folder rule's details. "Files" is Nextcloud's Files app; a filter is a funnel picture, the CryptoCult mark is CryptoCult's logo; lock and temporary files are those Office and the systems write beside documents
			text = t(APP, 'In Files, its folders show a filter, not the CryptoCult mark, because the rule always accepts other files besides the usual lock and temporary files.')
		} else if (rule.mark === 'types') {
			// TRANSLATORS: in a folder rule's details. "Files" is Nextcloud's Files app; a filter is a funnel picture on the icons of the rule's folders
			text = t(APP, 'In Files, its folders show a filter.')
		} else if (rule.markWhy === 'report') {
			// TRANSLATORS: in a folder rule's details. "Files" is Nextcloud's Files app; a mark is a small picture on the icons of the rule's folders
			text = t(APP, 'In Files, its folders show no mark, because the rule only reports.')
		} else if (rule.markWhy === 'tag') {
			// TRANSLATORS: in a folder rule's details. "Files" is Nextcloud's Files app; a restricted tag is one that users see and only administrators may assign
			text = t(APP, 'In Files, its folders show no mark, because the rule\'s tag is no longer restricted.')
		}
		return text === null ? null : el('p', { class: 'cfu-hint' }, text)
	}

	/** The open rule's details, under its row. */
	function renderRule(rule) {
		const checks = !rule.contentCheck
			? t(APP, 'Judged by names only.')
			: rule.refuseCannotTell
				? t(APP, 'Content checked; a file the check cannot decide on is refused.')
				: t(APP, 'Content checked; a file the check cannot decide on is let through and reported.')
		const exempt = rule.exemptAccountDetails || []
		// on Kraken's Sandbox tag (a rule made before Kraken stored it): its folders can no longer change
		const sandbox = rule.sandboxTag === true
		return el('div', { class: 'cfu-rule' },
			// the row above shows the name; the heading names the details for those who move through the page by headings
			el('h3', { class: 'hidden-visually' }, rule.name),
			rule.enabled ? null : el('p', { class: 'cfu-off-note' }, offNote()),
			// TRANSLATORS: on a folder rule; Kraken is an administration tool; a Sandbox is a Team folder for training whose contents get deleted
			sandbox ? el('p', { class: 'cfu-off-note' }, t(APP, 'This rule uses the Sandbox tag: its folders can no longer be added or removed.')) : null,
			el('p', {}, describe(rule)),
			el('p', { class: 'cfu-hint' }, checks),
			// TRANSLATORS: "Files" is the name of Nextcloud's Files app
			rule.tagMissing ? null : el('p', { class: 'cfu-hint' }, t(APP, 'Tag in Files: {tag}', { tag: rule.tagName || '?' })),
			markLine(rule),
			el('dl', { class: 'cfu-facts' },
				// TRANSLATORS: a label in a rule's details, before when the rule was created
				el('dt', {}, t(APP, 'Created')), when(rule.createdAt, null, ''),
				// TRANSLATORS: a label in a rule's details, before the administrator who created the rule
				el('dt', {}, t(APP, 'Created by')), rule.createdBy
					? el('dd', {}, rule.createdByName || rule.createdBy)
					// TRANSLATORS: in a rule's details after "Created by", for a rule made before the app recorded who made it
					: el('dd', { class: 'cfu-hint' }, t(APP, 'Not recorded')),
				el('dt', {}, t(APP, 'Last changed')), when(rule.updatedAt, rule.updatedBy, rule.updatedByName)),
			// TRANSLATORS: a heading: the folders that the rule covers
			el('h4', {}, t(APP, 'Folders')),
			rule.tagMissing
				? el('p', { class: 'cfu-hint' }, t(APP, 'The rule\'s tag was deleted in Nextcloud, so the rule covers no folder. Delete the rule and create it again.'))
				: [rule.folders.length === 0 ? el('p', { class: 'cfu-hint' }, t(APP, 'No folder has this rule yet.')) : foldersTable(rule, sandbox),
					sandbox ? null : el('p', {},
						// TRANSLATORS: a button that opens a dialog to choose one of the user's folders for the rule
						el('button', { type: 'button', onclick: () => chooseFolder(rule) }, t(APP, 'Add a folder…')))],
			// TRANSLATORS: a heading: administrators whose writes the rule does not judge
			el('h4', {}, t(APP, 'Exempt administrators')),
			exempt.length === 0
				// TRANSLATORS: under the heading "Exempt administrators": no administrator is exempt from this rule
				? el('p', { class: 'cfu-hint' }, t(APP, 'None'))
				// an id the rule keeps but that is not exempt now is listed as such: it is exempt again once its account is
				// an administrator again
				: el('ul', { class: 'cfu-list' }, exempt.map((a) => a.administrator ? el('li', {}, accountLabel(a)) : el('li', { class: 'cfu-hint' }, notExemptNow(a)))),
			rule.tagMissing || sandbox ? null : filesHint(rule),
			el('p', { class: 'cfu-rule-actions' },
				el('button', { type: 'button', 'data-focus': 'edit-' + rule.id, onclick: () => openEditor(rule) }, t(APP, 'Edit')),
				// "error": Nextcloud's own red style for a button whose action is hard to undo
				// TRANSLATORS: a button that deletes the whole rule
				el('button', { type: 'button', class: 'error', onclick: () => deleteRule(rule) }, t(APP, 'Delete'))),
			el('div', { class: 'cfu-rule-editor-slot', 'data-rule': String(rule.id) }),
		)
	}

	/** The rule's folders; fixed: no way to take one out (a rule on Kraken's Sandbox tag). */
	function foldersTable(rule, fixed) {
		const rows = rule.folders.map((f) => el('tr', {},
			el('td', {}, folderPlace(f)),
			el('td', { class: 'cfu-actions' },
				// TRANSLATORS: a button that shows the files of this folder and which of them break the rule
				f.place === 'files' && f.isFolder ? el('button', { type: 'button', onclick: () => openPreview(rule, f) }, t(APP, 'Preview')) : null,
				// TRANSLATORS: a button that takes this folder out of the rule; the folder itself stays
				fixed ? null : el('button', { type: 'button', class: 'error', onclick: () => removeFolder(rule, f) }, t(APP, 'Remove from the rule')))))
		const more = rule.foldersMore > 0
			// TRANSLATORS: below a list: how many more items there are that the list does not show
			? el('p', { class: 'cfu-hint' }, rule.foldersMoreAtLeast ? t(APP, 'Not shown: more than {count}', { count: rule.foldersMore }) : t(APP, 'Not shown: {count}', { count: rule.foldersMore }))
			: null
		return [el('div', { class: 'cfu-scroll' }, el('table', { class: 'grid cfu-table cfu-folders' },
			el('thead', {}, el('tr', {},
				// TRANSLATORS: column heading: a folder that the rule covers, and where it is
				el('th', {}, t(APP, 'Folder')),
				el('th', {}, el('span', { class: 'hidden-visually' }, t(APP, 'Actions'))))),
			el('tbody', {}, rows))), more]
	}

	/** Where a folder that carries the rule is, said from the administrator's point of view. */
	function folderPlace(f) {
		const path = (text) => el('span', { class: 'cfu-path', dir: 'ltr' }, text)
		const note = (text) => el('span', { class: 'cfu-hint' }, ' ', text)
		switch (f.place) {
		case 'files':
			return [el('a', { href: f.link, class: 'cfu-path', dir: 'ltr' }, f.path),
				f.isFolder ? null : note(t(APP, '(a file)'))]
		case 'home':
			// TRANSLATORS: after the path of a folder that another user keeps in their own files; {user} is that user's name
			return [path(f.path), note(f.isFolder ? t(APP, '(a folder of {user})', { user: f.ownerName }) : t(APP, '(a file of {user})', { user: f.ownerName }))]
		case 'trash':
			// TRANSLATORS: after the name of a deleted folder; {user} is the user in whose trash it is
			return [path(f.path), note(t(APP, '(in the trash of {user})', { user: f.ownerName }))]
		case 'remote': {
			// TRANSLATORS: after a folder that another Nextcloud server shares: the rule sees only what is written to it through this server, and judges uploads by their names, not their content
			const remote = note(t(APP, '(shared from another server: the rule judges only what is written through this server, uploads by name only)'))
			return f.link
				? [el('a', { href: f.link, class: 'cfu-path', dir: 'ltr' }, f.path), remote]
				: [el('span', {}, f.isFolder ? t(APP, 'A folder shared from another server') : t(APP, 'A file shared from another server')), remote]
		}
		case 'elsewhere':
			return el('span', {}, f.isFolder ? t(APP, 'A folder that you cannot open in your Files') : t(APP, 'A file that you cannot open in your Files'))
		default:
			// TRANSLATORS: in the list of a rule's folders, for an item that was deleted for good
			return el('span', {}, t(APP, '(no longer exists)'))
		}
	}

	/** How to give a folder the rule's tag on the Files page, in the words that page shows. */
	function filesHint(rule) {
		if (!filesLabels.manage || !rule.tagName) {
			return null
		}
		return el('div', { class: 'cfu-howto' },
			// TRANSLATORS: a small heading above the steps that give a folder this rule's tag in the Files app
			el('h4', {}, t(APP, 'How to use this rule')),
			el('p', { class: 'cfu-hint' },
				// TRANSLATORS: {manage}, {apply} and {filter} are the names of a menu item, a button and a filter on the Files page, {tag} is the rule's tag as the Files page shows it; ⋯ is the menu button of the folder's row
				t(APP, 'In Files: open the folder\'s menu (⋯), choose "{manage}", tick "{tag}" and choose "{apply}". This needs the right to change the folder. The "{filter}" filter above the list of files only shows tagged files; it does not tag them.', {
					manage: filesLabels.manage,
					tag: filesLabels.restricted.replace('{displayName}', () => rule.tagName),
					apply: filesLabels.apply,
					filter: filesLabels.filter,
				})))
	}

	/** Nextcloud's own folder dialog, on the administrator's Files. */
	function chooseFolder(rule) {
		const dialogs = window.OC && window.OC.dialogs
		if (!dialogs || typeof dialogs.filepicker !== 'function') {
			showError(new Error(t(APP, 'Nextcloud\'s folder dialog is not available on this page.')))
			return
		}
		// TRANSLATORS: the title of the dialog that chooses a folder for the rule; {name} is the rule's name
		dialogs.filepicker(t(APP, 'A folder for the rule "{name}"', { name: rule.name }), (path) => addFolder(rule, path),
			false, ['httpd/unix-directory'], true, dialogs.FILEPICKER_TYPE_CHOOSE || 1, '/', { allowDirectoryChooser: true })
	}

	async function addFolder(rule, path) {
		if (typeof path !== 'string' || path.replace(/\//g, '') === '') {
			// the dialog gives "/" for its starting folder and for a choice in a view without folders, such as Recent
			showError(new Error(t(APP, 'No folder was chosen: open a folder in the dialog, then choose it. This page does not put a rule on the whole of your files.')))
			return
		}
		try {
			await api('POST', '/rules/' + rule.id + '/folders', { path })
			await loadRules()
		} catch (e) {
			showError(e)
		}
	}

	function formatSize(bytes) {
		const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte']
		let value = bytes
		let i = 0
		while (value >= 1024 && i < units.length - 1) {
			value /= 1024
			i++
		}
		try {
			return new Intl.NumberFormat(LANGUAGE, { style: 'unit', unit: units[i], unitDisplay: 'short', maximumFractionDigits: i === 0 ? 0 : 1 }).format(value)
		} catch (e) {
			return String(bytes)
		}
	}

	/** The files directly in a folder that carries the rule, those whose names break it marked; in a modal dialog. */
	async function openPreview(rule, folder) {
		let data
		try {
			data = await api('GET', '/rules/' + rule.id + '/folders/' + folder.fileId + '/preview')
		} catch (e) {
			showError(e)
			return
		}
		const mark = data.enforced
			// TRANSLATORS: beside a file in the preview of a folder: the file's name breaks the rule, and the rule refuses such files
			? t(APP, 'Its name breaks the rule: the rule would refuse an upload of it')
			// TRANSLATORS: beside a file in the preview of a folder: the file's name breaks the rule, and the rule only reports such files
			: t(APP, 'Its name breaks the rule: the rule would let an upload of it through and report it')
		const intro = !data.judged
			? t(APP, '"{feature}" is switched off: no file is checked, so none is marked.', { feature: FEATURES.folder_filter() })
			: rule.contentCheck
				? t(APP, 'Files whose names break this rule are marked. The preview judges names only; an upload is checked by its content too. Files that are already here stay as they are.')
				: t(APP, 'Files whose names break this rule are marked. Files that are already here stay as they are.')
		const table = el('table', { class: 'grid cfu-table' },
			el('thead', {}, el('tr', {},
				// TRANSLATORS: column heading: the name of a file or folder
				el('th', {}, t(APP, 'Name')),
				// TRANSLATORS: column heading: the size of a file
				el('th', {}, t(APP, 'Size')),
				// TRANSLATORS: column heading: when a file was last changed
				el('th', {}, t(APP, 'Modified')),
				// TRANSLATORS: column heading: what the rule says of the file
				el('th', {}, t(APP, 'Rule')))),
			el('tbody', {}, data.entries.map((e) => el('tr', { class: e.breaks ? 'cfu-breaks' : null },
				el('td', { class: 'cfu-path', dir: 'ltr' }, e.isFolder ? e.name + '/' : e.name),
				el('td', { class: 'cfu-nowrap' }, e.isFolder ? '' : formatSize(e.size)),
				el('td', { class: 'cfu-nowrap', title: formatTime(e.mtime) }, formatWhen(e.mtime)),
				el('td', {}, e.breaks ? mark : '')))))
		const close = el('button', { type: 'button', class: 'primary' }, t(APP, 'Close'))
		const dialog = el('dialog', { class: 'cfu-preview', 'aria-labelledby': 'cfu-preview-title' },
			// TRANSLATORS: the heading of the preview; {folder} is the folder's path, {name} the rule's name
			el('h3', { id: 'cfu-preview-title' }, t(APP, 'Preview of "{folder}" under the rule "{name}"', { folder: data.path, name: rule.name })),
			data.enabled === false ? el('p', { class: 'cfu-off-note' }, offNote()) : null,
			el('p', { class: 'cfu-hint' }, intro),
			data.entries.length === 0 ? el('p', { class: 'cfu-empty' }, t(APP, 'The folder is empty.')) : el('div', { class: 'cfu-scroll' }, table),
			data.more > 0 ? el('p', { class: 'cfu-hint' }, t(APP, 'Not shown: {count}', { count: data.more })) : null,
			el('p', { class: 'cfu-dialog-actions' },
				// TRANSLATORS: a link that opens the folder on Nextcloud's Files page
				el('a', { href: data.link, class: 'button' }, t(APP, 'Open in Files')),
				close))
		close.addEventListener('click', () => dialog.close())
		dialog.addEventListener('close', () => dialog.remove())
		root.append(dialog)
		dialog.showModal()
	}

	async function removeFolder(rule, folder) {
		// named as its row names it; an item that no longer exists goes without a question, as nothing of it is left
		if (folder.place !== 'gone') {
			const named = ['files', 'home', 'trash'].includes(folder.place) || (folder.place === 'remote' && !!folder.link)
			const question = named
				? (folder.isFolder
					// TRANSLATORS: asked before a folder is taken out of a rule; {path} is the folder, {rule} the rule's name
					? t(APP, 'Remove the folder "{path}" from the rule "{rule}"?', { path: folder.path, rule: rule.name })
					// TRANSLATORS: asked before a single file is taken out of a rule; {path} is the file, {rule} the rule's name
					: t(APP, 'Remove the file "{path}" from the rule "{rule}"?', { path: folder.path, rule: rule.name }))
				: (folder.isFolder
					// TRANSLATORS: asked before a folder whose path the page cannot show (shared from another server, or not in the administrator's files) is taken out of a rule
					? t(APP, 'Remove this folder from the rule "{rule}"?', { rule: rule.name })
					// TRANSLATORS: asked before a file whose path the page cannot show (shared from another server, or not in the administrator's files) is taken out of a rule
					: t(APP, 'Remove this file from the rule "{rule}"?', { rule: rule.name }))
			if (!window.confirm(question)) {
				return
			}
		}
		try {
			await api('DELETE', '/rules/' + rule.id + '/folders/' + folder.fileId)
			await loadRules()
		} catch (e) {
			showError(e)
		}
	}

	async function deleteRule(rule) {
		const question = rule.tagMissing
			? t(APP, 'Delete the rule "{name}"?', { name: rule.name })
			: t(APP, 'Delete the rule "{name}"? Its tag stays on the folders, without effect, until you remove it in Files.', { name: rule.name })
		if (!window.confirm(question)) {
			return
		}
		try {
			await api('DELETE', '/rules/' + rule.id)
			if (editor && editor.ruleId === String(rule.id)) {
				editor = null
			}
			await loadRules()
		} catch (e) {
			showError(e)
		}
	}

	/* --- rule editor ---------------------------------------------------------------------------------- */

	/** An id a rule keeps among its exempt accounts that is not exempt now: no longer an administrator, or gone. */
	function notExemptNow(account) {
		return account.name
			? t(APP, '{name}: not exempt now, the account is no longer an administrator', { name: accountLabel(account) })
			: t(APP, '{name}: not exempt now, the account no longer exists', { name: account.id })
	}

	/**
	 * The editor's choice of exempt administrators: a box per administrator, ticked for those the rule exempts; an id
	 * the rule keeps but that is no longer exempt (no longer an administrator, or gone) is listed with a button that
	 * takes it off. value() is the list to save, sorted; initial is the list the rule had.
	 */
	function exemptChoice(details) {
		const initial = details.map((a) => a.id).sort()
		// an id the rule keeps but that is no longer exempt gets its own row below, not a box: also a group row whose
		// account no longer exists, which the list of administrators can still name
		const staleIds = new Set(details.filter((a) => !a.administrator).map((a) => a.id))
		const offered = administrators.filter((a) => !staleIds.has(a.id))
		for (const a of details) {
			if (a.administrator && !offered.some((o) => o.id === a.id)) {
				offered.push({ id: a.id, name: a.name })
			}
		}
		const boxes = offered.map((a, i) => {
			const input = el('input', { type: 'checkbox', class: 'checkbox cfu-exempt', value: a.id, id: 'cfu-exempt-' + i, checked: initial.includes(a.id) })
			return el('p', {}, input, el('label', { for: input.id }, accountLabel(a)))
		})
		const kept = new Set(details.filter((a) => !a.administrator).map((a) => a.id))
		const stale = details.filter((a) => !a.administrator).map((a) => {
			const row = el('p', { class: 'cfu-hint' }, notExemptNow(a))
			row.append(' ', el('button', {
				type: 'button',
				onclick: () => {
					kept.delete(a.id)
					row.remove()
				},
			}, t(APP, 'Remove from the list')))
			return row
		})
		const fieldset = el('fieldset', { class: 'cfu-exempt-choice' },
			// TRANSLATORS: a heading: administrators whose writes the rule does not judge
			el('legend', {}, t(APP, 'Exempt administrators')),
			el('p', { class: 'cfu-hint' }, t(APP, 'The rule does not judge files that these administrators write into the folders it covers, with any client or app. The app records nothing about such files: no report, no notification, no log line. This is meant for an account that converts files in place, such as a synchronization service. Only an administrator can be exempt, and only while Nextcloud lets the account act as an administrator.')),
			// TRANSLATORS: a hint under a list of administrators whose files the folder rule does not refuse; "Files" is the Nextcloud app
			el('p', { class: 'cfu-hint' }, t(APP, 'In Files in the browser, a message tells such an administrator when the rule would have refused a file.')),
			boxes,
			administratorsMore ? el('p', { class: 'cfu-hint' }, t(APP, 'Only the first {count} administrators are listed here.', { count: administrators.length })) : null,
			stale)
		return {
			fieldset,
			initial,
			value: () => Array.from(new Set([...Array.from(fieldset.querySelectorAll('.cfu-exempt:checked')).map((i) => i.value), ...kept])).sort(),
		}
	}

	function openEditor(rule) {
		const ruleId = rule ? String(rule.id) : null
		if (editor && editor.ruleId === ruleId) {
			// already open for it: what was typed stays
			editor.form.querySelector('#cfu-name').focus()
			return
		}
		// another editor with unsaved changes stays unless the administrator lets them go
		if (!mayCloseEditor(null)) {
			return
		}
		if (!rule && openRuleId !== null) {
			// a new rule's editor opens above the table: the open rule closes
			openRuleId = null
			setAddress(null)
			renderRules()
		}
		const r = rule || { name: '', list: 'allow', kinds: [], extensions: [], contentCheck: true, refuseCannotTell: false, alwaysAllowed: defaultAlwaysAllowed, mode: 'enforce' }
		const name = el('input', { type: 'text', maxlength: 200, value: r.name, required: true, id: 'cfu-name' })
		const radio = (group, value, label, checked) => {
			const input = el('input', { type: 'radio', class: 'radio', name: group, value, id: group + '-' + value, checked })
			return el('p', {}, input, el('label', { for: input.id }, label))
		}
		const listChoice = el('fieldset', {},
			// TRANSLATORS: a heading; the two choices below complete the sentence
			el('legend', {}, t(APP, 'This folder accepts')),
			// TRANSLATORS: a choice that completes "This folder accepts"
			radio('cfu-list', 'allow', t(APP, 'only the types ticked below'), r.list === 'allow'),
			// TRANSLATORS: a choice that completes "This folder accepts"
			radio('cfu-list', 'deny', t(APP, 'anything but the types ticked below'), r.list === 'deny'))
		const groups = new Map()
		for (const kind of kinds) {
			if (!groups.has(kind.group)) {
				groups.set(kind.group, { label: kind.groupLabel, kinds: [] })
			}
			groups.get(kind.group).kinds.push(kind)
		}
		const kindBoxes = el('div', { class: 'cfu-kinds' }, Array.from(groups.values()).map((g) => el('fieldset', {},
			el('legend', {}, g.label),
			g.kinds.map((k) => {
				const input = el('input', { type: 'checkbox', class: 'checkbox cfu-kind', value: k.id, id: 'cfu-kind-' + k.id, checked: r.kinds.includes(k.id) })
				return el('p', {}, input, el('label', { for: input.id }, k.label, ' ', el('span', { class: 'cfu-ext', dir: 'ltr' }, k.extensions.map((e) => '.' + e).join(' '))))
			}))))
		const extensions = el('input', { type: 'text', id: 'cfu-extensions', dir: 'ltr', value: r.extensions.join(', ') })
		const content = el('input', { type: 'checkbox', class: 'checkbox', id: 'cfu-content', checked: r.contentCheck })
		const cannotTell = el('input', { type: 'checkbox', class: 'checkbox', id: 'cfu-cannot-tell', checked: r.refuseCannotTell })
		const always = el('textarea', { id: 'cfu-always', rows: 5, dir: 'ltr' })
		always.value = (r.alwaysAllowed || defaultAlwaysAllowed).join('\n')
		const exemptBox = exemptChoice(r.exemptAccountDetails || [])
		const modeChoice = el('fieldset', {},
			// TRANSLATORS: a heading; the two choices below say what the rule then does with the file
			el('legend', {}, t(APP, 'When a file breaks the rule')),
			// TRANSLATORS: a choice: what the rule does with the file, said of the rule (it refuses it and reports it); not a command to the reader
			radio('cfu-mode', 'enforce', t(APP, 'refuse it and report it'), r.mode === 'enforce'),
			// TRANSLATORS: a choice: what the rule does with the file, said of the rule (it lets the file in all the same and reports it); not a command to the reader
			radio('cfu-mode', 'report', t(APP, 'let it through and report it'), r.mode === 'report'))
		const enabledBox = el('input', { type: 'checkbox', class: 'checkbox', id: 'cfu-enabled', checked: rule ? rule.enabled !== false : true })
		// the state the rule had when the editor opened, or got from its switch since
		let enabledInitial = enabledBox.checked
		const form = el('form', { class: 'cfu-editor', 'aria-labelledby': 'cfu-editor-title' },
			// TRANSLATORS: the heading of the form that changes a rule; not a command
			el('h3', { id: 'cfu-editor-title' }, rule ? t(APP, 'Edit the rule "{name}"', { name: rule.name }) : t(APP, 'New rule')),
			el('p', {}, el('label', { for: name.id }, t(APP, 'Name')), name),
			listChoice,
			kindBoxes,
			// TRANSLATORS: the label of a text field; extensions are file name extensions such as "pdf"
			el('p', {}, el('label', { for: extensions.id }, t(APP, 'More file extensions, judged by the name only (separated by commas)')), extensions),
			// TRANSLATORS: the label of a checkbox: an option that is on when ticked; not a command
			el('p', {}, content, el('label', { for: content.id }, t(APP, 'Check the content of files of the ticked types, not only their names'))),
			// TRANSLATORS: the label of a checkbox: an option that is on when ticked; not a command
			el('p', {}, cannotTell, el('label', { for: cannotTell.id }, t(APP, 'Refuse a file whose content the check cannot decide on (otherwise it is let through and reported)'))),
			// TRANSLATORS: the label of a text field with one file name pattern per line, such as "~$*" for Office's lock files
			el('p', {}, el('label', { for: always.id }, t(APP, 'Lock and temporary files that the folder takes even when it accepts only some types: one name pattern per line, where * stands for any text. A pattern ending in * still needs an extension the rule accepts. Such a file passes when its content is of an accepted type, or of no type the app knows and at most 1 MB.')), always),
			modeChoice,
			// TRANSLATORS: the label of a checkbox: an option that is on when ticked; not a command
			el('p', {}, enabledBox, el('label', { for: enabledBox.id }, t(APP, 'Switched on: the rule judges what is written into its folders'))),
			exemptBox.fieldset,
			el('p', {},
				el('button', { type: 'submit', class: 'primary' }, t(APP, 'Save')),
				' ',
				el('button', {
					type: 'button',
					onclick: () => {
						closeEditor()
						focusOpener(ruleId)
					},
				}, t(APP, 'Cancel'))))
		/** The rule's settings as the form has them now. */
		const collect = () => {
			const alwaysList = always.value.split('\n').map((s) => s.trim()).filter((s) => s !== '')
			return {
				name: name.value,
				list: form.querySelector('input[name="cfu-list"]:checked').value,
				kinds: Array.from(form.querySelectorAll('.cfu-kind:checked')).map((i) => i.value),
				extensions: extensions.value.split(',').map((s) => s.trim()).filter((s) => s !== ''),
				contentCheck: content.checked,
				refuseCannotTell: cannotTell.checked,
				// unchanged from the default: stored as "the default", so a later version's default applies
				alwaysAllowed: alwaysList.join('\n') === defaultAlwaysAllowed.join('\n') ? null : alwaysList,
				mode: form.querySelector('input[name="cfu-mode"]:checked').value,
			}
		}
		const opened = JSON.stringify([collect(), exemptBox.value()])
		form.addEventListener('submit', async (e) => {
			e.preventDefault()
			const body = collect()
			// sent only when changed here: left out, the server keeps the list, also ids this page has no box for
			const exemptNow = exemptBox.value()
			if (JSON.stringify(exemptNow) !== JSON.stringify(exemptBox.initial)) {
				body.exemptAccounts = exemptNow
			}
			// sent only when changed here, so that a page that is out of date does not switch back what another
			// administrator switched; a new rule says it always
			if (!rule || enabledBox.checked !== enabledInitial) {
				body.enabled = enabledBox.checked
			}
			if (rule && body.enabled === false && !window.confirm(t(APP, 'Switch off the rule "{name}"? Files in its folders will be neither refused nor reported until it is switched on again.', { name: rule.name }))) {
				return
			}
			try {
				if (rule && body.exemptAccounts) {
					// what was changed here, applied to the list as it is now: a client or another administrator may have
					// changed it since this page read it
					const now = (await api('GET', '/rules')).rules.find((x) => x.id === rule.id)
					const added = exemptNow.filter((id) => !exemptBox.initial.includes(id))
					const removed = exemptBox.initial.filter((id) => !exemptNow.includes(id))
					body.exemptAccounts = Array.from(new Set([...(now ? now.exemptAccounts : exemptBox.initial).filter((id) => !removed.includes(id)), ...added])).sort()
				}
				const saved = rule ? await api('PUT', '/rules/' + rule.id, body) : await api('POST', '/rules', body)
				// an editor opened while this one saved stays open
				const mine = editor !== null && editor.form === form
				if (mine) {
					closeEditor()
					if (!rule && saved && saved.id !== undefined) {
						// the new rule is open in its row
						openRuleId = String(saved.id)
						setAddress(openRuleId)
					}
				}
				await loadRules()
				if (mine) {
					const id = rule ? ruleId : (saved && saved.id !== undefined ? String(saved.id) : null)
					focusOpener(id)
					const row = id === null ? null : root.querySelector('#cfu-rule-name-' + id)
					if (!rule && row) {
						row.closest('tr').scrollIntoView({ block: 'start' })
					}
				}
			} catch (err) {
				showError(err)
			}
		})
		editor = {
			ruleId,
			form,
			name: rule ? rule.name : null,
			dirty: () => JSON.stringify([collect(), exemptBox.value()]) !== opened || enabledBox.checked !== enabledInitial,
			followEnabled: (on) => {
				// what was ticked here stays; an untouched box follows the switch
				if (enabledBox.checked === enabledInitial) {
					enabledBox.checked = on
				}
				enabledInitial = on
			},
		}
		placeEditor()
		name.focus()
	}

	/* --- reports -------------------------------------------------------------------------------------- */

	/**
	 * The rule filter of the reports: all rules, the rules, then the rules deleted since that still have reports. A
	 * chosen rule that is no longer offered gives way to all rules, and the list is read again.
	 */
	function renderViolationFilter() {
		const select = root.querySelector('#cfu-violations-rule')
		if (!select) {
			return
		}
		// TRANSLATORS: the first choice of the list that chooses whose reports are shown: the reports of every rule
		const options = [el('option', { value: '' }, t(APP, 'All rules')), ...rules.map((r) => el('option', { value: String(r.id) }, r.name))]
		if (deletedRules.length > 0) {
			let collator
			try {
				collator = new Intl.Collator(LANGUAGE, { numeric: true, sensitivity: 'base' })
			} catch (e) {
				collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' })
			}
			const named = deletedRules.slice().sort((x, y) => collator.compare(x.name, y.name) || x.id - y.id)
			// TRANSLATORS: a group in the list that chooses whose reports are shown: rules that were deleted but still have reports
			options.push(el('optgroup', { label: t(APP, 'Deleted rules') }, named.map((r) => el('option', { value: String(r.id) }, r.name))))
		}
		select.replaceChildren(...options)
		if (violationsRule !== '' && !Array.from(select.options).some((o) => o.value === violationsRule)) {
			violationsRule = ''
			violationsOffset = 0
			renderViolations().catch(showError)
		}
		select.value = violationsRule
	}

	/**
	 * The start of a day ("2026-11-04") in the browser's time zone, in Unix seconds; null for no day, and for one the
	 * list does not take: before 1970 (a year still being typed reads as one, "0002"), or not a day at all.
	 */
	function dayStart(day) {
		const parts = /^(\d{4,})-(\d{2})-(\d{2})$/.exec(day)
		if (!parts || Number(parts[1]) < 1970) {
			return null
		}
		// from its parts: new Date("2026-11-04") would be midnight in UTC
		const date = new Date(0)
		date.setFullYear(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3]))
		date.setHours(0, 0, 0, 0)
		const start = Math.floor(date.getTime() / 1000)
		return Number.isSafeInteger(start) ? start : null
	}

	/** True while the date field holds what is not a day the list takes: a date being typed, or one before 1970. */
	function dayUnready(field) {
		return Boolean(field) && ((field.validity && field.validity.badInput) || (field.value !== '' && dayStart(field.value) === null))
	}

	/** A day ("2026-11-04") with the month as a word, in the user's locale: "4 November 2026". */
	function formatDay(day) {
		const date = new Date(dayStart(day) * 1000)
		try {
			return new Intl.DateTimeFormat(LOCALE, { day: 'numeric', month: 'long', year: 'numeric' }).format(date)
		} catch (e) {
			return date.toLocaleDateString()
		}
	}

	/** The name of a rule of the reports' filter, as the question before a deletion gives it. */
	function ruleLine(ruleId) {
		if (ruleId === null) {
			// TRANSLATORS: a line of the question before reports are deleted: they are of every rule
			return t(APP, 'Rule: {rule}', { rule: t(APP, 'All rules') })
		}
		const rule = rules.find((r) => String(r.id) === String(ruleId))
		if (rule) {
			// TRANSLATORS: a line of the question before reports are deleted: the rule whose reports they are
			return t(APP, 'Rule: {rule}', { rule: rule.name })
		}
		const deleted = deletedRules.find((r) => String(r.id) === String(ruleId))
		// TRANSLATORS: a line of the question before reports are deleted: the rule whose reports they are, deleted since
		return t(APP, 'Rule: {rule} (deleted)', { rule: deleted ? deleted.name : '' })
	}

	/** The line under the filter that tells what a deletion or "Refresh" does or did; '' empties it. */
	function setViolationsStatus(text) {
		statusSeq++
		const status = root.querySelector('#cfu-violations-status')
		if (status) {
			status.textContent = text
		}
	}

	/**
	 * The two delete buttons, "Refresh", the filter and the count of chosen reports, as the list and a deletion on its way
	 * allow: while one is sent, the filter that asked for it stays as it is.
	 */
	function updateDeleteButtons() {
		const matching = root.querySelector('#cfu-violations-delete-matching')
		if (matching) {
			matching.disabled = postingReports || violationsShown === null
		}
		const chosen = root.querySelector('#cfu-violations-delete-chosen')
		if (chosen) {
			chosen.disabled = postingReports || chosenReports.size === 0
		}
		for (const selector of ['#cfu-violations-rule', '#cfu-violations-before', '#cfu-violations-refresh']) {
			const field = root.querySelector(selector)
			if (field) {
				field.disabled = postingReports
			}
		}
		const count = root.querySelector('#cfu-violations-chosen')
		if (count) {
			// TRANSLATORS: how many reports are chosen in the list, for deletion
			count.textContent = t(APP, 'Chosen: {count}', { count: formatCount(chosenReports.size) })
		}
		const all = root.querySelector('#cfu-violations-all')
		if (all) {
			const boxes = Array.from(root.querySelectorAll('.cfu-report-choice'))
			const ticked = boxes.filter((b) => b.checked).length
			all.checked = boxes.length > 0 && ticked === boxes.length
			all.indeterminate = ticked > 0 && ticked < boxes.length
			all.disabled = boxes.length === 0
		}
	}

	/** The filter and the buttons of the reports, made once: they keep the focus while the list is read again. */
	function setupViolations() {
		const box = root.querySelector('#cfu-violations')
		const select = el('select', { id: 'cfu-violations-rule' })
		select.addEventListener('change', () => {
			violationsRule = select.value
			violationsOffset = 0
			setViolationsStatus('')
			renderViolations().catch(showError)
		})
		const day = el('input', { type: 'date', id: 'cfu-violations-before' })
		const dayChanged = () => {
			// a date being typed keeps the list as it is; "Delete all matching reports" refuses it
			if (dayUnready(day) || day.value === violationsDay) {
				return
			}
			violationsDay = day.value
			violationsOffset = 0
			setViolationsStatus('')
			renderViolations().catch(showError)
		}
		day.addEventListener('change', dayChanged)
		day.addEventListener('input', dayChanged)
		const limit = el('select', { id: 'cfu-report-days', disabled: true })
		limit.addEventListener('change', () => {
			setReportDaysSaved(false)
			renderReportDaysSave()
		})
		box.replaceChildren(
			el('p', { class: 'cfu-violations-filter' },
				// TRANSLATORS: the label of a list in the section of reports: reports older than the chosen number of days are deleted automatically, once a day
				el('label', { for: 'cfu-report-days', id: 'cfu-report-days-label' }, t(APP, 'Age limit for automatic deletion')), ' ', limit,
				' ',
				// its name is "Save" and the list's label, so that a screen reader's list of buttons tells it from the rule editor's
				// TRANSLATORS: a button that saves the age limit chosen in the list before it
				el('button', { type: 'button', id: 'cfu-report-days-save', 'aria-labelledby': 'cfu-report-days-save cfu-report-days-label', disabled: true, onclick: () => saveReportDays() }, t(APP, 'Save')),
				' ',
				el('span', { id: 'cfu-report-days-status', role: 'status' })),
			el('p', { id: 'cfu-report-days-invalid', class: 'cfu-hint', hidden: true }),
			el('details', { class: 'cfu-command-details' },
				// TRANSLATORS: a line that opens a command for the server's command line that sets an age limit the list does not offer; "different": another value of the same limit, not one more limit
				el('summary', {}, t(APP, 'A different age limit, set on the server\'s command line')),
				// --type=integer: refused unless a whole number, also while the app is disabled (no config lexicon then); the
				// range, 0 to 36500, only the app checks, when it reads the limit
				commandBlock('occ config:app:set ' + APP + ' report_retention_days --value=<days> --type=integer')),
			el('p', { class: 'cfu-violations-filter' },
				// TRANSLATORS: the label of a list to choose which folder rule's reports are shown
				el('label', { for: 'cfu-violations-rule' }, t(APP, 'Rule')), ' ', select,
				' ',
				// TRANSLATORS: the label of a date: only reports made before that day are shown (and deleted)
				el('label', { for: 'cfu-violations-before' }, t(APP, 'Made before')), ' ', day,
				' ',
				// TRANSLATORS: a button that deletes every report the list's filter (rule, date) matches, on every page
				el('button', { type: 'button', class: 'error', id: 'cfu-violations-delete-matching', disabled: true, onclick: () => deleteMatching() }, t(APP, 'Delete all matching reports'))),
			el('p', { id: 'cfu-violations-status', role: 'status' }),
			el('div', { id: 'cfu-violations-list' }))
		// beside the heading, away from the buttons that delete; its name for a screen reader is "Refresh" and the heading
		document.getElementById('cfu-violations-title').after(
			// TRANSLATORS: a button beside the heading "Reports": reads the list of reports from the server again (a verb)
			el('button', { type: 'button', id: 'cfu-violations-refresh', 'aria-labelledby': 'cfu-violations-refresh cfu-violations-title', onclick: () => refreshByHand() }, t(APP, 'Refresh')))
		renderViolationFilter()
	}

	/** The age limits the page offers, in days; "No limit" follows them, and a custom limit comes last. */
	const REPORT_DAY_CHOICES = [7, 14, 30, 60, 90, 180, 365, 730]
	/** The highest valid age limit, in days (100 years), as the server checks it. */
	const REPORT_DAYS_MAX = 36500
	/** The list's value for a stored limit that is not valid. */
	const REPORT_DAYS_INVALID = 'invalid'

	/** An age limit as the page names it: "90 days", or "No limit". */
	function ageLimitLabel(days) {
		if (days === 0) {
			// TRANSLATORS: a choice of the age limit for automatic deletion of reports: reports stay until an administrator deletes them
			return t(APP, 'No limit')
		}
		// TRANSLATORS: a choice of the age limit for automatic deletion of reports: reports older than this number of days are deleted
		return n(APP, '%n day', '%n days', days)
	}

	/** The list's value for the limit the server has: its days, or REPORT_DAYS_INVALID. */
	function storedReportDays() {
		return reportDaysInvalid ? REPORT_DAYS_INVALID : String(reportDays)
	}

	/**
	 * The list of age limits, with the server's own chosen, or with `pending` when that is still among them (a choice
	 * made while another was saved). A limit the list does not offer, set on the command line, is added last as a
	 * custom one, and so is a stored limit that is not valid. Unavailable only until the limit is read, so that
	 * the focus can stay on it while a change is counted, asked about and saved.
	 */
	function renderReportDays(pending = null) {
		const select = root.querySelector('#cfu-report-days')
		if (!select) {
			return
		}
		const known = Number.isSafeInteger(reportDays) && reportDays >= 0
		const options = REPORT_DAY_CHOICES.concat([0]).map((d) => el('option', { value: String(d) }, ageLimitLabel(d)))
		if (known && reportDaysInvalid) {
			// TRANSLATORS: the last choice of the age-limit list when the limit stored on the server is not valid (set on the command line, and not a whole number of days from 0 to 36500); no report is deleted by age then
			options.push(el('option', { value: REPORT_DAYS_INVALID }, t(APP, 'Custom: invalid value')))
		} else if (known && reportDays > 0 && !REPORT_DAY_CHOICES.includes(reportDays)) {
			// TRANSLATORS: the last choice of the age-limit list: a limit set on the server's command line that the list does not offer; {limit} is a number of days, as "45 days"
			options.push(el('option', { value: String(reportDays) }, t(APP, 'Custom: {limit}', { limit: ageLimitLabel(reportDays) })))
		}
		select.replaceChildren(...options)
		select.value = !known ? '' : pending !== null && options.some((o) => o.value === pending) ? pending : storedReportDays()
		select.disabled = !known
		const hint = root.querySelector('#cfu-report-days-invalid')
		if (hint) {
			const invalid = known && reportDaysInvalid
			hint.hidden = !invalid
			// TRANSLATORS: shown under the age-limit list when the limit stored on the server is not valid (set on the server's command line); {max} is 36500, the highest limit, written as a number
			hint.textContent = invalid ? t(APP, 'The age limit stored on the server is not a whole number of days from 0 to {max}, so the daily job deletes no report by age.', { max: formatCount(REPORT_DAYS_MAX) }) : ''
			if (invalid) {
				select.setAttribute('aria-describedby', hint.id)
			} else {
				select.removeAttribute('aria-describedby')
			}
		}
		renderReportDaysSave()
	}

	/** Says "Saved" beside the age limit's Save button, or nothing. */
	function setReportDaysSaved(saved) {
		const status = root.querySelector('#cfu-report-days-status')
		if (status) {
			// TRANSLATORS: shown beside the Save button once the age limit was saved
			status.textContent = saved ? t(APP, 'Saved') : ''
		}
	}

	/** true when the list holds an age limit other than the server's, not saved yet */
	function reportDaysUnsaved() {
		const select = root.querySelector('#cfu-report-days')
		return select !== null && reportDays !== null && select.value !== '' && select.value !== storedReportDays()
	}

	/** The Save button of the age limit: available when the list's choice differs from the server's limit. */
	function renderReportDaysSave() {
		const select = root.querySelector('#cfu-report-days')
		const save = root.querySelector('#cfu-report-days-save')
		if (!select || !save) {
			return
		}
		const disabled = savingReportDays || reportDays === null || select.value === '' || select.value === storedReportDays()
		if (disabled && document.activeElement === save) {
			// a button that becomes unavailable loses the focus; the list it saves takes it
			select.focus()
		}
		save.disabled = disabled
	}

	/**
	 * Saves the age limit chosen. Any limit first asks the server how many of the reports it keeps are older (by the
	 * server's clock, and with the limit the server has, which another administrator or occ may have changed); when
	 * there are any, the daily job would delete them, so the page asks first. "No", or a count that cannot be read,
	 * leaves the limit as it was; after a count or save that failed, the choice stays for Save to try again. A save
	 * says "Saved", and the list and the counts are then read again, from the first page.
	 */
	async function saveReportDays() {
		const select = root.querySelector('#cfu-report-days')
		const asked = select.value
		const days = /^\d+$/.test(asked) ? Number(asked) : NaN
		if (savingReportDays || !Number.isSafeInteger(days) || reportDays === null || asked === storedReportDays()) {
			return
		}
		savingReportDays = true
		setReportDaysSaved(false)
		renderReportDaysSave()
		let saved = false
		let failed = false
		try {
			if (days > 0) {
				const summary = await api('GET', '/violations/summary?olderThanDays=' + days)
				if (!summary || !Number.isSafeInteger(summary.count) || summary.count < 0) {
					// TRANSLATORS: an error: the server answered, but not with what the page expected
					throw new Error(t(APP, 'The server\'s answer could not be read.'))
				}
				const question = [
					// TRANSLATORS: asked before the age limit for automatic deletion of reports is changed so that kept reports are older than it; lines with the new limit and their number follow
					t(APP, 'Change the limit? The daily job will delete the older reports.'),
					// TRANSLATORS: a line of that question: the new age limit, as "7 days"
					t(APP, 'New limit: {limit}', { limit: ageLimitLabel(days) }),
					t(APP, 'Reports: {count}', { count: formatCount(summary.count) }),
				]
				if (summary.count > 0 && !window.confirm(question.join('\n'))) {
					return
				}
			}
			const answer = await api('PUT', '/settings', { reportRetentionDays: days })
			reportDays = answer.reportRetentionDays
			reportDaysInvalid = answer.reportRetentionInvalid === true
			saved = true
		} catch (e) {
			failed = true
			showError(e)
		} finally {
			savingReportDays = false
			// a choice made meanwhile stays, to be saved in its turn, and so does one whose count or save failed, for
			// Save to try again; after "No" or a save the list shows the server's limit
			const chosen = select.value
			renderReportDays(chosen !== asked || failed ? chosen : null)
		}
		if (saved) {
			// not beside a choice made meanwhile, which is not saved
			setReportDaysSaved(select.value === asked)
			violationsOffset = 0
			setViolationsStatus('')
			await refreshReports().catch(showError)
		}
	}

	/* --- commands for the server's command line ------------------------------------------------------- */

	/** How long a copy button shows its check mark. */
	const COPIED_MS = 2000

	/** One of Nextcloud's own icons of actions; '' where the page runs without Nextcloud. */
	function actionIcon(name) {
		return window.OC && typeof window.OC.imagePath === 'function' ? window.OC.imagePath('core', 'actions/' + name) : ''
	}

	/** A command for the server's command line, in its own block with a button that copies it. */
	function commandBlock(command) {
		return addCopyButton(el('div', { class: 'cfu-command' }, el('code', { dir: 'ltr' }, command)))
	}

	/**
	 * Gives a command block its copy button, at the command's end. Once copied, the button shows a check mark for a
	 * while and a screen reader hears "Copied". Without a clipboard (a page served over plain HTTP has none), the
	 * command is selected and the block says to copy it by hand.
	 */
	function addCopyButton(block) {
		const code = block.querySelector('code')
		// as the template may wrap it: one space between words, none around
		const command = code.textContent.trim().replace(/\s+/g, ' ')
		// each word in a box of its own, so that a line breaks between words, never after a hyphen inside one
		const words = []
		command.split(' ').forEach((word, i) => {
			if (i > 0) {
				words.push(' ')
			}
			words.push(el('span', { class: 'cfu-word' }, word))
		})
		code.replaceChildren(...words)
		const icon = el('img', { src: actionIcon('clippy'), alt: '', class: 'cfu-copy-icon' })
		const status = el('span', { class: 'hidden-visually', role: 'status' })
		let timer = null
		// TRANSLATORS: the tooltip and the name of a button that copies a command to the clipboard
		const label = t(APP, 'Copy')
		const button = el('button', { type: 'button', class: 'cfu-copy', title: label, 'aria-label': label }, icon)
		button.addEventListener('click', async () => {
			clearTimeout(timer)
			icon.src = actionIcon('clippy')
			try {
				if (!navigator.clipboard) {
					throw new Error('no clipboard')
				}
				await navigator.clipboard.writeText(command)
			} catch (e) {
				const range = document.createRange()
				range.selectNodeContents(code)
				const selection = window.getSelection()
				selection.removeAllRanges()
				selection.addRange(range)
				status.className = 'cfu-command-note'
				status.textContent = t(APP, 'Clipboard not available, please copy manually')
				return
			}
			status.className = 'hidden-visually'
			// TRANSLATORS: told to screen readers once a command was copied to the clipboard
			status.textContent = t(APP, 'Copied')
			icon.src = actionIcon('checkmark')
			timer = setTimeout(() => {
				icon.src = actionIcon('clippy')
				status.textContent = ''
			}, COPIED_MS)
		})
		block.append(button, status)
		return block
	}

	/**
	 * Reads the list of reports for the filter and draws it. The choice of reports starts empty; with keepChosen, the
	 * chosen reports that are still in the list stay chosen. Returns how many reports the list has, or null when a newer
	 * list overtook this one.
	 */
	async function renderViolations(keepChosen = false) {
		const seq = ++violationsSeq
		const criteria = { ruleId: violationsRule === '' ? null : Number(violationsRule), day: violationsDay, before: dayStart(violationsDay) }
		violationsShown = null
		updateDeleteButtons()
		const query = '?limit=' + PAGE + '&offset=' + violationsOffset
			+ (criteria.ruleId !== null ? '&ruleId=' + encodeURIComponent(String(criteria.ruleId)) : '')
			+ (criteria.before !== null ? '&before=' + criteria.before : '')
		const rows = (await api('GET', '/violations' + query)).violations
		if (seq !== violationsSeq) {
			// a newer list is on its way
			return null
		}
		// as chosen now, not when the list was asked for: a box may have been ticked meanwhile
		const kept = new Set(keepChosen ? rows.map((v) => String(v.id)).filter((id) => chosenReports.has(id)) : [])
		chosenReports.clear()
		kept.forEach((id) => chosenReports.add(id))
		const choose = (id, on) => {
			if (on) {
				chosenReports.add(id)
			} else {
				chosenReports.delete(id)
			}
		}
		// TRANSLATORS: the label of a check box that chooses every report shown on this page of the list
		const all = el('input', { type: 'checkbox', id: 'cfu-violations-all', class: 'cfu-choice', 'aria-label': t(APP, 'Choose all reports on this page') })
		all.addEventListener('change', () => {
			for (const box of root.querySelectorAll('.cfu-report-choice')) {
				box.checked = all.checked
				choose(box.dataset.id, all.checked)
			}
			updateDeleteButtons()
		})
		const page = (offset) => {
			violationsOffset = offset
			setViolationsStatus('')
			renderViolations().catch(showError)
		}
		const table = el('table', { class: 'grid cfu-table' },
			el('thead', {}, el('tr', {},
				el('th', { class: 'cfu-choice-cell' }, all),
				// TRANSLATORS: column heading: the date and time a file broke the rule
				el('th', {}, t(APP, 'Time')),
				// TRANSLATORS: column heading: the folder rule the file broke
				el('th', {}, t(APP, 'Rule')),
				// TRANSLATORS: column heading: the user who wrote the file
				el('th', {}, t(APP, 'User')),
				// TRANSLATORS: column heading: the path of the file
				el('th', {}, t(APP, 'File')),
				// TRANSLATORS: column heading: what was wrong with the file (a noun)
				el('th', {}, t(APP, 'Problem')),
				// TRANSLATORS: column heading: the file type that the file's name (its extension) gives
				el('th', {}, t(APP, 'File type by name')),
				// TRANSLATORS: column heading: the file type that the file's content has
				el('th', {}, t(APP, 'File type by content')),
				el('th', {}, t(APP, 'Outcome')))),
			el('tbody', {}, rows.map((v) => {
				const id = String(v.id)
				// named by the row's time and file, which the screen reader reads with it
				const box = el('input', { type: 'checkbox', class: 'cfu-choice cfu-report-choice', 'data-id': id, checked: kept.has(id), 'aria-labelledby': 'cfu-report-time-' + id + ' cfu-report-file-' + id })
				box.addEventListener('change', () => {
					choose(id, box.checked)
					updateDeleteButtons()
				})
				return el('tr', {},
					el('td', { class: 'cfu-choice-cell' }, box),
					el('td', { class: 'cfu-nowrap', id: 'cfu-report-time-' + id, title: formatTime(v.createdAt) }, formatWhen(v.createdAt)),
					el('td', {}, v.ruleName),
					el('td', {}, v.userId || t(APP, '(no user)')),
					el('td', { class: 'cfu-path', dir: 'ltr', id: 'cfu-report-file-' + id }, v.path),
					el('td', {}, (CODES[v.code] || (() => v.code))()),
					el('td', {}, v.nameKindLabel || ''),
					el('td', {}, v.detectedLabel || ''),
					// TRANSLATORS: the outcome of a file that broke a rule: refused, or not refused
					el('td', {}, v.refused ? t(APP, 'Refused') : (LET_THROUGH[v.reason] || (() => t(APP, 'Not refused')))()))
			})))
		const pager = el('p', { class: 'cfu-pager' },
			// TRANSLATORS: a button that pages back to the newer reports in the list
			el('button', { type: 'button', disabled: violationsOffset === 0, onclick: () => page(Math.max(0, violationsOffset - PAGE)) }, t(APP, 'Newer reports')),
			' ',
			// TRANSLATORS: a button that pages on to the older reports in the list
			el('button', { type: 'button', disabled: rows.length < PAGE, onclick: () => page(violationsOffset + PAGE) }, t(APP, 'Older reports')))
		// above the table: reachable without passing every check box of the page
		const chosenBar = el('p', { class: 'cfu-violations-chosen-bar' },
			// TRANSLATORS: a button that deletes the reports chosen in the list
			el('button', { type: 'button', class: 'error', id: 'cfu-violations-delete-chosen', disabled: true, onclick: () => deleteChosen() }, t(APP, 'Delete the chosen reports')),
			' ',
			el('span', { id: 'cfu-violations-chosen' }))
		root.querySelector('#cfu-violations-list').replaceChildren(
			// TRANSLATORS: the list of reports is empty: no file broke a rule, or the reports were deleted, or none match the filter
			...(rows.length === 0 ? [el('p', { class: 'cfu-empty' }, t(APP, 'No reports.'))] : [chosenBar, el('div', { class: 'cfu-scroll' }, table)]),
			pager)
		violationsShown = criteria
		updateDeleteButtons()
		return rows.length
	}

	/** The list and the rules' counts as the server has them now; a page left empty gives way to the one before it. */
	async function refreshReports(keepChosen = false) {
		await Promise.all([loadRules(), renderViolations(keepChosen).then((count) => {
			if (count === 0 && violationsOffset > 0) {
				violationsOffset = Math.max(0, violationsOffset - PAGE)
				return renderViolations(keepChosen)
			}
			return count
		})])
	}

	/** "Refresh": the filter, the page of the list and the chosen reports stay. It says when, as nothing else may change. */
	async function refreshByHand() {
		if (refreshingReports || deletingReports) {
			return
		}
		refreshingReports = true
		setViolationsStatus('')
		const seq = statusSeq
		try {
			await refreshReports(true)
			if (seq === statusSeq) {
				// TRANSLATORS: shown after the button "Refresh" was used: when the list of reports was read from the server; {time} is a time of day
				setViolationsStatus(t(APP, 'Refreshed at {time}.', { time: timeOfDay(new Date()) }))
			}
		} catch (e) {
			showError(e)
		} finally {
			refreshingReports = false
		}
	}

	/**
	 * Sends a deletion, then shows the list and the counts again, also when it failed. What it deleted is told once
	 * the server has answered, whether or not the list can be read again. The focus goes to the heading "Reports"
	 * where the deletion left it nowhere (the clicked button is drawn anew) or in the list; not where the user moved it
	 * meanwhile.
	 */
	async function sendDeletion(body, keepPage) {
		postingReports = true
		updateDeleteButtons()
		// TRANSLATORS: shown while reports are being deleted, which can take a while for many
		setViolationsStatus(t(APP, 'Deleting reports…'))
		let deleted = null
		try {
			deleted = (await api('POST', '/violations/delete', body)).deleted
			if (!keepPage) {
				violationsOffset = 0
			}
		} catch (e) {
			showError(e)
		} finally {
			postingReports = false
			updateDeleteButtons()
		}
		try {
			await refreshReports()
		} catch (e) {
			showError(e)
		}
		const active = document.activeElement
		const heading = document.getElementById('cfu-violations-title')
		if (heading && (!active || active === document.body || (active.closest && active.closest('#cfu-violations')))) {
			heading.focus()
		}
		// after the focus moved, so that a screen reader does not drop it
		// TRANSLATORS: what a deletion did: how many reports it deleted
		setViolationsStatus(deleted === null ? '' : t(APP, 'Reports deleted: {count}.', { count: formatCount(deleted) }))
	}

	/** Deletes the reports chosen in the list, after asking. */
	async function deleteChosen() {
		const ids = Array.from(chosenReports, Number).filter((id) => Number.isSafeInteger(id) && id > 0)
		if (ids.length === 0 || deletingReports) {
			return
		}
		const question = [
			// TRANSLATORS: asked before the reports chosen in the list are deleted; a line with their number follows
			t(APP, 'Delete the chosen reports?'),
			// TRANSLATORS: a line of the question before reports are deleted: how many
			t(APP, 'Reports: {count}', { count: formatCount(ids.length) }),
		]
		if (!window.confirm(question.join('\n'))) {
			return
		}
		deletingReports = true
		try {
			await sendDeletion({ ids }, true)
		} finally {
			deletingReports = false
		}
	}

	/**
	 * Deletes every report the list's filter matches, on every page, after asking with the number the server counted.
	 * The criteria are those of the list that is drawn, taken at the click, so that the count, the question and the
	 * deletion name the same reports; the server deletes nothing when more match by then than it counted. The button
	 * stays as it is while the server counts and the question is open, so that the focus stays on it.
	 */
	async function deleteMatching() {
		const field = root.querySelector('#cfu-violations-before')
		const criteria = violationsShown
		if (dayUnready(field) || (criteria !== null && criteria.day !== '' && !Number.isSafeInteger(criteria.before))) {
			// TRANSLATORS: an error: the date field holds a date that is not complete, or one before 1970; {field} is the field's label, "Made before"
			showError(t(APP, 'Enter a whole date from 1970 on in "{field}", or empty the field.', { field: t(APP, 'Made before') }))
			return
		}
		if (criteria === null || deletingReports || (criteria.ruleId !== null && !Number.isSafeInteger(criteria.ruleId))) {
			return
		}
		deletingReports = true
		setViolationsStatus('')
		try {
			const query = '?' + [criteria.ruleId !== null ? 'ruleId=' + criteria.ruleId : '', criteria.before !== null ? 'before=' + criteria.before : ''].filter(Boolean).join('&')
			let summary
			try {
				summary = await api('GET', '/violations/summary' + query)
			} catch (e) {
				showError(e)
				return
			}
			if (summary.count === 0) {
				// TRANSLATORS: there was nothing to delete: no report matches the list's filter
				setViolationsStatus(t(APP, 'No report matches.'))
				// the list may still show reports that someone deleted meanwhile
				await renderViolations().catch(showError)
				return
			}
			const question = [
				criteria.ruleId === null && criteria.before === null
					// TRANSLATORS: asked before every report of every rule is deleted, with no date; lines with their number and "All rules" follow
					? t(APP, 'Delete all reports?')
					// TRANSLATORS: asked before every report the list's filter matches is deleted; lines with their number, the rule and the date follow
					: t(APP, 'Delete all reports that match?'),
				t(APP, 'Reports: {count}', { count: formatCount(summary.count) }),
				ruleLine(criteria.ruleId),
			]
			if (criteria.before !== null) {
				// TRANSLATORS: a line of the question before reports are deleted: only those made before that day; the day's own reports stay
				question.push(t(APP, 'Made before: {date} (reports made that day stay)', { date: formatDay(criteria.day) }))
			}
			if (!window.confirm(question.join('\n'))) {
				return
			}
			await sendDeletion({ maxId: summary.maxId, count: summary.count, ruleId: criteria.ruleId, before: criteria.before }, false)
		} finally {
			deletingReports = false
		}
	}

	/** A time of day with its seconds. */
	function timeOfDay(date) {
		try {
			return date.toLocaleTimeString(LOCALE)
		} catch (e) {
			return date.toLocaleTimeString()
		}
	}

	/** The exact date and time, for a tooltip. */
	function formatTime(unixSeconds) {
		const date = new Date(unixSeconds * 1000)
		try {
			return date.toLocaleString(LOCALE)
		} catch (e) {
			return date.toLocaleString()
		}
	}

	/**
	 * A time as a person says it, in the browser's time zone: "Today 14:05", "Yesterday 09:12", earlier this year the
	 * date and time ("4 Dec, 14:05"), other years the date with its year and the time ("4 Nov 2025, 14:05"). The words
	 * come from the browser in the user's language, the formats in the user's locale. A page left open past midnight
	 * keeps its "Today" until the list is drawn again.
	 */
	function formatWhen(unixSeconds) {
		const date = new Date(unixSeconds * 1000)
		const now = new Date(Date.now())
		// whole calendar days between the two dates; rounded, as a day across a change of summer time is 23 or 25 hours
		const days = Math.round((new Date(date.getFullYear(), date.getMonth(), date.getDate()) - new Date(now.getFullYear(), now.getMonth(), now.getDate())) / 86400000)
		try {
			if (days === 0 || days === -1) {
				const word = new Intl.RelativeTimeFormat(LANGUAGE, { numeric: 'auto' }).format(days, 'day')
				const time = new Intl.DateTimeFormat(LOCALE, { hour: 'numeric', minute: '2-digit' }).format(date)
				return word.charAt(0).toLocaleUpperCase(LANGUAGE) + word.slice(1) + ' ' + time
			}
			// the year of the locale's calendar (a Persian locale counts its own years)
			const year = new Intl.DateTimeFormat(LOCALE, { year: 'numeric' })
			if (year.format(date) === year.format(now)) {
				return new Intl.DateTimeFormat(LOCALE, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date)
			}
			return new Intl.DateTimeFormat(LOCALE, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(date)
		} catch (e) {
			return formatTime(unixSeconds)
		}
	}

	/* --- start ---------------------------------------------------------------------------------------- */

	async function start() {
		root = document.getElementById('cfu-admin')
		if (!root) {
			return
		}
		base = root.dataset.ocs
		// the commands of the page's own text (the template)
		root.querySelectorAll('.cfu-command').forEach((block) => addCopyButton(block))
		try {
			filesLabels = JSON.parse(root.dataset.filesLabels || '{}')
		} catch (e) {
			filesLabels = {}
		}
		try {
			const data = await api('GET', '/kinds')
			kinds = data.kinds
			defaultAlwaysAllowed = data.alwaysAllowed
			const admins = await api('GET', '/administrators')
			administrators = admins.administrators
			administratorsMore = admins.more
			// a rule named in the address (a reload, or a link from another administrator) opens with the table
			openRuleId = addressedRule()
			setupViolations()
			await Promise.all([renderFeatures(), loadRules()])
			const row = openRuleId === null ? null : root.querySelector('#cfu-rule-name-' + openRuleId)
			if (row) {
				row.closest('tr').scrollIntoView({ block: 'start' })
			}
			// the address changed on this page (a link to another rule, or typed)
			window.addEventListener('hashchange', openAddressedRule)
			// the browser asks in its own words before the page is left with changes not saved: the rule editor's, or
			// an age limit chosen in the list without Save
			window.addEventListener('beforeunload', (e) => {
				if ((editor && editor.dirty()) || reportDaysUnsaved()) {
					e.preventDefault()
					e.returnValue = ''
				}
			})
			await renderViolations()
		} catch (e) {
			showError(e)
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start)
	} else {
		start()
	}
})()
