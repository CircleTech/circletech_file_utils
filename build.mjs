/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Builds js/files.js from src/files.js ("npm ci", then "npm run build"), and js/files.js.license, which names every
// package bundled into it with its copyright holders, version and licence (https://reuse.software). The other
// scripts of the app are written as they run and need no build.
// "node build.mjs --check" writes nothing: it builds in memory and exits 1 when js/files.js or its .license file is
// not what the build makes.

import * as esbuild from 'esbuild'
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const OUT = 'js/files.js'
const check = process.argv.includes('--check')

const result = await esbuild.build({
	entryPoints: ['src/files.js'],
	bundle: true,
	minify: true,
	format: 'iife',
	target: 'es2022',
	outfile: OUT,
	write: false,
	metafile: true,
	// the licence comments of the bundled packages, at the end of the file
	legalComments: 'eof',
	banner: { js: '/*! SPDX-FileCopyrightText: 2026 CircleTech, s.r.o. - SPDX-License-Identifier: AGPL-3.0-or-later - built from src/files.js, see files.js.license */' },
	logLevel: 'warning',
})

/** A package's author as a name: package.json gives a string ("Name <mail> (url)") or an object. */
function authorOf(pkg) {
	const author = typeof pkg.author === 'string' ? pkg.author : pkg.author?.name
	// the name is what stands before the first "<" or "("
	return author ? author.split(/[<(]/, 1)[0].trim() : ''
}

/**
 * The copyright notices in a package's licence file ("Copyright (c) 2016 Perry Mitchell" gives "2016 Perry Mitchell"):
 * lines that start with "Copyright" and then "(c)", "©" or a year, not those of a licence's own text (the FSF's, a
 * template).
 */
function noticesOf(dir) {
	const file = readdirSync(dir).find((f) => /^(licen[cs]e|copying)(\.(md|txt))?$/i.test(f))
	if (!file) {
		return []
	}
	return readFileSync(join(dir, file), 'utf8').split(/\r?\n/)
		.map((line) => line.match(/^\s*copyright\s+(?:(?:\(c\)|©)\s*(.+?)|(\d{4}\b.*?))\s*$/i))
		.map((m) => m && (m[1] ?? m[2]))
		.filter((rest) => rest && !/free software foundation|<year>|\[yyyy\]/i.test(rest))
}

// the package of each input that is in the bundle: the nearest package.json above it in node_modules. The metafile's own
// inputs would also name files that nothing of remains, such as a second copy of a package in another version.
const packages = new Map()
const bundled = Object.values(result.metafile.outputs).flatMap((output) => Object.entries(output.inputs))
for (const input of bundled.filter(([, { bytesInOutput }]) => bytesInOutput > 0).map(([path]) => path)) {
	const at = input.lastIndexOf('node_modules/')
	if (at < 0) {
		continue
	}
	const rest = input.slice(at + 'node_modules/'.length).split('/')
	const name = rest[0].startsWith('@') ? rest[0] + '/' + rest[1] : rest[0]
	const dir = join(input.slice(0, at), 'node_modules', name)
	if (!packages.has(name)) {
		const pkg = JSON.parse(readFileSync(join(dir, 'package.json'), 'utf8'))
		const notices = noticesOf(dir)
		const holders = notices.length > 0 ? notices : [authorOf(pkg) || name + ' developers']
		packages.set(name, { version: pkg.version, license: pkg.license || 'UNKNOWN', holders })
	}
}

const script = result.outputFiles.find((f) => f.path.replaceAll('\\', '/').endsWith('/' + OUT)).contents
// notices that packages carry in their code, of code they copied in (a Babel helper's "regenerator-runtime --
// Copyright (c) 2014-present, Facebook, Inc."), as the bundle keeps them
const kept = [...Buffer.from(script).toString('utf8').matchAll(/Copyright\s*\(c\)\s*([^\n*]+?)\s*(?:--|\*|\n|$)/gi)].map((m) => m[1])

const names = [...packages.keys()].sort()
const licences = [...new Set(['AGPL-3.0-or-later', ...names.map((n) => packages.get(n).license)])].sort()
const holders = [...new Set([...names.flatMap((n) => packages.get(n).holders), ...kept])].sort((a, b) => a.localeCompare(b, 'en'))
// The tags below are text this script writes, not this file's own: REUSE lint skips them.
// REUSE-IgnoreStart
const licence = [
	'SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.',
	...holders.map((h) => 'SPDX-FileCopyrightText: ' + h),
	...licences.map((l) => 'SPDX-License-Identifier: ' + l),
	'',
	'This file is built by build.mjs from src/files.js and these packages:',
	...names.flatMap((n) => ['- ' + n, '\t- version: ' + packages.get(n).version, '\t- license: ' + packages.get(n).license]),
	'',
].join('\n')
// REUSE-IgnoreEnd

if (check) {
	const same = (path, bytes) => existsSync(path) && Buffer.compare(readFileSync(path), Buffer.from(bytes)) === 0
	const stale = [[OUT, script], [OUT + '.license', licence]].filter(([path, bytes]) => !same(path, bytes)).map(([path]) => path)
	console.log(stale.length === 0 ? 'up to date: ' + OUT + ' and its .license' : 'not what the build makes: ' + stale.join(', '))
	process.exit(stale.length === 0 ? 0 : 1)
}
writeFileSync(OUT, script)
writeFileSync(OUT + '.license', licence)
console.log(OUT + ': ' + script.length + ' bytes, ' + names.length + ' packages: ' + licences.join(', '))
