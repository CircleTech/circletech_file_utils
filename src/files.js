/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Kraken Sandbox marks in the Files app: a badge on a Sandbox's root, and a banner inside it and in every folder below
// it. A Sandbox is a Group folder that Kraken may empty for good, past the trash; the server says where each file and
// folder is (the WebDAV property nc:circletech-sandbox, "root" or "inside"), or, on a public link's page, that the
// whole link is in one (the initial state "sandbox"). Built into js/files.js by build.mjs.

import { mdiCastle } from '@mdi/js'
import { registerFileAction, registerFileListHeader } from '@nextcloud/files'
import { registerDavProperty } from '@nextcloud/files/dav'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'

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
