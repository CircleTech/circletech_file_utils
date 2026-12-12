<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/check_test.php [--samples <dir>] [<file.cedc> ...]
//
// Tests the content checks (Classifier) and the rule decision (Judge):
// - hand-built edge cases, always;
// - the samples make_samples.ps1 generates, with --samples;
// - real CryptoCult containers given as arguments, which must be recognised (and are timed);
// - a fuzz pass: mutated copies of every input must classify without an error, a warning or a long run.
// Any PHP warning or notice fails the run.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Check\Classifier;
use OCA\CircleTechFileUtils\Check\Detection;
use OCA\CircleTechFileUtils\Check\FileKinds;
use OCA\CircleTechFileUtils\Check\Judge;
use OCA\CircleTechFileUtils\Check\StreamByteSource;
use OCA\CircleTechFileUtils\Check\StringByteSource;
use OCA\CircleTechFileUtils\Check\TypeList;
use OCA\CircleTechFileUtils\Check\Verdict;

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
	throw new ErrorException($message, 0, $level, $file, $line);
});

function describe(Detection $d): string {
	return $d->certain ? $d->kind : 'cannot-tell';
}

// ---------------------------------------------------------------- hand-built inputs

/** @param array<string, string> $entries name => content, stored */
function makeZip(array $entries, bool $zip64 = false): string {
	$out = '';
	$cd = '';
	foreach ($entries as $name => $data) {
		$offset = strlen($out);
		$crc = crc32($data);
		$len = strlen($data);
		$out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $len, $len, strlen($name), 0) . $name . $data;
		$cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
	}
	$cdOffset = strlen($out);
	$count = count($entries);
	$out .= $cd;
	if ($zip64) {
		$recordAt = strlen($out);
		$out .= pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, strlen($cd), $cdOffset);
		$out .= pack('VVPV', 0x07064b50, 0, $recordAt, 1);
		$out .= pack('VvvvvVVv', 0x06054b50, 0xFFFF, 0xFFFF, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0);
	} else {
		$out .= pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($cd), $cdOffset, 0);
	}
	return $out;
}

/** A compound file whose root has one child stream; $left is that child's left sibling, $next the FAT entry of the directory sector. */
function makeOle(string $childName, int $left, int $next, string $rootClassId = ''): string {
	$header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504);
	$put = static function (string &$s, int $at, string $bytes): void {
		$s = substr_replace($s, $bytes, $at, strlen($bytes));
	};
	$put($header, 0x1A, pack('vv', 0x3E, 3));
	$put($header, 0x1C, pack('vv', 0xFFFE, 9));
	$put($header, 0x2C, pack('VV', 1, 0));          // one FAT sector; the directory starts at sector 0
	$put($header, 0x44, pack('VV', 0xFFFFFFFE, 0));  // no DIFAT chain
	$put($header, 0x4C, pack('V', 1) . str_repeat("\xFF", 108 * 4)); // the FAT is sector 1
	$entry = static function (string $name, int $type, int $left, int $right, int $child, string $class = ''): string {
		$utf16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8') . "\0\0";
		$e = str_pad($utf16, 64, "\0") . pack('vCC', strlen($utf16), $type, 1) . pack('VVV', $left, $right, $child);
		$e .= str_pad($class, 16, "\0");
		return str_pad($e, 128, "\0");
	};
	$directory = $entry('Root Entry', 5, 0xFFFFFFFF, 0xFFFFFFFF, 1, $rootClassId)
		. $entry($childName, 2, $left, 0xFFFFFFFF, 0xFFFFFFFF)
		. str_repeat("\0", 256);
	$fat = pack('VV', $next, 0xFFFFFFFD) . str_repeat("\xFF", 504);
	return $header . $directory . $fat;
}

$segments = ['ciphertext-1a2b3c4d.0000' => random_bytes(3000), 'ciphertext-1a2b3c4d.0001' => random_bytes(1000)];
$container = makeZip($segments + ['header.pgp' => random_bytes(700)]);
$container64 = makeZip($segments + ['header.pgp' => random_bytes(700)], true);
$metadataStart = 3000 + 1000 + 2 * (30 + 24);
$locator = static fn (int $offset): string => 'CDEC' . pack('P', $offset);
$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
$pdfBody = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$peHeader = 'MZ' . str_repeat("\0", 0x3A) . pack('V', 0x80) . str_repeat("\0", 0x40) . "PE\0\0" . str_repeat("\0", 64);
$tarHeader = str_pad('file.txt', 100, "\0") . str_repeat("\0", 157) . "ustar\0" . '00' . str_repeat("\0", 247) . str_repeat('x', 512);
$ftyp = static function (string $major, string ...$compatible): string {
	$body = 'ftyp' . $major . "\0\0\0\0" . implode('', $compatible);
	return pack('N', strlen($body) + 4) . $body . str_repeat("\0", 32);
};

/** @var array<string, array{0: string, 1: string}> name => [content, expected kind or "cannot-tell"] */
$built = [
	'container, no trailer' => [$container, 'cedc'],
	'container, trailer' => [$container . $locator($metadataStart), 'cedc'],
	'container, spaces and a trailer pointing into them' => [$container . str_repeat(' ', 74238) . $locator(strlen($container) + 100), 'cedc'],
	'container, 7 spaces, no trailer' => [$container . str_repeat(' ', 7), 'cedc'],
	'container, ZIP64' => [$container64, 'cedc'],
	'container, ZIP64, padding and trailer' => [$container64 . str_repeat(' ', 2048) . $locator($metadataStart), 'cedc'],
	'container, padding beyond the 1 MiB bound' => [$container . str_repeat(' ', 1024 * 1024 + 10), 'cannot-tell'],
	'zip with header.pgp in a subfolder' => [makeZip(['dir/header.pgp' => 'x']), 'zip'],
	'zip followed by junk' => [makeZip(['a.txt' => 'a']) . 'junk', 'cannot-tell'],
	'empty zip' => [makeZip([]), 'zip'],
	'ooxml without a known part (Visio and the like)' => [makeZip(['[Content_Types].xml' => '<Types/>', 'visio/document.xml' => '<x/>']), 'cannot-tell'],
	'docx with backslash names' => [makeZip(['[Content_Types].xml' => '<Types/>', 'word\\document.xml' => '<w/>']), 'word'],
	'xlsx with a stray word/ entry' => [makeZip(['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<w/>', 'word/note.xml' => '<n/>']), 'excel'],
	'ooxml with two main parts' => [makeZip(['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<w/>', 'word/document.xml' => '<d/>']), 'cannot-tell'],
	'ooxml with its main part elsewhere' => [makeZip(['[Content_Types].xml' => '<Types/>', 'word/document2.xml' => '<d/>']), 'cannot-tell'],
	'epub' => [makeZip(['mimetype' => 'application/epub+zip', 'META-INF/container.xml' => '<c/>']), 'zip-package'],
	'odt with its mimetype not first' => [makeZip(['content.xml' => '<c/>', 'mimetype' => 'application/vnd.oasis.opendocument.text']), 'cannot-tell'],
	'html, doctype then a meta element' => ["<!DOCTYPE html><meta charset=utf-8><title>x</title><p>text", 'html'],
	'html, doctype then text that is not XML' => ["<!DOCTYPE html><!-- x --></textarea><script>x</script>", 'html'],
	'html fragment: a table' => ['<table><tr><td>1</td></tr></table>', 'cannot-tell'],
	'html fragment: markdown starting with <p>' => ["<p align=\"center\"><img src=\"logo.png\"></p>\n\n# Title\n", 'cannot-tell'],
	'xml declaration and a root named table' => ['<?xml version="1.0"?><table/>', 'xml'],
	'xml doctype and a root named a' => ['<!DOCTYPE a [ <?pi a>b]c ?> <!ENTITY e "x"> ]><a/>', 'xml'],
	'xhtml with a doctype' => ['<?xml version="1.0"?><!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "x"><html xmlns="http://www.w3.org/1999/xhtml"/>', 'xhtml'],
	'svg, namespace given by an internal entity (older Illustrator)' => ['<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.0//EN" "x" [<!ENTITY ns_svg "http://www.w3.org/2000/svg"><!ENTITY ns_xlink "http://www.w3.org/1999/xlink">]><svg xmlns="&ns_svg;" xmlns:xlink="&ns_xlink;"/>', 'svg'],
	'svg, namespace given by an external entity stays unresolved' => ['<!DOCTYPE svg [<!ENTITY ns SYSTEM "http://example.invalid/ns">]><svg xmlns="&ns;"/>', 'xml'],
	'doctype with a processing instruction holding ] > and a quote' => ['<!DOCTYPE svg [<?pi ] > " ?><!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"/>', 'svg'],
	'svg, UTF-16 without a byte-order mark after whitespace' => [mb_convert_encoding("\n  " . $svg, 'UTF-16LE', 'UTF-8'), 'svg'],
	'Excel 2003 XML spreadsheet' => ['<?xml version="1.0"?><?mso-application progid="Excel.Sheet"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"/>', 'excel-xml'],
	'Word 2003 XML document' => ['<?xml version="1.0"?><w:wordDocument xmlns:w="http://schemas.microsoft.com/office/word/2003/wordml"/>', 'word-xml'],
	'pdf header starting at byte 1020' => [str_repeat('x', 1020) . $pdfBody, 'pdf'],
	'pdf header starting at byte 1030' => [str_repeat('x', 1030) . $pdfBody, 'unknown'],
	'program with overlapping headers' => ["MZ\0\0PE\0\0" . str_repeat("\0", 0x34) . pack('V', 4) . str_repeat("\0", 64), 'program'],
	'html' => ["<!DOCTYPE html>\n<html lang=en><head><title>x</title></head></html>", 'html'],
	'html, lower-case doctype' => ["<!doctype html><!-- c --><HTML>", 'html'],
	'svg, UTF-16 with a byte-order mark' => ["\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $svg, 'UTF-16LE', 'UTF-8'), 'svg'],
	'svg, UTF-8 byte-order mark' => ["\xEF\xBB\xBF" . $svg, 'svg'],
	'svg, Illustrator doctype with an internal subset' => ['<?xml version="1.0"?><!-- Generator: Adobe Illustrator --><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [<!ENTITY ns_flows "http://ns.adobe.com/Flows/1.0/"><!ENTITY ns_extend "http://ns.adobe.com/Extensibility/1.0/">]><svg version="1.1" xmlns="http://www.w3.org/2000/svg" xmlns:x="&ns_extend;">', 'svg'],
	'svg with a prefix' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg"/>', 'svg'],
	'xml root named svg in another namespace' => ['<svg xmlns="urn:other"/>', 'xml'],
	'svgz' => [gzencode($svg), 'svg'],
	'gzip of text' => [gzencode(str_repeat('hello ', 1000)), 'gzip'],
	'gzip of 20 MiB of zeros' => [gzencode(str_repeat("\0", 20 * 1024 * 1024), 9), 'gzip'],
	'damaged gzip' => ["\x1F\x8B\x08\x00" . random_bytes(100), 'gzip'],
	'xml, 70 KiB comment before the root' => ['<?xml version="1.0"?><!--' . str_repeat('c', 70000) . '--><a/>', 'cannot-tell'],
	'xml, doctype that never closes' => ['<!DOCTYPE a [<!ENTITY x "y">', 'cannot-tell'],
	'text starting with <' => ['<3 this', 'unknown'],
	'tar' => [$tarHeader, 'tar'],
	'heif, mif1 only' => [$ftyp('mif1', 'mif1', 'miaf'), 'heic'],
	'avif' => [$ftyp('avif', 'mif1', 'avif', 'miaf'), 'unknown'],
	'mp4 video' => [$ftyp('isom', 'isom', 'mp41'), 'unknown'],
	'heic as a compatible brand' => [$ftyp('mif1', 'mif1', 'heic'), 'heic'],
	'program' => [$peHeader, 'program'],
	'MZ without a PE header' => ['MZ' . str_repeat("\0", 200), 'unknown'],
	'MZ with an offset past the end' => ['MZ' . str_repeat("\0", 0x3A) . pack('V', 0x7FFFFFF0) . str_repeat("\0", 64), 'unknown'],
	'pdf' => [$pdfBody, 'pdf'],
	'pdf with trailing NULs' => [$pdfBody . str_repeat("\0", 500), 'pdf'],
	'pdf with junk before the header' => ["junk line\n" . $pdfBody, 'pdf'],
	'pdf without an end marker' => ["%PDF-1.7\n" . str_repeat('x', 5000), 'cannot-tell'],
	'BigTIFF' => ["II+\0" . str_repeat("\0", 20), 'tiff'],
	'rtf' => ['{\\rtf1\\ansi hello}', 'rtf'],
	'macOS folder file' => ["\0\0\0\1Bud1" . str_repeat("\0", 100), 'unknown'],
	'OLE2, Word stream' => [makeOle('WordDocument', 0xFFFFFFFF, 0xFFFFFFFE), 'word97'],
	'OLE2, sibling loop in the tree' => [makeOle('WordDocument', 1, 0xFFFFFFFE), 'word97'],
	'OLE2, directory chain loop' => [makeOle('WordDocument', 0xFFFFFFFF, 0), 'cannot-tell'],
	'OLE2, installer class id' => [makeOle('x', 0xFFFFFFFF, 0xFFFFFFFE, "\x84\x10\x0C\x00\x00\x00\x00\x00\xC0\x00\x00\x00\x00\x00\x00\x46"), 'installer'],
	'OLE2, rights-protected Office' => [makeOle('EncryptedPackage', 0xFFFFFFFF, 0xFFFFFFFE), 'office-protected'],
	'OLE2, other' => [makeOle('Catalog', 0xFFFFFFFF, 0xFFFFFFFE), 'ole-other'],
	'empty' => ['', 'empty'],
];

$classifier = new Classifier();
// the limit is on this process's CPU time: a busy machine stretches the wall clock, not the work done
$cpuMs = static function (): float {
	$r = getrusage();
	return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000 + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1000;
};
echo "--- hand-built inputs\n";
foreach ($built as $what => [$content, $expected]) {
	$t = microtime(true);
	$c = $cpuMs();
	$d = $classifier->classify(new StringByteSource($content));
	$cpu = $cpuMs() - $c;
	$ms = (microtime(true) - $t) * 1000;
	// fixed-name: $what and $expected come from the list above
	check(describe($d) === $expected && $cpu < 1000 && $classifier->lastError === null, "$what: $expected",
		sprintf('%s, %.1f ms CPU, %.1f ms%s', $d, $cpu, $ms, $classifier->lastError !== null ? ' ERROR ' . $classifier->lastError->getMessage() : ''));
}

echo "--- large directories\n";
$many = [];
for ($i = 0; $i < 65535; $i++) {
	$many['f' . $i] = '';
}
$t = microtime(true);
$d = $classifier->classify(new StringByteSource(makeZip($many)));
check(describe($d) === 'zip', 'zip with exactly 65,535 entries, no ZIP64: zip', sprintf('%s, %.1f ms', $d, (microtime(true) - $t) * 1000));
$segmentsMany = [];
for ($i = 0; $i < 34000; $i++) {
	$segmentsMany[sprintf('%s.%06d', str_repeat('s', 240), $i)] = '';
}
$bigContainer = makeZip($segmentsMany + ['header.pgp' => 'h']);
$t = microtime(true);
$d = $classifier->classify(new StringByteSource($bigContainer));
check(describe($d) === 'cedc', 'container with a 10 MiB directory, header.pgp last: cedc', sprintf('%s, %.1f ms', $d, (microtime(true) - $t) * 1000));
$t = microtime(true);
$d = $classifier->classify(new StringByteSource(makeZip($segmentsMany)));
check(describe($d) === 'zip', 'zip with a 10 MiB directory: zip', sprintf('%s, %.1f ms', $d, (microtime(true) - $t) * 1000));
unset($many, $segmentsMany, $bigContainer);

echo "--- streams shorter than their declared size\n";
foreach ([1, 1000, 70000, 10 * 1024 * 1024] as $extra) {
	foreach (['zip' => makeZip(['a.txt' => 'a']), 'zip head only' => "PK\x03\x04" . str_repeat('x', 300), 'container' => $container, 'ole' => makeOle('WordDocument', 0xFFFFFFFF, 0xFFFFFFFE), 'pdf' => $pdfBody] as $what => $content) {
		$stream = fopen('php://memory', 'w+b');
		fwrite($stream, $content);
		$t = microtime(true);
		$c = $cpuMs();
		$d = $classifier->classify(new StreamByteSource($stream, strlen($content) + $extra));
		$cpu = $cpuMs() - $c;
		$ms = (microtime(true) - $t) * 1000;
		fclose($stream);
		// fixed-name: $what and $extra come from the lists above
		check(!$d->certain && $cpu < 1000 && $classifier->lastError === null, "$what, declared $extra bytes longer: cannot tell", sprintf('%s, %.1f ms CPU, %.1f ms', $d, $cpu, $ms));
	}
}
$damagedOdt = null;

// ---------------------------------------------------------------- generated samples

$expectedSamples = [
	'empty.pdf' => 'empty', 'hostile_laughs.xml' => 'xml', 'hostile_xxe.xml' => 'xml', 'image_named.svg' => 'png',
	'program_named.pdf' => 'program', 'sample.7z' => '7z', 'sample.dll' => 'program', 'sample.doc' => 'word97',
	'sample.docx' => 'word', 'sample.dotx' => 'word', 'sample.drawio' => 'drawio', 'sample.exe' => 'program',
	'sample.gif' => 'gif', 'sample.gpx' => 'gpx', 'sample.heic' => 'heic', 'sample.jpg' => 'jpeg', 'sample.kml' => 'kml',
	'sample.msi' => 'installer', 'sample.odp' => 'odp', 'sample.ods' => 'ods', 'sample.odt' => 'odt', 'sample.pdf' => 'pdf',
	'sample.png' => 'png', 'sample.ppt' => 'powerpoint97', 'sample.pptx' => 'powerpoint', 'sample.rar' => 'rar',
	'sample_rar4.rar' => 'rar', 'sample.svg' => 'svg', 'sample.tif' => 'tiff', 'sample.txt' => 'unknown',
	'sample.webp' => 'webp', 'sample.xhtml' => 'xhtml', 'sample.xls' => 'excel97', 'sample.xlsx' => 'excel',
	'sample.xml' => 'xml', 'sample.xsd' => 'xsd', 'sample.xsl' => 'xslt', 'sample.zip' => 'zip',
	'sample_noprolog.xml' => 'xml', 'sample_password.docx' => 'office-protected', 'sample_password.xlsx' => 'office-protected',
	'truncated.docx' => 'cannot-tell', 'truncated.pdf' => 'cannot-tell', 'workbook_named.docx' => 'excel',
];

$args = array_slice($argv, 1);
$samplesDir = null;
if (($i = array_search('--samples', $args, true)) !== false) {
	$samplesDir = $args[$i + 1] ?? null;
	array_splice($args, $i, 2);
}
$fuzzInputs = array_map(static fn (array $b): string => $b[0], array_filter($built, static fn (array $b): bool => strlen($b[0]) < 1024 * 1024));

if ($samplesDir !== null) {
	echo "--- samples in $samplesDir\n";
	foreach ($expectedSamples as $file => $expected) {
		$path = $samplesDir . '/' . $file;
		if (!is_file($path)) {
			// fixed-name: $file and $expected come from the list above
			check(false, "sample $file: $expected", 'missing');
			continue;
		}
		$d = $classifier->classify(StreamByteSource::forLocalFile($path));
		// fixed-name: as above
		check(describe($d) === $expected, "sample $file: $expected", (string)$d);
		$fuzzInputs[$file] = file_get_contents($path);
	}
	$odt = file_get_contents($samplesDir . '/sample.odt');
	$damagedOdt = $classifier->classify(new StringByteSource(substr($odt, 0, intdiv(strlen($odt), 2))));
	check(!$damagedOdt->certain && $damagedOdt->candidates === ['odt'], 'half an odt: cannot tell, odt the only candidate', (string)$damagedOdt);
} else {
	echo "--- samples: skipped (no --samples)\n";
}

// ---------------------------------------------------------------- real containers

foreach ($args as $file) {
	$t = microtime(true);
	$d = $classifier->classify(StreamByteSource::forLocalFile($file));
	// fixed-name: the caller's file
	check($d->kind === 'cedc', 'container ' . basename($file) . ': cedc', sprintf('%d bytes: %s, %.1f ms', filesize($file), $d, (microtime(true) - $t) * 1000));
}

// ---------------------------------------------------------------- the rule decision

$allowDocs = new TypeList(TypeList::ALLOW, ['word', 'word97', 'pdf']);
$allowDocsStrict = new TypeList(TypeList::ALLOW, ['word', 'word97', 'pdf'], [], true, true);
$allowZipAndText = new TypeList(TypeList::ALLOW, ['zip'], ['.TXT']);
$allowXml = new TypeList(TypeList::ALLOW, ['xml']);
$allowPdfByName = new TypeList(TypeList::ALLOW, ['pdf'], [], false);
$denyArchivesProgramsXml = new TypeList(TypeList::DENY, ['zip', 'program', 'xml']);
$denyWord = new TypeList(TypeList::DENY, ['word']);
$denyBat = new TypeList(TypeList::DENY, [], ['bat']);
$denyHtml = new TypeList(TypeList::DENY, ['html']);
$denyEmptyExtension = new TypeList(TypeList::DENY, [], ['', ' . ']);
$allowImages = new TypeList(TypeList::ALLOW, ['jpeg', 'png', 'gif', 'webp']);
$allowExcel97 = new TypeList(TypeList::ALLOW, ['excel97']);
$allowDocxByExtension = new TypeList(TypeList::ALLOW, [], ['docx']);

$of = static fn (string $kind): Detection => Detection::of($kind);
$cases = [
	[$allowDocs, 'a.docx', $of('word'), Verdict::PASS_CONTENT, true],
	[$allowDocs, 'a.docx', $of('office-protected'), Verdict::PASS_CONTENT, true],
	[$allowDocs, 'a.docx', $of('excel'), Verdict::REFUSE_CONTENT, false],
	[$allowDocs, 'a.doc', $of('rtf'), Verdict::PASS_CONTENT, true],
	[$allowDocs, 'A.PDF', $of('pdf'), Verdict::PASS_CONTENT, true],
	[$allowDocs, 'a.pdf', $of('program'), Verdict::REFUSE_CONTENT, false],
	[$allowDocs, 'a.pdf', Detection::unknown(), Verdict::REFUSE_CONTENT, false],
	[$allowDocs, 'a.pdf', Detection::cannotTell(['pdf'], 't'), Verdict::CANNOT_TELL, true],
	[$allowDocsStrict, 'a.pdf', Detection::cannotTell(['pdf'], 't'), Verdict::CANNOT_TELL, false],
	[$allowDocs, 'a.docx', Detection::cannotTell(['odt'], 't'), Verdict::REFUSE_CONTENT, false],
	[$allowDocs, 'a.docx', Detection::cannotTell(FileKinds::zipBased(), 't'), Verdict::CANNOT_TELL, true],
	[$allowDocs, 'a.pdf', Detection::empty(), Verdict::PASS_EMPTY, true],
	[$allowDocs, 'a.txt', Detection::unknown(), Verdict::REFUSE_NAME, false],
	[$allowDocs, 'noextension', Detection::unknown(), Verdict::REFUSE_NAME, false],
	[$allowDocs, '~$report.docx', Detection::unknown(), Verdict::PASS_ALWAYS_ALLOWED, true],
	[$allowDocs, '~$report.docx', $of('word'), Verdict::PASS_CONTENT, true],
	[$allowDocs, '~$report.docx', $of('program'), Verdict::REFUSE_CONTENT, false],
	[$allowDocs, '~$evil.exe', $of('program'), Verdict::REFUSE_NAME, false],
	[$allowDocs, '~$notes.txt', Detection::unknown(), Verdict::REFUSE_NAME, false],
	[$allowDocs, '~$install.bat', Detection::unknown(), Verdict::REFUSE_NAME, false],
	[$allowDocs, '~$report.docx', Detection::unknown()->withSize(162), Verdict::PASS_ALWAYS_ALLOWED, true],
	[$allowDocs, '~$report.docx', Detection::unknown()->withSize(2 * 1024 * 1024), Verdict::REFUSE_SIZE, false],
	[$allowDocs, 'desktop.ini', Detection::unknown()->withSize(1200000), Verdict::REFUSE_SIZE, false],
	[$allowDocs, '~WRD0002.tmp', $of('word'), Verdict::PASS_CONTENT, true],
	[$allowDocs, '~WRD0002.tmp', $of('program'), Verdict::REFUSE_CONTENT, false],
	[$allowDocs, '._report.docx', Detection::unknown()->withSize(4096), Verdict::PASS_ALWAYS_ALLOWED, true],
	[$allowDocs, '._setup.exe', Detection::unknown()->withSize(4096), Verdict::REFUSE_NAME, false],
	[$allowDocs, "Thumbs.db\n", $of('ole-other'), Verdict::REFUSE_NAME, false],
	[$allowDocs, 'a.doc', $of('word'), Verdict::PASS_CONTENT, true],
	[$allowDocs, 'a.doc', $of('html'), Verdict::PASS_CONTENT, true],
	[$allowImages, 'a.png', $of('jpeg'), Verdict::PASS_CONTENT, true],
	[$allowImages, 'a.png', $of('program'), Verdict::REFUSE_CONTENT, false],
	[$allowExcel97, 'export.xls', Detection::cannotTell(['html', 'xml'], 't'), Verdict::CANNOT_TELL, true],
	[$allowExcel97, 'sheet.xls', $of('excel-xml'), Verdict::PASS_CONTENT, true],
	[$allowDocxByExtension, 'a.docx', $of('program'), Verdict::REFUSE_CONTENT, false],
	[$allowDocxByExtension, 'a.docx', $of('word'), Verdict::PASS_CONTENT, true],
	[$allowDocs, 'folder/.DS_Store', Detection::unknown(), Verdict::PASS_ALWAYS_ALLOWED, true],
	[$allowDocs, 'Thumbs.db', $of('ole-other'), Verdict::PASS_ALWAYS_ALLOWED, true],
	[$allowDocs, '.~lock.report.odt#', Detection::unknown(), Verdict::PASS_ALWAYS_ALLOWED, true],
	[$allowZipAndText, 'a.zip', $of('word'), Verdict::PASS_CONTENT, true],
	[$allowZipAndText, 'a.zip', $of('cedc'), Verdict::PASS_CONTENT, true],
	[$allowZipAndText, 'a.zip', $of('7z'), Verdict::REFUSE_CONTENT, false],
	[$allowZipAndText, 'notes.txt', $of('program'), Verdict::PASS_NAME, true],
	[$allowXml, 'a.xml', $of('svg'), Verdict::PASS_CONTENT, true],
	[$allowXml, 'a.xml', $of('html'), Verdict::REFUSE_CONTENT, false],
	[$allowPdfByName, 'a.pdf', $of('program'), Verdict::PASS_NAME, true],
	[$denyArchivesProgramsXml, 'a.zip', $of('zip'), Verdict::REFUSE_NAME, false],
	[$denyArchivesProgramsXml, 'a.docx', $of('word'), Verdict::PASS_CONTENT, true],
	[$denyArchivesProgramsXml, 'a.cedc', $of('cedc'), Verdict::PASS_CONTENT, true],
	[$denyArchivesProgramsXml, 'a.bin', $of('zip'), Verdict::REFUSE_CONTENT, false],
	[$denyArchivesProgramsXml, 'photo.jpg', $of('program'), Verdict::REFUSE_CONTENT, false],
	[$denyArchivesProgramsXml, 'a.svg', $of('svg'), Verdict::PASS_CONTENT, true],
	[$denyArchivesProgramsXml, 'a.svg', $of('xml'), Verdict::REFUSE_CONTENT, false],
	[$denyArchivesProgramsXml, 'a.docx', Detection::cannotTell(FileKinds::zipBased(), 't'), Verdict::CANNOT_TELL, true],
	[$denyArchivesProgramsXml, 'a.pdf', Detection::empty(), Verdict::PASS_EMPTY, true],
	[$denyArchivesProgramsXml, 'a.txt', Detection::unknown(), Verdict::PASS_CONTENT, true],
	[$denyWord, 'a.bin', $of('office-protected'), Verdict::REFUSE_CONTENT, false],
	[$denyWord, 'budget.xlsx', $of('office-protected'), Verdict::PASS_CONTENT, true],
	[$denyWord, 'budget.docx', $of('office-protected'), Verdict::REFUSE_NAME, false],
	[$denyHtml, 'page.xhtml', $of('xhtml'), Verdict::REFUSE_NAME, false],
	[$denyHtml, 'page.bin', $of('xhtml'), Verdict::REFUSE_CONTENT, false],
	[$denyArchivesProgramsXml, 'book.epub', $of('zip-package'), Verdict::PASS_CONTENT, true],
	[$denyArchivesProgramsXml, 'README.md', Detection::cannotTell(['html', 'xml'], 't'), Verdict::CANNOT_TELL, true],
	[$denyBat, 'run.bat.', Detection::unknown(), Verdict::REFUSE_NAME, false],
	[$denyEmptyExtension, 'noextension', Detection::unknown(), Verdict::PASS_NAME, true],
	[$denyBat, 'run.BAT', Detection::unknown(), Verdict::REFUSE_NAME, false],
	[$denyBat, 'a.txt', Detection::unknown(), Verdict::PASS_NAME, true],
];
echo "--- rule decisions\n";
foreach ($cases as [$list, $name, $detection, $code, $allowed]) {
	$v = Judge::byContent($list, $name, $detection);
	$candidates = $detection->candidates;
	$seen = $detection->certain ? (string)$detection : 'cannot tell [' . (count($candidates) > 4
		? implode(', ', array_slice($candidates, 0, 3)) . ' and ' . (count($candidates) - 3) . ' more'
		: implode(', ', $candidates)) . ']';
	// fixed-name: the case and its expected verdict come from the list above
	check($v->code === $code && $v->allowed === $allowed, sprintf('%s list %s, %s, %s%s: %s %s', $list->list, implode('+', [...$list->kinds, ...$list->extensions]),
		addcslashes($name, "\0..\37"), $seen, $detection->size !== null ? ", $detection->size bytes" : '', $code, $allowed ? 'allowed' : 'refused'),
		$v->code . ' ' . ($v->allowed ? 'allowed' : 'refused') . " ($detection)");
}
$byName = Judge::byName($allowDocs, 'big.docx');
check($byName->code === Verdict::CHECK_CONTENT && $byName->allowed, 'by name before the upload: big.docx needs a content check');
$byName = Judge::byName($allowDocs, 'big.iso');
check($byName->code === Verdict::REFUSE_NAME && !$byName->allowed, 'by name before the upload: big.iso is refused');
try {
	new TypeList(TypeList::ALLOW, ['no-such-kind']);
	check(false, 'an unknown kind is rejected');
} catch (InvalidArgumentException) {
	check(true, 'an unknown kind is rejected');
}

// ---------------------------------------------------------------- fuzz

echo "--- fuzz\n";
mt_srand(20261204);
$runs = 0;
$slowest = 0.0; // CPU milliseconds, as the limits above
$slowestWall = 0.0;
$errors = [];
foreach ($fuzzInputs as $name => $content) {
	for ($i = 0; $i < 150; $i++) {
		$m = $content;
		$len = strlen($m);
		switch ($i % 5) {
			case 0: // cut
				$m = substr($m, 0, $len > 0 ? mt_rand(0, $len) : 0);
				break;
			case 1: // flip bytes
				for ($k = mt_rand(1, 20); $k > 0 && $len > 0; $k--) {
					$p = mt_rand(0, $len - 1);
					$m[$p] = chr(mt_rand(0, 255));
				}
				break;
			case 2: // overwrite a 4-byte field with an extreme value
				if ($len >= 4) {
					$m = substr_replace($m, pack('V', [0, 0xFFFFFFFF, 0x7FFFFFFF, 0xFFFFFFFE, mt_rand()][mt_rand(0, 4)]), mt_rand(0, $len - 4), 4);
				}
				break;
			case 3: // insert a signature somewhere
				$sig = ["PK\x05\x06", "PK\x01\x02", "PK\x06\x07", '<!DOCTYPE', '<!--', '"', '[', 'CDEC', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"][mt_rand(0, 8)];
				$m = substr_replace($m, $sig, $len > 0 ? mt_rand(0, $len) : 0, 0);
				break;
			default: // append padding
				$m .= str_repeat([' ', "\0"][mt_rand(0, 1)], mt_rand(1, 5000));
		}
		$t = microtime(true);
		$c = $cpuMs();
		try {
			$classifier->classify(new StringByteSource($m));
			$e = $classifier->lastError;
		} catch (Throwable $e) {
			// classify() catches everything; an escape is a defect too
		}
		if ($e !== null) {
			$errors[] = "$name #$i: " . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
		}
		$slowest = max($slowest, $cpuMs() - $c);
		$slowestWall = max($slowestWall, microtime(true) - $t);
		$runs++;
	}
}
check($errors === [], 'mutated inputs classified without an error', "$runs inputs" . ($errors === [] ? '' : ', ' . count($errors) . " errors:\n" . implode("\n", array_slice($errors, 0, 10))));
check($slowest < 1000, 'slowest mutated input under 1 s', sprintf('%.1f ms CPU, %.1f ms', $slowest, $slowestWall * 1000));

finish();
