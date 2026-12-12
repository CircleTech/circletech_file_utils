<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * Tells a file's kind from its content, to the most specific kind: a CryptoCult container before a ZIP, a Word
 * document before a ZIP, an SVG image before XML.
 *
 * It reads a few bounded pieces of the file (the start, the end, a ZIP or OLE2 directory), never the whole file,
 * and never throws for odd content: anything it cannot confirm comes back as "cannot tell" or "unknown".
 */
final class Classifier {
	private const HEAD_BYTES = 4096;
	private const PE_MAX_HEADER_OFFSET = 1024 * 1024;
	private const PDF_HEADER_WINDOW = 1024;
	private const PDF_TAIL_WINDOW = 2048;
	private const GZIP_MAX_INPUT = 256 * 1024;
	private const GZIP_PIECE = 4096;

	private const OLE_MSI = "\x84\x10\x0C\x00\x00\x00\x00\x00\xC0\x00\x00\x00\x00\x00\x00\x46";
	private const OLE_MSP = "\x86\x10\x0C\x00\x00\x00\x00\x00\xC0\x00\x00\x00\x00\x00\x00\x46";
	private const OLE_MST = "\x82\x10\x0C\x00\x00\x00\x00\x00\xC0\x00\x00\x00\x00\x00\x00\x46";

	private const HEIF_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs'];

	private const ODF_TYPES = [
		'application/vnd.oasis.opendocument.text' => 'odt',
		'application/vnd.oasis.opendocument.text-template' => 'odt',
		'application/vnd.oasis.opendocument.text-master' => 'odt',
		'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
		'application/vnd.oasis.opendocument.spreadsheet-template' => 'ods',
		'application/vnd.oasis.opendocument.presentation' => 'odp',
		'application/vnd.oasis.opendocument.presentation-template' => 'odp',
		'application/vnd.oasis.opendocument.graphics' => 'odg',
		'application/vnd.oasis.opendocument.graphics-template' => 'odg',
	];

	private const NS_SVG = 'http://www.w3.org/2000/svg';
	private const NS_XSD = 'http://www.w3.org/2001/XMLSchema';
	private const NS_XSL = 'http://www.w3.org/1999/XSL/Transform';
	private const NS_XHTML = 'http://www.w3.org/1999/xhtml';
	private const NS_WORD_2003 = 'http://schemas.microsoft.com/office/word/2003/wordml';
	private const NS_EXCEL_2003 = 'urn:schemas-microsoft-com:office:spreadsheet';

	/** Elements that start an HTML page or fragment written without <html>; few XML formats use these names. */
	private const HTML_ELEMENTS = ['head', 'body', 'meta', 'title', 'link', 'style', 'script', 'p', 'div', 'span', 'table',
		'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'a', 'img', 'form', 'iframe', 'center', 'font', 'b', 'i',
		'pre', 'header', 'footer', 'nav', 'section', 'article', 'main'];

	/** what went wrong in the last classify() besides a read error: a defect here, for the log and the tests */
	public ?\Throwable $lastError = null;

	public function classify(ByteSource $source): Detection {
		$this->lastError = null;
		try {
			$detection = $this->classifyOrThrow($source);
		} catch (\RuntimeException $e) {
			// a read error, or a file shorter than its declared size: never a verdict on the content
			$detection = Detection::cannotTell(FileKinds::all(), 'unreadable');
		} catch (\Throwable $e) {
			$this->lastError = $e;
			$detection = Detection::cannotTell(FileKinds::all(), 'check failed');
		}
		return $detection->withSize($source->size());
	}

	private function classifyOrThrow(ByteSource $source): Detection {
		$size = $source->size();
		if ($size === 0) {
			return Detection::empty();
		}
		$head = $source->read(0, self::HEAD_BYTES);

		if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) {
			return $this->zip($source, $head);
		}
		if (str_starts_with($head, OleDirectory::SIGNATURE)) {
			return $this->ole($source);
		}
		if (str_starts_with($head, 'MZ')) {
			return $this->isPortableExecutable($source, $head) ? Detection::of('program') : Detection::unknown();
		}
		if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
			return Detection::of('png');
		}
		if (str_starts_with($head, "\xFF\xD8\xFF")) {
			return Detection::of('jpeg');
		}
		if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
			return Detection::of('gif');
		}
		if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
			return Detection::of('webp');
		}
		foreach (["II*\0", "MM\0*", "II+\0", "MM\0+"] as $tiff) {
			if (str_starts_with($head, $tiff)) {
				return Detection::of('tiff');
			}
		}
		if (substr($head, 4, 4) === 'ftyp') {
			return $this->isoMedia($head);
		}
		if (str_starts_with($head, "7z\xBC\xAF\x27\x1C")) {
			return Detection::of('7z');
		}
		if (str_starts_with($head, "Rar!\x1A\x07\x00") || str_starts_with($head, "Rar!\x1A\x07\x01\x00")) {
			return Detection::of('rar');
		}
		if (str_starts_with($head, '{\\rtf')) {
			return Detection::of('rtf');
		}
		if (str_starts_with($head, "\x1F\x8B")) {
			return $this->gzip($source);
		}
		if (strlen($head) >= 262 && substr($head, 257, 5) === 'ustar') {
			return Detection::of('tar');
		}
		if (preg_match('/^%PDF-\d/', $head) === 1) {
			return $this->pdf($source);
		}
		$xml = $this->xml($source->read(0, XmlRoot::SCAN_BYTES));
		if ($xml !== null) {
			return $xml;
		}
		// readers accept junk before the header when the header starts within the first 1024 bytes
		if (preg_match('/%PDF-\d/', substr($head, 0, self::PDF_HEADER_WINDOW + 8), $m, PREG_OFFSET_CAPTURE) === 1
			&& $m[0][1] < self::PDF_HEADER_WINDOW) {
			return $this->pdf($source);
		}
		return Detection::unknown();
	}

	/**
	 * A ZIP and the formats built on it. A plain "zip" is a ZIP that declares no type of its own; a ZIP that does
	 * (an Office or OpenDocument file, an EPUB) is that type, "zip-package" or "cannot tell" among the Office
	 * types, so a ban on ZIP archives does not catch documents.
	 */
	private function zip(ByteSource $source, string $head): Detection {
		$mimetype = self::firstStoredMimetype($head);
		$dir = ZipDirectory::read($source, true);
		if ($dir === null) {
			$odf = $mimetype !== null ? self::odfKind($mimetype) : null;
			return Detection::cannotTell($odf !== null ? [$odf] : FileKinds::zipBased(), 'no zip directory');
		}
		if ($dir->hasName('header.pgp')) {
			return Detection::of('cedc', $dir->paddedTail ? 'padded tail' : '');
		}
		if ($dir->hasName('[Content_Types].xml')) {
			return $this->officeOpenXml($dir);
		}
		if ($mimetype !== null) {
			return Detection::of(self::odfKind($mimetype) ?? 'zip-package');
		}
		if ($dir->hasName('mimetype') || $dir->hasName('META-INF/manifest.xml')) {
			// an OpenDocument file whose "mimetype" entry is not first or not stored: its type is not readable here
			return Detection::cannotTell(['odt', 'ods', 'odp', 'odg'], 'package without a readable type');
		}
		return Detection::of('zip', $dir->truncated ? 'large zip directory' : '');
	}

	/**
	 * An Office Open XML package, by its main part; "cannot tell" when there is not exactly one. Only the usual
	 * places are looked at: a package may put its main part anywhere, so one without them (a Visio drawing, an XPS
	 * document, or a Word document laid out differently) cannot be told apart from the names alone.
	 */
	private function officeOpenXml(ZipDirectory $dir): Detection {
		$main = [];
		if ($dir->hasName('word/document.xml')) {
			$main[] = 'word';
		}
		if ($dir->hasName('xl/workbook.xml') || $dir->hasName('xl/workbook.bin')) {
			$main[] = 'excel';
		}
		if ($dir->hasName('ppt/presentation.xml')) {
			$main[] = 'powerpoint';
		}
		if (count($main) === 1) {
			return Detection::of($main[0]);
		}
		return Detection::cannotTell(['word', 'excel', 'powerpoint'], 'office package without one clear main part');
	}

	/** The type in a first entry "mimetype", stored, as OpenDocument and EPUB write it; null otherwise. */
	private static function firstStoredMimetype(string $head): ?string {
		if (strlen($head) < 30 || !str_starts_with($head, "PK\x03\x04")) {
			return null;
		}
		$method = ord($head[8]) | (ord($head[9]) << 8);
		$nameLength = ord($head[26]) | (ord($head[27]) << 8);
		$extraLength = ord($head[28]) | (ord($head[29]) << 8);
		if ($method !== 0 || $nameLength !== 8 || substr($head, 30, 8) !== 'mimetype') {
			return null;
		}
		return substr($head, 30 + 8 + $extraLength, 80);
	}

	/** The OpenDocument kind of a "mimetype" entry's text; null when it is not an OpenDocument type. */
	private static function odfKind(string $type): ?string {
		if (!str_starts_with($type, 'application/vnd.oasis.opendocument.')) {
			return null;
		}
		foreach (self::ODF_TYPES as $mime => $kind) {
			if (str_starts_with($type, $mime) && !str_starts_with(substr($type, strlen($mime)), '-')) {
				return $kind;
			}
		}
		return 'opendocument';
	}

	private function ole(ByteSource $source): Detection {
		$ole = OleDirectory::read($source);
		if ($ole === null) {
			return Detection::cannotTell(['word97', 'excel97', 'powerpoint97', 'installer', 'word', 'excel', 'powerpoint'], 'damaged OLE2 file');
		}
		if (in_array($ole->rootClassId, [self::OLE_MSI, self::OLE_MSP, self::OLE_MST], true)) {
			return Detection::of('installer');
		}
		if ($ole->hasChild('EncryptedPackage')) {
			return Detection::of('office-protected');
		}
		if ($ole->hasChild('WordDocument')) {
			return Detection::of('word97');
		}
		if ($ole->hasChild('Workbook') || $ole->hasChild('Book')) {
			return Detection::of('excel97');
		}
		if ($ole->hasChild('PowerPoint Document')) {
			return Detection::of('powerpoint97');
		}
		return Detection::of('ole-other');
	}

	private function isPortableExecutable(ByteSource $source, string $head): bool {
		if (strlen($head) < 0x40) {
			return false;
		}
		$offset = ord($head[0x3C]) | (ord($head[0x3D]) << 8) | (ord($head[0x3E]) << 16) | (ord($head[0x3F]) << 24);
		// small programs overlap their headers, so the PE header may start right after "MZ"; its signature decides
		if ($offset < 4 || $offset > self::PE_MAX_HEADER_OFFSET) {
			return false;
		}
		return $source->read($offset, 4) === "PE\0\0";
	}

	/** An ISO base media file (ftyp box): HEIC/HEIF images; AVIF, video and others are not a kind here. */
	private function isoMedia(string $head): Detection {
		$boxSize = unpack('N', substr($head, 0, 4))[1];
		if ($boxSize < 16 || $boxSize > strlen($head) || $boxSize % 4 !== 0) {
			return Detection::unknown();
		}
		$brands = [substr($head, 8, 4)];
		for ($p = 16; $p + 4 <= $boxSize; $p += 4) {
			$brands[] = substr($head, $p, 4);
		}
		if (array_intersect($brands, self::HEIF_BRANDS) !== []) {
			return Detection::of('heic');
		}
		$heifStructure = in_array('mif1', $brands, true) || in_array('msf1', $brands, true);
		$avif = in_array('avif', $brands, true) || in_array('avis', $brands, true);
		return ($heifStructure && !$avif) ? Detection::of('heic') : Detection::unknown();
	}

	private function pdf(ByteSource $source): Detection {
		$size = $source->size();
		$tailStart = max(0, $size - self::PDF_TAIL_WINDOW);
		$tail = rtrim($source->read($tailStart, $size - $tailStart), "\0\t\n\f\r ");
		if (str_contains(substr($tail, -1024), '%%EOF')) {
			return Detection::of('pdf');
		}
		return Detection::cannotTell(['pdf'], 'no PDF end marker');
	}

	/** gzip: an SVG image when it inflates to one (.svgz), otherwise a gzip archive. */
	private function gzip(ByteSource $source): Detection {
		$context = inflate_init(ZLIB_ENCODING_GZIP);
		if ($context === false) {
			return Detection::of('gzip');
		}
		$text = '';
		$offset = 0;
		while (strlen($text) < XmlRoot::SCAN_BYTES && $offset < self::GZIP_MAX_INPUT) {
			$piece = $source->read($offset, self::GZIP_PIECE);
			if ($piece === '') {
				break;
			}
			$offset += strlen($piece);
			$out = self::quietly(static fn () => inflate_add($context, $piece, ZLIB_SYNC_FLUSH));
			if (!is_string($out)) {
				break;
			}
			$text .= $out;
			if (inflate_get_status($context) === ZLIB_STREAM_END) {
				break;
			}
		}
		$xml = $this->xml($text);
		return ($xml !== null && $xml->kind === 'svg') ? $xml : Detection::of('gzip');
	}

	/** The XML family kind (HTML included); null when the text is not XML-like at all. */
	private function xml(string $bytes): ?Detection {
		$root = XmlRoot::scan($bytes);
		if ($root->doctypeName === 'html') {
			// "<!DOCTYPE html>": a web page, whatever follows (HTML need not be well-formed XML)
			return Detection::of($root->status === XmlRoot::FOUND && $root->namespace === self::NS_XHTML ? 'xhtml' : 'html');
		}
		if ($root->status === XmlRoot::NOT_XML) {
			return null;
		}
		if ($root->status === XmlRoot::INCOMPLETE) {
			return Detection::cannotTell(FileKinds::xmlBased(), 'no root element in the first 64 KiB');
		}
		$local = $root->localName;
		$ns = $root->namespace;
		if (strcasecmp($local, 'html') === 0) {
			return Detection::of($ns === self::NS_XHTML ? 'xhtml' : 'html');
		}
		if ($ns === '' && !$root->xmlDeclaration && $root->doctypeName === '' && in_array(strtolower($local), self::HTML_ELEMENTS, true)) {
			// "<p>…", "<table>…": a piece of HTML, or XML that happens to use such a name
			return Detection::cannotTell(['html', 'xml'], 'an HTML fragment or XML');
		}
		$kind = match (true) {
			$local === 'wordDocument' && $ns === self::NS_WORD_2003 => 'word-xml',
			$local === 'Workbook' && $ns === self::NS_EXCEL_2003 => 'excel-xml',
			$local === 'svg' && ($ns === self::NS_SVG || $ns === '') => 'svg',
			$local === 'schema' && $ns === self::NS_XSD => 'xsd',
			($local === 'stylesheet' || $local === 'transform') && $ns === self::NS_XSL => 'xslt',
			$local === 'kml' && ($ns === '' || str_contains($ns, 'kml')) => 'kml',
			$local === 'gpx' && ($ns === '' || str_contains($ns, 'topografix.com/GPX')) => 'gpx',
			$local === 'mxfile' || $local === 'mxGraphModel' => 'drawio',
			default => 'xml',
		};
		return Detection::of($kind);
	}

	/** Runs $call with PHP warnings silenced (zlib warns on damaged input; the caller handles the result). */
	private static function quietly(callable $call): mixed {
		set_error_handler(static fn (): bool => true);
		try {
			return $call();
		} finally {
			restore_error_handler();
		}
	}
}
