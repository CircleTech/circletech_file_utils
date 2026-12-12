<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OCA\CircleTechFileUtils\Check\Detection;
use OCA\CircleTechFileUtils\Check\FileKinds;
use OCP\IL10N;

/** The names users and administrators see for file kinds. */
final class KindLabels {
	public static function label(IL10N $l, string $kind): string {
		return match ($kind) {
			'cedc' => $l->t('CryptoCult container'),
			'word' => $l->t('Word 2007 document'),
			'excel' => $l->t('Excel 2007 spreadsheet'),
			'powerpoint' => $l->t('PowerPoint 2007 presentation'),
			'word97' => $l->t('Microsoft Word document'),
			'excel97' => $l->t('Excel spreadsheet'),
			'powerpoint97' => $l->t('PowerPoint presentation'),
			'odt' => $l->t('ODT document'),
			'ods' => $l->t('ODS spreadsheet'),
			'odp' => $l->t('ODP presentation'),
			'odg' => $l->t('ODG drawing'),
			'rtf' => $l->t('Rich Text document'),
			'pdf' => $l->t('PDF document'),
			'jpeg' => $l->t('JPEG image'),
			'png' => $l->t('PNG image'),
			'gif' => $l->t('GIF image'),
			'webp' => $l->t('WebP image'),
			'tiff' => $l->t('TIFF image'),
			'heic' => $l->t('HEIC image'),
			'program' => $l->t('Windows program'),
			'installer' => $l->t('Windows Installer package'),
			'zip' => $l->t('Zip archive'),
			'7z' => $l->t('7-zip archive'),
			'rar' => $l->t('RAR archive'),
			'gzip' => $l->t('Gzip archive'),
			'tar' => $l->t('Tar archive'),
			'xml' => $l->t('XML document'),
			'svg' => $l->t('SVG image'),
			'xsd' => $l->t('XML schema'),
			'xslt' => $l->t('XSLT stylesheet'),
			'kml' => $l->t('KML geographic data'),
			'gpx' => $l->t('GPX geographic data'),
			'drawio' => $l->t('draw.io diagram'),
			'xhtml' => $l->t('XHTML document'),
			'html' => $l->t('HTML document'),
			'office-protected' => $l->t('protected Office document'),
			'opendocument' => $l->t('OpenDocument file'),
			'zip-package' => $l->t('ZIP-based document of another type'),
			'word-xml' => $l->t('Word 2003 XML document'),
			'excel-xml' => $l->t('Excel 2003 XML spreadsheet'),
			'ole-other' => $l->t('Microsoft compound file'),
			FileKinds::EMPTY => $l->t('empty file'),
			default => $l->t('unrecognised content'),
		};
	}

	public static function group(IL10N $l, string $group): string {
		return match ($group) {
			'containers' => $l->t('Containers'),
			'documents' => $l->t('Documents'),
			'images' => $l->t('Images'),
			'programs' => $l->t('Programs'),
			// TRANSLATORS: a group of file types: compressed archives such as ZIP, RAR and 7z (not "files")
			'archives' => $l->t('Archives'),
			'xml' => $l->t('XML and web'),
			default => $group,
		};
	}

	/** What a detection found, for the violations list. */
	public static function detection(IL10N $l, ?string $detected): string {
		if ($detected === null || $detected === '') {
			return '';
		}
		if ($detected === Detection::CANNOT_TELL) {
			return $l->t('could not be checked');
		}
		return self::label($l, $detected);
	}
}
