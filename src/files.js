/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Kraken Sandbox marks in the Files app: a badge on a Sandbox's root, and a banner inside it and in every folder below
// it. A Sandbox is a Group folder that Kraken may empty for good, past the trash; the server says where each file and
// folder is (the WebDAV property nc:circletech-sandbox, "root" or "inside"), or, on a public link's page, that the
// whole link is in one (the initial state "sandbox"). Built into js/files.js by build.mjs.
//
// Marks on folder icons, in list and grid view (not on a public link's page): the castle in place of Nextcloud's icon
// on a Sandbox's root, and in the icon's lower right corner the CryptoCult mark or a filter for a folder under a folder
// rule that refuses files (the WebDAV property nc:circletech-folder-rule, "containers" or "types"). Nextcloud has no
// interface for a folder's icon, so the marks are one style element whose lines name rows by their file id
// (data-cy-files-list-row-fileid); no element of Nextcloud's is changed. Without those hooks Files shows its own icons.

import { mdiCastle, mdiFilter } from '@mdi/js'
import { registerFileAction, registerFileListHeader } from '@nextcloud/files'
import { registerDavProperty } from '@nextcloud/files/dav'
import { loadState } from '@nextcloud/initial-state'
import { getLanguage, t } from '@nextcloud/l10n'
import { registerDeleteAction } from './delete.js'

const APP = 'circletech_file_utils'
const ID = 'circletech-sandbox'
const ROOT = 'root'
const INSIDE = 'inside'

// a public link's page: every folder of one link is in the same place, and a link never lists a Sandbox's root
const LINK_IN_SANDBOX = loadState(APP, 'sandbox', false) === true

/** Where a file or folder is: ROOT, INSIDE or null. */
function placeOf(node) {
	if (LINK_IN_SANDBOX) {
		return INSIDE
	}
	const place = node && node.attributes ? node.attributes[ID] : null
	return place === ROOT || place === INSIDE ? place : null
}

function icon() {
	const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
	svg.setAttribute('viewBox', '0 0 24 24')
	svg.setAttribute('aria-hidden', 'true')
	svg.setAttribute('focusable', 'false')
	const path = document.createElementNS('http://www.w3.org/2000/svg', 'path')
	path.setAttribute('d', mdiCastle)
	svg.appendChild(path)
	return svg
}

function warning() {
	// TRANSLATORS: a banner in the Files app, in a folder for training whose contents can be deleted for good (past the trash) at any time
	return t(APP, 'Training Sandbox: everything here can be deleted for good at any time.')
}

// a screen reader is told once on entering a Sandbox, not at every folder below it: the banner stands outside the list
let announced = false
let liveRegion = null

function announce(text) {
	if (liveRegion === null) {
		liveRegion = document.createElement('div')
		liveRegion.className = 'hidden-visually'
		liveRegion.setAttribute('role', 'status')
		document.body.appendChild(liveRegion)
	}
	liveRegion.textContent = ''
	// a change after the region exists, so that it is read; emptied again later, so that a screen reader that browses
	// the page does not find the announcement a second time at its end
	setTimeout(() => {
		liveRegion.textContent = text
		setTimeout(() => {
			if (liveRegion.textContent === text) {
				liveRegion.textContent = ''
			}
		}, 10000)
	}, 100)
}

function showBanner(folder) {
	if (placeOf(folder) !== null && !announced) {
		announced = true
		announce(warning())
	}
}

if (!LINK_IN_SANDBOX) {
	registerDavProperty('nc:' + ID)

	// the badge, beside the tag's own pill in the row of a Sandbox's root (Nextcloud draws no inline element in grid view)
	registerFileAction({
		id: ID,
		displayName: () => '',
		iconSvgInline: () => '',
		enabled: ({ nodes }) => nodes.length === 1 && placeOf(nodes[0]) === ROOT,
		exec: async () => null,
		renderInline: async ({ nodes }) => {
			if (nodes.length !== 1 || placeOf(nodes[0]) !== ROOT) {
				return null
			}
			const badge = document.createElement('span')
			badge.className = 'cfu-sandbox-badge'
			badge.title = warning()
			badge.appendChild(icon())
			const label = document.createElement('span')
			// TRANSLATORS: a short mark beside a folder in the Files app: a folder for training whose contents get deleted
			label.textContent = t(APP, 'Training Sandbox')
			badge.appendChild(label)
			return badge
		},
		order: -1,
	})
}

// The marks on folder icons. The row of a folder is named by its file id, and the style holds only the lines of the view
// on screen: in another view a row's id may be no file id (the Tags view's rows carry tag ids).
const RULE = 'circletech-folder-rule'
const RULES = 'circletech-folder-rules'
const CONTAINERS = 'containers'
const TYPES = 'types'
// the CryptoCult double-loop mark, as CryptoCult's own tray icon draws it, in a box of 22 units
const CRYPTOCULT_LOOP = 'M6.9 7C4.4 7 2.8 8.7 2.8 11C2.8 13.3 4.4 15 6.9 15C8.3 15 9.6 14.2 11 12.6C12.4 14.2 13.7 15 15.1 15C17.6 15 19.2 13.3 19.2 11C19.2 8.7 17.6 7 15.1 7C13.7 7 12.4 7.8 11 9.4C9.6 7.8 8.3 7 6.9 7ZM6.9 9.2C7.9 9.2 8.9 10 10.4 11C8.9 12 7.9 12.8 6.9 12.8C5.7 12.8 5 12 5 11C5 10 5.7 9.2 6.9 9.2ZM15.1 9.2C16.3 9.2 17 10 17 11C17 12 16.3 12.8 15.1 12.8C14.1 12.8 13.1 12 11.6 11C13.1 10 14.1 9.2 15.1 9.2Z'

function mask(path, viewBox) {
	const svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' + viewBox + '"><path d="' + path + '"/></svg>'
	return 'url("data:image/svg+xml,' + encodeURIComponent(svg) + '")'
}

/**
 * The style of the marks for rows named by selector. Sizes follow Nextcloud's icon (--icon-preview-size; its folder is
 * drawn 6 px larger, centred in .files-list__row-icon). The castle takes the box of Nextcloud's own overlay, which is
 * not drawn while a folder is a drop target, at the height Nextcloud's group icon has in that box (the castle's flag
 * would otherwise reach out of the folder); the corner mark is a pill with the CryptoCult mark or a disc with the
 * filter, at the folder's lower right corner, in the folder's colour. A Sandbox's folder is drawn in Kraken's brown
 * (brown), with a white castle. In forced colours the folder is drawn in the text colour, so the castle takes the
 * background's and the corner mark the text colour on the background's.
 */
function markStyle(castle, containers, types, brown) {
	const rows = (ids) => ':is(' + ids.map((id) => '.files-list__row[data-cy-files-list-row-fileid="' + id + '"]').join(',') + '):not(.files-list__row--dragover)'
	const at = (left, top, width, height) => 'left:calc(50% + var(--cfu-s) * ' + left + ');top:calc(50% + var(--cfu-s) * ' + top + ');'
		+ 'width:calc(var(--cfu-s) * ' + width + ');height:calc(var(--cfu-s) * ' + height + ');'
	const shape = 'content:"";position:absolute;box-sizing:border-box;pointer-events:none;forced-color-adjust:none;'
	const glyph = (url) => shape + 'background-color:currentColor;-webkit-mask:' + url + ' center/contain no-repeat;mask:' + url + ' center/contain no-repeat;'
	const css = []
	const forced = []
	if (castle.length > 0) {
		const r = rows(castle)
		css.push(r + ' .files-list__row-icon{color:' + brown + '}')
		css.push(r + ' .files-list__row-icon-overlay>svg{visibility:hidden}')
		css.push(r + ' .files-list__row-icon-overlay::before{' + shape + 'inset:0;background-color:#fff;'
			+ '-webkit-mask:' + mask(mdiCastle, '0 0 24 24') + ' 50% 75%/72% no-repeat;mask:' + mask(mdiCastle, '0 0 24 24') + ' 50% 75%/72% no-repeat}')
		forced.push(r + ' .files-list__row-icon-overlay::before{background-color:Canvas}')
	}
	const corner = containers.concat(types)
	if (corner.length > 0) {
		const r = rows(corner)
		css.push(r + ' .files-list__row-icon{--cfu-s:calc(var(--icon-preview-size) + 6px)}')
		css.push(r + ' .files-list__row-icon::before{' + shape + 'background-color:var(--color-main-background);'
			+ 'border:max(1px, calc(var(--cfu-s) * 0.03)) solid currentColor;border-radius:999px}')
		forced.push(r + ' .files-list__row-icon::before{background-color:Canvas;border-color:CanvasText}')
		forced.push(r + ' .files-list__row-icon::after{background-color:CanvasText}')
	}
	if (containers.length > 0) {
		const r = rows(containers)
		css.push(r + ' .files-list__row-icon::before{' + at(0.05, 0.125, 0.4417, 0.25) + '}')
		css.push(r + ' .files-list__row-icon::after{' + glyph(mask(CRYPTOCULT_LOOP, '2.3 6.5 17.4 9')) + at(0.1, 0.1625, 0.3417, 0.175) + '}')
	}
	if (types.length > 0) {
		const r = rows(types)
		css.push(r + ' .files-list__row-icon::before{' + at(0.1458, 0.0833, 0.325, 0.325) + '}')
		css.push(r + ' .files-list__row-icon::after{' + glyph(mask(mdiFilter, '0 0 24 24')) + at(0.2042, 0.1417, 0.2083, 0.2083) + '}')
	}
	if (forced.length > 0) {
		css.push('@media (forced-colors: active){' + forced.join('') + '}')
	}
	return css.join('\n')
}

/**
 * Kraken's brown for a Sandbox's folder: its castle colour on a light page, its lighter border colour on a dark one,
 * told by the page's background (Nextcloud announces no colour scheme for its default theme).
 */
function sandboxBrown() {
	const rgb = (getComputedStyle(document.body).getPropertyValue('--color-main-background') || '').trim()
	const m = /^#([0-9a-f]{6})$/i.exec(rgb)
	if (m === null) {
		return '#6b4a00'
	}
	const n = parseInt(m[1], 16)
	const light = 0.299 * (n >> 16) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255)
	return light < 128 ? '#8a6100' : '#6b4a00'
}

/** file id => { castle, mark, rules } of the rows seen in the folder of the view on screen */
const marks = new Map()
let marksWhere = null
let marksStyle = null
let marksPending = false

function writeMarks() {
	marksPending = false
	if (marksStyle === null) {
		marksStyle = document.createElement('style')
		marksStyle.id = 'cfu-folder-marks'
		document.head.appendChild(marksStyle)
	}
	const castle = []
	const containers = []
	const types = []
	for (const [id, m] of marks) {
		if (m.castle) {
			castle.push(id)
		}
		if (m.mark === CONTAINERS) {
			containers.push(id)
		} else if (m.mark === TYPES) {
			types.push(id)
		}
	}
	marksStyle.textContent = markStyle(castle, containers, types, sandboxBrown())
}

function marksChanged() {
	if (!marksPending) {
		marksPending = true
		queueMicrotask(writeMarks)
	}
}

/**
 * Notes what a row shows: called by Files for every row it draws, in list and grid view (the action's enabled()). The
 * lines start afresh in another view or folder, so the style holds only what the list on screen shows.
 */
function noteRow(node, view, shown) {
	// a call without a view or a folder is not a row of a list; it must not clear what the list's rows noted
	if (!view || typeof view.id !== 'string' || !shown || typeof shown.source !== 'string') {
		return
	}
	const where = view.id + '\n' + shown.source
	if (where !== marksWhere) {
		marksWhere = where
		// another folder or view: a box of the one before goes too (Files can open a row by a key, without a pointer)
		hideTip()
		if (marks.size > 0) {
			marks.clear()
			marksChanged()
		}
	}
	const id = node && node.fileid
	// a file id enters a selector only as a whole number
	if (!Number.isSafeInteger(id) || id <= 0) {
		return
	}
	const folder = node.type === 'folder'
	const castle = folder && placeOf(node) === ROOT
	const rule = folder && node.attributes ? node.attributes[RULE] : null
	const mark = rule === CONTAINERS || rule === TYPES ? rule : null
	// the rules as the server wrote them; read only when a box shows them
	const rules = mark === null || typeof node.attributes[RULES] !== 'string' ? '' : node.attributes[RULES]
	const before = marks.get(id)
	if (!castle && mark === null) {
		if (before) {
			marks.delete(id)
			marksChanged()
		}
	} else if (!before || before.castle !== castle || before.mark !== mark) {
		marks.set(id, { castle, mark, rules })
		marksChanged()
	} else {
		before.rules = rules
	}
}

/** The rules the server names for a folder's box (FolderMarkPlugin), checked one by one; [] for anything else. */
function rulesOf(json) {
	let list
	try {
		list = JSON.parse(typeof json === 'string' ? json : '[]')
	} catch {
		return []
	}
	if (!Array.isArray(list)) {
		return []
	}
	return list.filter((r) => r && typeof r.name === 'string' && (r.list === 'allow' || r.list === 'deny')
		&& typeof r.containers === 'boolean' && Array.isArray(r.types) && r.types.every((x) => typeof x === 'string'))
}

// The box on a marked folder: the Sandbox's warning and the rules that refuse files there, shown when the pointer
// rests on the folder's icon or the Tab key reaches its row (Files moves its own selection with the arrow keys without
// moving the focus, which the box does not follow). The app's own element, outside Nextcloud's rows; screen readers
// get the rule's tag and the Sandbox's badge in list view instead.
const TIP_DELAY_MS = 400
const TIP_TYPES_SHOWN = 10
let tip = null
let tipTimer = null
let tipIcon = null

/** The types as the language joins a list; past TIP_TYPES_SHOWN, the first of them and an ellipsis. */
function typeList(types) {
	if (types.length > TIP_TYPES_SHOWN) {
		return types.slice(0, TIP_TYPES_SHOWN).join(', ') + ', …'
	}
	try {
		return new Intl.ListFormat(getLanguage(), { type: 'conjunction' }).format(types)
	} catch {
		return types.join(', ')
	}
}

function tipLines(m) {
	const lines = []
	if (m.castle) {
		lines.push(warning())
	}
	for (const r of rulesOf(m.rules)) {
		const vars = { rule: r.name, types: typeList(r.types) }
		// the box sets text, never HTML: a rule's name goes in as it is, neither escaped nor sanitized
		const raw = { escape: false, sanitize: false }
		if (r.containers) {
			// TRANSLATORS: in a box on a folder in Files; {rule} is the name an administrator gave a folder rule; CryptoCult containers are files in CryptoCult's own format (.cedc)
			lines.push(t(APP, 'Folder rule "{rule}" accepts only CryptoCult containers.', vars, undefined, raw))
		} else if (r.list === 'allow') {
			// TRANSLATORS: in a box on a folder in Files; {rule} is the name an administrator gave a folder rule; {types} is a list of file types, such as "PDF document and Word document"
			lines.push(t(APP, 'Folder rule "{rule}" accepts only: {types}.', vars, undefined, raw))
		} else {
			// TRANSLATORS: in a box on a folder in Files; {rule} is the name an administrator gave a folder rule; {types} is a list of file types, such as "Windows program and installer"
			lines.push(t(APP, 'Folder rule "{rule}" refuses: {types}.', vars, undefined, raw))
		}
	}
	return lines
}

function hideTip() {
	clearTimeout(tipTimer)
	tipTimer = null
	tipIcon = null
	if (tip !== null) {
		tip.hidden = true
	}
}

/** Shows the box of the row an icon is in, below the icon, or below the whole row (anchor) for a keyboard's focus. */
function showTip(icon, anchor = icon) {
	const row = icon.closest('.files-list__row[data-cy-files-list-row-fileid]')
	const m = row ? marks.get(Number(row.getAttribute('data-cy-files-list-row-fileid'))) : undefined
	const lines = m ? tipLines(m) : []
	if (lines.length === 0) {
		hideTip()
		return
	}
	if (tip === null) {
		tip = document.createElement('div')
		tip.className = 'cfu-folder-tip'
		tip.setAttribute('role', 'tooltip')
		document.body.appendChild(tip)
	}
	tip.replaceChildren(...lines.map((line) => {
		const p = document.createElement('p')
		p.textContent = line
		return p
	}))
	tip.hidden = false
	tipIcon = icon
	// below the anchor, or above it at the bottom of the window; never past the window's sides
	const rect = anchor.getBoundingClientRect()
	const box = tip.getBoundingClientRect()
	const left = Math.max(8, Math.min(rect.left, window.innerWidth - box.width - 8))
	const below = rect.bottom + 6
	const top = below + box.height > window.innerHeight - 8 ? Math.max(8, rect.top - box.height - 6) : below
	tip.style.left = left + 'px'
	tip.style.top = top + 'px'
}

function setUpTips() {
	document.addEventListener('mouseover', (event) => {
		const icon = event.target instanceof Element ? event.target.closest('.files-list__row-icon') : null
		if (icon === tipIcon && icon !== null) {
			return
		}
		hideTip()
		if (icon !== null) {
			tipIcon = icon
			tipTimer = setTimeout(() => showTip(icon), TIP_DELAY_MS)
		}
	}, { passive: true })
	// a click also gives focus: only a focus the keyboard made opens the box
	document.addEventListener('focusin', (event) => {
		const target = event.target instanceof Element ? event.target : null
		let keyboard = false
		try {
			keyboard = target !== null && target.matches(':focus-visible')
		} catch {
			keyboard = false
		}
		const row = keyboard ? target.closest('.files-list__row[data-cy-files-list-row-fileid]') : null
		const icon = row ? row.querySelector('.files-list__row-icon') : null
		if (icon !== null) {
			// below the whole row: in grid view the box would otherwise cover the focused name
			showTip(icon, row)
		} else {
			hideTip()
		}
	})
	document.addEventListener('keydown', (event) => {
		// Enter opens the row on screen, which may take it away
		if (event.key === 'Escape' || event.key === 'Enter') {
			hideTip()
		}
	})
	// the pointer leaving the window, or the window losing focus, takes the box along
	document.documentElement.addEventListener('mouseleave', hideTip)
	window.addEventListener('blur', hideTip)
	window.addEventListener('scroll', hideTip, { capture: true, passive: true })
	// a click may take the row away (into the folder): the box goes with any press
	document.addEventListener('pointerdown', hideTip, { capture: true, passive: true })
	// the brown follows the page's light or dark theme
	if (window.matchMedia) {
		window.matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', () => marksChanged())
	}
}

registerDeleteAction()

if (!LINK_IN_SANDBOX) {
	registerDavProperty('nc:' + RULE)
	registerDavProperty('nc:' + RULES)
	setUpTips()

	// never shown: Files asks every action whether it is enabled for every row it draws, and so tells the marks
	registerFileAction({
		id: 'circletech-folder-marks',
		displayName: () => '',
		iconSvgInline: () => '',
		enabled: ({ nodes, view, folder }) => {
			if (nodes.length === 1) {
				noteRow(nodes[0], view, folder)
			}
			return false
		},
		exec: async () => null,
		order: -2,
	})
}

registerFileListHeader({
	id: ID,
	order: 0,
	enabled: (folder) => {
		const inside = placeOf(folder) !== null
		if (!inside) {
			// left: the next Sandbox entered is announced again
			announced = false
		}
		return inside
	},
	render: (el, folder) => {
		const banner = document.createElement('div')
		banner.className = 'cfu-sandbox-banner'
		banner.setAttribute('role', 'note')
		banner.appendChild(icon())
		const text = document.createElement('p')
		text.textContent = warning()
		banner.appendChild(text)
		el.appendChild(banner)
		showBanner(folder)
	},
	updated: (folder) => {
		showBanner(folder)
	},
})
