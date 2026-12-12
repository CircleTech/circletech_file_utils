/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Files, for an administrator whom a folder rule exempts: says so when something the page wrote was accepted only
 * because of the exemption. Plain script, no build step.
 *
 * The server tells it in a header of the answer to the write (lib/Filter/ExemptNotes.php). The page's events do not
 * say enough (a copy into another folder has none), so the script reads the header from the answers of the page's own
 * requests, which it watches where Nextcloud's core watches them too (core/src/utils/xhr-request.js). It changes
 * neither a request nor its answer.
 */
(function () {
	'use strict'

	const APP = 'circletech_file_utils'
	const HEADER = 'X-CFU-Exempt'
	/** a message waits until no write has come for so long (ms), so that many files give one ... */
	const QUIET = 1000
	/** ... but no longer than this after the first */
	const LONGEST = 3000

	/** what was told on this page, as "<rule id> <key of the items>": Text saves the same file again and again */
	const told = new Set()
	/** rule id => {ruleName, item, count}: not shown yet */
	const waiting = new Map()
	/** rule id => {count, toast}: on the screen now */
	const shown = new Map()
	let timer = null
	let firstAt = 0

	/** The header's entries ({rule, ruleName, item, count, key}); it is base64 of JSON in UTF-8. */
	function decode(value) {
		return JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(value), (c) => c.charCodeAt(0))))
	}

	/** @param {string|null} value the header of a write that succeeded; null without one */
	function note(value) {
		if (!value) {
			return
		}
		for (const entry of decode(value)) {
			const key = entry.rule + ' ' + entry.key
			if (told.has(key)) {
				continue
			}
			told.add(key)
			const before = waiting.get(entry.rule)
			waiting.set(entry.rule, {
				ruleName: entry.ruleName,
				item: before ? before.item : entry.item,
				count: (before ? before.count : 0) + entry.count,
			})
		}
		if (waiting.size === 0) {
			return
		}
		const now = Date.now()
		if (timer === null) {
			firstAt = now
		} else {
			clearTimeout(timer)
		}
		timer = setTimeout(() => guarded(show), Math.max(0, Math.min(QUIET, firstAt + LONGEST - now)))
	}

	/** One message per rule; more items of a rule whose message is still on the screen replace it and are counted in. */
	function show() {
		timer = null
		const entries = [...waiting]
		waiting.clear()
		for (const [rule, entry] of entries) {
			const old = shown.get(rule)
			const now = { count: entry.count + (old ? old.count : 0), toast: null }
			if (old) {
				old.toast.hideToast()
			}
			now.toast = window.OCP.Toast.warning(message(entry, now.count), {
				onRemove: () => {
					if (shown.get(rule) === now) {
						shown.delete(rule)
					}
				},
			})
			shown.set(rule, now)
		}
	}

	/** As HTML with the names escaped (Nextcloud's t() and n() do it): the toast parses it and shows its text. */
	function message(entry, count) {
		return count === 1
			// TRANSLATORS: a warning in the Files app, shown to an administrator after a file or a folder was uploaded, renamed, moved or copied; {item}: its name, {rule}: the name of the folder rule that would have refused it from anyone who is not exempt
			? t(APP, '"{item}" was accepted only because you are exempt from the folder rule "{rule}".', { item: entry.item, rule: entry.ruleName })
			// TRANSLATORS: a warning in the Files app, shown to an administrator after several files or folders were uploaded, moved or copied; %n: how many of them the folder rule would have refused from anyone who is not exempt, {rule}: the rule's name
			: n(APP, '%n item was accepted only because you are exempt from the folder rule "{rule}".', '%n items were accepted only because you are exempt from the folder rule "{rule}".', count, { rule: entry.ruleName })
	}

	/** A fault here must reach neither the page nor the request that is watched. */
	function guarded(action) {
		try {
			action()
		} catch (e) {
			console.debug(APP, e)
		}
	}

	function onLoad() {
		guarded(() => {
			if (this.status >= 200 && this.status < 300 && this.responseURL && new URL(this.responseURL).origin === window.location.origin) {
				note(this.getResponseHeader(HEADER))
			}
		})
	}

	const open = XMLHttpRequest.prototype.open
	XMLHttpRequest.prototype.open = function (...args) {
		const result = open.apply(this, args)
		this.addEventListener('load', onLoad)
		return result
	}

	const fetch = window.fetch
	window.fetch = function (...args) {
		const answer = fetch.apply(this, args)
		answer.then((response) => guarded(() => {
			// "basic": of this origin
			if (response.ok && response.type === 'basic') {
				note(response.headers.get(HEADER))
			}
		}), () => {})
		return answer
	}
})()
