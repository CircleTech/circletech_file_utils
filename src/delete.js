/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// "Delete with versions and previews" in the Files app: an action for files, also for several and for files in the
// trash. It asks first, then sends one request per file (POST /api/v1/delete-with-versions) and tells what became of
// each. Offered only to a user whom the server lets use it (the initial state "delete_with_versions"); the server
// decides again at each request.

import { mdiDeleteForeverOutline } from '@mdi/js'
import { getCurrentUser, getRequestToken } from '@nextcloud/auth'
import { emit } from '@nextcloud/event-bus'
import { Permission, registerFileAction } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

const APP = 'circletech_file_utils'
// the kinds of folders whose files the server takes, beside the user's own: Team Folders and external storage
const MOUNTS = ['group', 'external', 'external-session']

/** What the server is asked to delete for a file in this view: { key, id }, or null when it would refuse. */
function target(node, view) {
	const id = String(node.id ?? node.fileid ?? '')
	if (node.type !== 'file' || !/^[1-9]\d*$/.test(id) || (node.permissions & Permission.DELETE) === 0) {
		return null
	}
	if (view?.id === 'trashbin') {
		// not a file inside a deleted folder
		return node.dirname === '/' && loadState('files_trashbin', 'config', { allow_delete: true }).allow_delete ? { key: 'trashFileId', id } : null
	}
	const mount = node.attributes?.['mount-type'] ?? ''
	const own = mount === '' && (!node.owner || node.owner === getCurrentUser()?.uid)
	return own || MOUNTS.includes(mount) ? { key: 'fileId', id } : null
}

function nameOf(node) {
	return node.displayname || node.basename
}

/**
 * Asks the server to delete one file.
 *
 * @return {Promise<{deleted: boolean, text: string, lost: boolean}>} text: what the user has to know, '' for nothing;
 *         lost: the server gave no answer
 */
async function deleteOne(asked) {
	if (asked === null) {
		// what Files knows of it changed while the dialog was open
		return { deleted: false, lost: false, text: t(APP, 'The file was not deleted.') }
	}
	const { key, id } = asked
	let response
	let data = null
	let meta = null
	try {
		response = await fetch(generateOcsUrl('/apps/' + APP + '/api/v1/delete-with-versions'), {
			method: 'POST',
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json', requesttoken: getRequestToken() ?? '' },
			// the id as it is, digit by digit: it may be larger than the numbers JavaScript keeps exactly
			body: '{"' + key + '":' + id + '}',
		})
		const ocs = (await response.json()).ocs
		data = ocs.data
		meta = ocs.meta
		if (response.ok && !Array.isArray(data?.copies)) {
			throw new Error('not an answer of this app')
		}
	} catch {
		return { deleted: false, lost: true, text: t(APP, 'The server did not answer. Reload the page to see whether the file is still there.') }
	}
	if (!response.ok) {
		return { deleted: false, lost: false, text: data?.message || meta?.message || t(APP, 'The file was not deleted.') }
	}
	return { deleted: true, lost: false, text: remark(data) }
}

/** What the user has to know of a file that was deleted: '' when every copy was overwritten and none can be left. */
function remark(data) {
	const text = outcome(data.copies.filter((copy) => copy.result !== 'overwritten'))
	if (!data.versionsMayRemain) {
		return text
	}
	return (text || t(APP, 'The file was deleted.')) + ' '
		+ t(APP, 'If it was ever restored from the trash, versions and previews from before that can still be on the server.')
}

/** What became of the copies that were not overwritten. */
function outcome(copies) {
	if (copies.some((copy) => copy.result === 'left')) {
		return t(APP, 'The file was deleted, but not everything that belongs to it, such as a version or a preview. An administrator can find the reason in the server\'s log.')
	}
	if (copies.some((copy) => copy.result === 'pending')) {
		return t(APP, 'The file was deleted. The server has not finished with all of its copies and tries again every hour.')
	}
	if (copies.some((copy) => copy.kind === 'file' && copy.reason === 'storage')) {
		return t(APP, 'The file was deleted, but not overwritten: it was on external storage or object storage.')
	}
	if (copies.length > 0) {
		return t(APP, 'The file was deleted, but the server could not overwrite every copy of it.')
	}
	return ''
}

function element(tag, className, text = '') {
	const el = document.createElement(tag)
	el.className = className
	el.textContent = text
	return el
}

/**
 * Keeps a key from the page behind the dialog: Files listens on the whole page for its shortcuts, among them "Delete",
 * and cancels what Escape does. The key still works in the dialog, whose buttons and Escape are the browser's own.
 */
const keepKey = (event) => event.stopImmediatePropagation()
const KEY_EVENTS = ['keydown', 'keypress', 'keyup']

/** The dialog: asks, shows how far it is, and tells what became of the files. */
class DeleteDialog {
	constructor(entries) {
		this.entries = entries
		this.stopped = false
		this.running = false
		this.el = element('dialog', 'cfu-delete-dialog')
		this.el.tabIndex = -1
		this.el.setAttribute('aria-labelledby', 'cfu-delete-dialog-title')
		this.el.setAttribute('aria-describedby', 'cfu-delete-dialog-text')
		const title = element('h2', '', t(APP, 'Delete with versions and previews'))
		title.id = 'cfu-delete-dialog-title'
		this.body = element('div', 'cfu-delete-dialog-body')
		this.body.id = 'cfu-delete-dialog-text'
		this.status = element('p', 'cfu-delete-dialog-status')
		this.status.setAttribute('role', 'status')
		this.buttons = element('div', 'cfu-delete-dialog-buttons')
		// the status stands first: at the end it says how many files were deleted, above what became of the others
		this.el.append(title, this.status, this.body, this.buttons)
		// Escape: the answer "no" while asking, "stop" while deleting
		this.el.addEventListener('cancel', (event) => {
			if (this.running) {
				event.preventDefault()
				this.stop()
			}
		})
	}

	/** @return {Promise<void>} when the dialog is closed */
	open() {
		KEY_EVENTS.forEach((name) => window.addEventListener(name, keepKey, true))
		const closed = new Promise((resolve) => this.el.addEventListener('close', () => {
			KEY_EVENTS.forEach((name) => window.removeEventListener(name, keepKey, true))
			this.el.remove()
			resolve()
		}, { once: true }))
		this.ask()
		document.body.appendChild(this.el)
		this.el.showModal()
		// the harmless button, not the first one that deletes
		this.buttons.firstChild.focus()
		return closed
	}

	button(text, className, onClick) {
		const el = element('button', className, text)
		el.type = 'button'
		el.addEventListener('click', onClick)
		return el
	}

	ask() {
		const one = this.entries.length === 1
		this.body.replaceChildren(
			// TRANSLATORS: {name} is the name of a file
			element('p', '', one ? t(APP, '"{name}" will be deleted for good, with its versions and previews.', { name: nameOf(this.entries[0].node) }, undefined, { escape: false, sanitize: false })
				: t(APP, 'These files will be deleted for good, with their versions and previews:')),
			...(one ? [] : [this.list(this.entries.map(({ node }) => [nameOf(node), '']))]),
			element('p', '', t(APP, 'Nextcloud cannot restore them, not even from the trash. On the server\'s local storage, they are also overwritten with random bytes. Backups and copies on other devices stay.')),
		)
		this.buttons.replaceChildren(
			this.button(t(APP, 'Cancel'), '', () => this.el.close()),
			this.button(t(APP, 'Delete'), 'error', () => this.run()),
		)
	}

	/** @param {string[][]} rows name and text of each file */
	list(rows) {
		const ul = element('ul', 'cfu-delete-dialog-files')
		ul.append(...rows.map(([name, text]) => {
			const li = element('li', '')
			li.append(element('strong', '', name), ...(text === '' ? [] : [element('span', '', text)]))
			return li
		}))
		return ul
	}

	stop() {
		this.stopped = true
		this.buttons.querySelectorAll('button').forEach((button) => { button.disabled = true })
	}

	async run() {
		this.running = true
		const count = this.entries.length
		this.buttons.replaceChildren(...(count > 1 ? [this.button(t(APP, 'Stop'), '', () => this.stop())] : []))
		// the focus stays in the dialog, also when no button is left
		;(this.buttons.firstChild ?? this.el).focus()
		const results = []
		for (const { node, asked } of this.entries) {
			// TRANSLATORS: how far a deletion of several files is: file number {number} of {count}
			this.status.textContent = count > 1 ? t(APP, 'Deleting file {number} of {count} …', { number: results.length + 1, count }) : t(APP, 'Deleting …')
			const result = await deleteOne(asked)
			results.push([node, result])
			if (result.deleted) {
				try {
					emit('files:node:deleted', node)
				} catch (e) {
					// another app's listener; the file is deleted, and the user has to hear of it
					console.error(e)
				}
			}
			if (this.stopped || result.lost) {
				break
			}
		}
		this.running = false
		this.tell(results)
	}

	tell(results) {
		const deleted = results.filter(([, result]) => result.deleted).length
		const left = this.entries.length - results.length
		const rows = results.filter(([, result]) => result.text !== '').map(([node, result]) => [nameOf(node), result.text])
		if (rows.length === 0 && left === 0) {
			this.el.close()
			window.OCP?.Toast?.success(this.entries.length === 1 ? t(APP, 'The file was deleted with its versions and previews.') : t(APP, 'The files were deleted with their versions and previews.'))
			return
		}
		// TRANSLATORS: the outcome of a deletion of several files: {deleted} of {count} files were deleted
		this.status.textContent = this.entries.length > 1 ? t(APP, 'Deleted: {deleted} of {count} files.', { deleted, count: this.entries.length }) : ''
		this.body.replaceChildren(
			...(rows.length > 0 ? [this.list(rows)] : []),
			...(left > 0 ? [element('p', '', t(APP, 'The other files were not touched.'))] : []),
		)
		this.buttons.replaceChildren(this.button(t(APP, 'Close'), 'primary', () => this.el.close()))
		this.buttons.firstChild.focus()
	}
}

export function registerDeleteAction() {
	if (loadState(APP, 'delete_with_versions', false) !== true) {
		return
	}
	const exec = async (nodes, view) => {
		await new DeleteDialog(nodes.map((node) => ({ node, asked: target(node, view) }))).open()
	}
	registerFileAction({
		id: 'circletech-delete-with-versions',
		displayName: () => t(APP, 'Delete with versions and previews'),
		iconSvgInline: () => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="' + mdiDeleteForeverOutline + '"/></svg>',
		enabled: ({ nodes, view }) => nodes.length > 0 && nodes.every((node) => target(node, view) !== null),
		// null: Files says nothing itself, the dialog has told everything
		exec: async ({ nodes, view }) => {
			await exec(nodes, view)
			return null
		},
		execBatch: async ({ nodes, view }) => {
			await exec(nodes, view)
			return nodes.map(() => null)
		},
		destructive: true,
		// below Nextcloud's own "Delete", which has 100
		order: 110,
	})
}
