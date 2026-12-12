<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * The file types the app checks by content.
 *
 * A rule lists kinds. A kind has the extensions a name carries, and the detected kinds its content may have:
 * "accepts". A kind accepts its own subtypes (a zip accepts a docx, which is a zip), so an allow list is satisfied
 * by any file that really is of the listed kind. A deny list matches only the most specific detected kind, so a
 * ban on zip does not catch docx files or CryptoCult containers (see Judge); "deniesAlso" names the few variants a
 * ban does catch (a ban on HTML also bans XHTML).
 */
final class FileKinds {
	private const ZIP_BASED = ['zip', 'cedc', 'word', 'excel', 'powerpoint', 'odt', 'ods', 'odp', 'odg', 'opendocument', 'zip-package'];
	private const XML_BASED = ['xml', 'svg', 'xsd', 'xslt', 'kml', 'gpx', 'drawio', 'xhtml', 'word-xml', 'excel-xml'];
	private const OOXML_PROTECTED = 'office-protected';

	/** @var array<string, array{group: string, extensions: list<string>, accepts: list<string>}> */
	public const KINDS = [
		'cedc' => ['group' => 'containers', 'extensions' => ['cedc'], 'accepts' => ['cedc']],

		'word' => ['group' => 'documents', 'extensions' => ['docx', 'docm', 'dotx', 'dotm'], 'accepts' => ['word', self::OOXML_PROTECTED]],
		'excel' => ['group' => 'documents', 'extensions' => ['xlsx', 'xlsm', 'xlsb', 'xltx', 'xltm'], 'accepts' => ['excel', self::OOXML_PROTECTED]],
		'powerpoint' => ['group' => 'documents', 'extensions' => ['pptx', 'pptm', 'ppsx', 'ppsm', 'potx', 'potm'], 'accepts' => ['powerpoint', self::OOXML_PROTECTED]],
		// Word and Excel save RTF, web pages and their 2003 XML forms under the old extensions; all are legitimate
		'word97' => ['group' => 'documents', 'extensions' => ['doc', 'dot'], 'accepts' => ['word97', 'rtf', 'html', 'word-xml']],
		'excel97' => ['group' => 'documents', 'extensions' => ['xls', 'xlt'], 'accepts' => ['excel97', 'html', 'excel-xml']],
		'powerpoint97' => ['group' => 'documents', 'extensions' => ['ppt', 'pps', 'pot'], 'accepts' => ['powerpoint97']],
		'odt' => ['group' => 'documents', 'extensions' => ['odt', 'ott'], 'accepts' => ['odt']],
		'ods' => ['group' => 'documents', 'extensions' => ['ods', 'ots'], 'accepts' => ['ods']],
		'odp' => ['group' => 'documents', 'extensions' => ['odp', 'otp'], 'accepts' => ['odp']],
		'odg' => ['group' => 'documents', 'extensions' => ['odg', 'otg'], 'accepts' => ['odg']],
		'rtf' => ['group' => 'documents', 'extensions' => ['rtf'], 'accepts' => ['rtf']],
		'pdf' => ['group' => 'documents', 'extensions' => ['pdf'], 'accepts' => ['pdf']],

		'jpeg' => ['group' => 'images', 'extensions' => ['jpg', 'jpeg', 'jpe', 'jfif'], 'accepts' => ['jpeg']],
		'png' => ['group' => 'images', 'extensions' => ['png'], 'accepts' => ['png']],
		'gif' => ['group' => 'images', 'extensions' => ['gif'], 'accepts' => ['gif']],
		'webp' => ['group' => 'images', 'extensions' => ['webp'], 'accepts' => ['webp']],
		'tiff' => ['group' => 'images', 'extensions' => ['tif', 'tiff'], 'accepts' => ['tiff']],
		'heic' => ['group' => 'images', 'extensions' => ['heic', 'heif', 'hif'], 'accepts' => ['heic']],

		'program' => ['group' => 'programs', 'extensions' => ['exe', 'dll', 'sys', 'scr', 'cpl', 'ocx', 'drv', 'efi'], 'accepts' => ['program']],
		'installer' => ['group' => 'programs', 'extensions' => ['msi', 'msp', 'mst'], 'accepts' => ['installer']],

		'zip' => ['group' => 'archives', 'extensions' => ['zip'], 'accepts' => self::ZIP_BASED],
		'7z' => ['group' => 'archives', 'extensions' => ['7z'], 'accepts' => ['7z']],
		'rar' => ['group' => 'archives', 'extensions' => ['rar'], 'accepts' => ['rar']],
		'gzip' => ['group' => 'archives', 'extensions' => ['gz', 'tgz'], 'accepts' => ['gzip', 'svg']],
		'tar' => ['group' => 'archives', 'extensions' => ['tar'], 'accepts' => ['tar']],

		'xml' => ['group' => 'xml', 'extensions' => ['xml'], 'accepts' => self::XML_BASED],
		'svg' => ['group' => 'xml', 'extensions' => ['svg', 'svgz'], 'accepts' => ['svg']],
		'xsd' => ['group' => 'xml', 'extensions' => ['xsd'], 'accepts' => ['xsd']],
		'xslt' => ['group' => 'xml', 'extensions' => ['xsl', 'xslt'], 'accepts' => ['xslt']],
		'kml' => ['group' => 'xml', 'extensions' => ['kml'], 'accepts' => ['kml']],
		'gpx' => ['group' => 'xml', 'extensions' => ['gpx'], 'accepts' => ['gpx']],
		'drawio' => ['group' => 'xml', 'extensions' => ['drawio'], 'accepts' => ['drawio']],
		'xhtml' => ['group' => 'xml', 'extensions' => ['xhtml', 'xht'], 'accepts' => ['xhtml']],
		'html' => ['group' => 'xml', 'extensions' => ['html', 'htm'], 'accepts' => ['html', 'xhtml']],
	];

	/**
	 * Detected kinds that are not kinds of names, and the name kinds each may stand for.
	 * A password- or rights-protected Office file is an OLE2 file whatever its kind, so it may be any of three.
	 */
	public const DETECTED_ONLY = [
		self::OOXML_PROTECTED => ['word', 'excel', 'powerpoint'],
		'opendocument' => [],  // an OpenDocument type without a kind of its own (formula, database, …)
		'zip-package' => [],   // another ZIP-based type that names itself in a "mimetype" entry (EPUB, …)
		'ole-other' => [],     // another OLE2 file (Thumbs.db, Outlook messages, Visio 2003, …)
		'word-xml' => ['word97'],    // Word 2003 XML
		'excel-xml' => ['excel97'],  // Excel 2003 XML spreadsheet
	];

	/** What a ban on a kind catches besides the kind itself. */
	private const DENIES_ALSO = [
		'html' => ['xhtml'],
	];

	public const UNKNOWN = 'unknown';
	public const EMPTY = 'empty';

	/** @var array<string, string>|null */
	private static ?array $byExtension = null;

	/** @return list<string> */
	public static function all(): array {
		return array_keys(self::KINDS);
	}

	public static function exists(string $kind): bool {
		return isset(self::KINDS[$kind]);
	}

	/** @return list<string> the kinds a zip may be, for "cannot tell" on a damaged zip */
	public static function zipBased(): array {
		return self::ZIP_BASED;
	}

	/** @return list<string> */
	public static function xmlBased(): array {
		return [...self::XML_BASED, 'html'];
	}

	/** The kind a file name claims, from its extension; null for an extension no kind has. */
	public static function kindOfName(string $name): ?string {
		$ext = self::extension($name);
		if ($ext === '') {
			return null;
		}
		if (self::$byExtension === null) {
			self::$byExtension = [];
			foreach (self::KINDS as $kind => $def) {
				foreach ($def['extensions'] as $e) {
					self::$byExtension[$e] = $kind;
				}
			}
		}
		return self::$byExtension[$ext] ?? null;
	}

	/**
	 * The extension, lowercase, without the dot; '' for none. A leading dot alone (".DS_Store") is no extension.
	 * Trailing dots and spaces do not count: Windows drops them, so "run.bat." is a .bat file there.
	 */
	public static function extension(string $name): string {
		$slash = strrpos($name, '/');
		if ($slash !== false) {
			$name = substr($name, $slash + 1);
		}
		$name = rtrim($name, '. ');
		$dot = strrpos($name, '.');
		if ($dot === false || $dot === 0) {
			return '';
		}
		return strtolower(substr($name, $dot + 1));
	}

	/** @return list<string> */
	public static function accepts(string $kind): array {
		return self::KINDS[$kind]['accepts'] ?? [];
	}

	/**
	 * The detected kinds a ban on $kind refuses.
	 *
	 * @return list<string>
	 */
	public static function deniedBy(string $kind): array {
		return [$kind, ...(self::DENIES_ALSO[$kind] ?? [])];
	}

	/**
	 * The name kinds a detected kind stands for: itself for a name kind, the list in DETECTED_ONLY otherwise.
	 *
	 * @return list<string>
	 */
	public static function candidatesOf(string $detected): array {
		if (isset(self::KINDS[$detected])) {
			return [$detected];
		}
		return self::DETECTED_ONLY[$detected] ?? [];
	}
}
