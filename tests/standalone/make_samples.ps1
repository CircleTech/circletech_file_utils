# SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
# SPDX-License-Identifier: AGPL-3.0-or-later
<#
Makes the sample files the content checkers are tested on, on a Windows PC with Microsoft Office and 7-Zip.
Usage: pwsh -File make_samples.ps1 -OutDir <empty folder>
The samples are generated here, not committed: Office output and the copied system files are build-specific.
WebP, HEIC and RAR cannot be produced with what a Windows PC has; for them the script writes the smallest byte
layout the format starts with, which is what the checkers look at.
#>
param([Parameter(Mandatory)] [string] $OutDir)

$ErrorActionPreference = 'Stop'
New-Item -ItemType Directory -Force $OutDir | Out-Null
$OutDir = (Resolve-Path $OutDir).Path
function Out([string] $name) { Join-Path $OutDir $name }
$text = 'CircleTech File Utils sample. Příliš žluťoučký kůň.'

# --- Word: docx, doc, password-protected docx, odt, pdf, docm-free template
$word = New-Object -ComObject Word.Application
$word.Visible = $false
$word.DisplayAlerts = 0
try {
	$d = $word.Documents.Add()
	$d.Content.Text = $text
	$d.SaveAs2((Out 'sample.docx'), 12)   # wdFormatXMLDocument
	$d.SaveAs2((Out 'sample.doc'), 0)     # wdFormatDocument97
	$d.SaveAs2((Out 'sample.odt'), 23)    # wdFormatOpenDocumentText
	$d.SaveAs2((Out 'sample.pdf'), 17)    # wdFormatPDF
	$d.SaveAs2((Out 'sample.dotx'), 14)   # wdFormatXMLTemplate
	$d.Password = 'sample'
	$d.SaveAs2((Out 'sample_password.docx'), 12)
	$d.Close(0)
} finally { $word.Quit(); [void][Runtime.InteropServices.Marshal]::ReleaseComObject($word) }

# --- Excel: xlsx, xls, password-protected xlsx, ods
$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
try {
	$wb = $excel.Workbooks.Add()
	$wb.Worksheets.Item(1).Range('A1').Value2 = $text
	$wb.SaveAs((Out 'sample.xlsx'), 51)   # xlOpenXMLWorkbook
	$wb.SaveAs((Out 'sample.xls'), 56)    # xlExcel8
	$wb.SaveAs((Out 'sample.ods'), 60)    # xlOpenDocumentSpreadsheet
	$wb.SaveAs((Out 'sample_password.xlsx'), 51, 'sample')
	$wb.Close($false)
} finally { $excel.Quit(); [void][Runtime.InteropServices.Marshal]::ReleaseComObject($excel) }

# --- PowerPoint: pptx, ppt, odp
$pp = New-Object -ComObject PowerPoint.Application
try {
	$p = $pp.Presentations.Add(0)     # no window
	$slide = $p.Slides.Add(1, 2)      # ppLayoutText
	$slide.Shapes.Item(1).TextFrame.TextRange.Text = $text
	$p.SaveAs((Out 'sample.pptx'), 24) # ppSaveAsOpenXMLPresentation
	$p.SaveAs((Out 'sample.ppt'), 1)   # ppSaveAsPresentation
	$p.SaveAs((Out 'sample.odp'), 35)  # ppSaveAsOpenDocumentPresentation
	$p.Close()
} finally { $pp.Quit(); [void][Runtime.InteropServices.Marshal]::ReleaseComObject($pp) }

# --- images through System.Drawing
Add-Type -AssemblyName System.Drawing
$bmp = New-Object System.Drawing.Bitmap 32, 32
$g = [System.Drawing.Graphics]::FromImage($bmp)
$g.Clear([System.Drawing.Color]::SteelBlue)
$g.Dispose()
$bmp.Save((Out 'sample.png'), [System.Drawing.Imaging.ImageFormat]::Png)
$bmp.Save((Out 'sample.jpg'), [System.Drawing.Imaging.ImageFormat]::Jpeg)
$bmp.Save((Out 'sample.gif'), [System.Drawing.Imaging.ImageFormat]::Gif)
$bmp.Save((Out 'sample.tif'), [System.Drawing.Imaging.ImageFormat]::Tiff)
$bmp.Dispose()

# --- byte layouts for what Windows cannot write
function Write-Bytes([string] $name, [byte[]] $bytes) { [IO.File]::WriteAllBytes((Out $name), $bytes) }
$ascii = [Text.Encoding]::ASCII
# WebP: RIFF <size LE> WEBP VP8L <size> + a minimal lossless 1x1 bitstream
$vp8l = [byte[]](0x2f, 0x00, 0x00, 0x00, 0x00, 0x88, 0x88, 0x08, 0x08, 0x00)
$chunk = $ascii.GetBytes('VP8L') + [BitConverter]::GetBytes([uint32]$vp8l.Length) + $vp8l
Write-Bytes 'sample.webp' ($ascii.GetBytes('RIFF') + [BitConverter]::GetBytes([uint32]($chunk.Length + 4)) + $ascii.GetBytes('WEBP') + $chunk)
# HEIC: an ftyp box, major brand heic, compatible mif1 heic
$ftyp = $ascii.GetBytes('ftyp') + $ascii.GetBytes('heic') + [byte[]](0, 0, 0, 0) + $ascii.GetBytes('mif1') + $ascii.GetBytes('heic')
$boxSize = [BitConverter]::GetBytes([uint32]($ftyp.Length + 4)); [Array]::Reverse($boxSize)
Write-Bytes 'sample.heic' ($boxSize + $ftyp + [byte[]](0) * 64)
# RAR 5 and RAR 4 signatures followed by filler
Write-Bytes 'sample.rar' ([byte[]](0x52, 0x61, 0x72, 0x21, 0x1A, 0x07, 0x01, 0x00) + [byte[]](0) * 64)
Write-Bytes 'sample_rar4.rar' ([byte[]](0x52, 0x61, 0x72, 0x21, 0x1A, 0x07, 0x00) + [byte[]](0) * 64)

# --- archives
Compress-Archive -Path (Out 'sample.png') -DestinationPath (Out 'sample.zip') -Force
& 'C:\Program Files\7-Zip\7z.exe' a -bso0 -bsp0 (Out 'sample.7z') (Out 'sample.png') | Out-Null

# --- programs (copied from Windows)
Copy-Item "$env:WINDIR\System32\notepad.exe" (Out 'sample.exe')
Copy-Item "$env:WINDIR\System32\version.dll" (Out 'sample.dll')
$msi = Get-ChildItem "$env:WINDIR\Installer\*.msi" -Force -ErrorAction SilentlyContinue | Sort-Object Length | Select-Object -First 1
if ($msi) { Copy-Item $msi.FullName (Out 'sample.msi') }

# --- the XML family, written as text (UTF-8 without BOM)
$utf8 = New-Object Text.UTF8Encoding $false
function Write-Text([string] $name, [string] $body) { [IO.File]::WriteAllText((Out $name), $body, $utf8) }
Write-Text 'sample.xml' "<?xml version=`"1.0`" encoding=`"UTF-8`"?>`n<note><to>x</to></note>`n"
Write-Text 'sample_noprolog.xml' "<note><to>x</to></note>`n"
Write-Text 'sample.svg' "<?xml version=`"1.0`"?>`n<svg xmlns=`"http://www.w3.org/2000/svg`" width=`"4`" height=`"4`"><rect width=`"4`" height=`"4`"/></svg>`n"
Write-Text 'sample.xsd' "<?xml version=`"1.0`"?>`n<xs:schema xmlns:xs=`"http://www.w3.org/2001/XMLSchema`"><xs:element name=`"a`" type=`"xs:string`"/></xs:schema>`n"
Write-Text 'sample.xsl' "<?xml version=`"1.0`"?>`n<xsl:stylesheet version=`"1.0`" xmlns:xsl=`"http://www.w3.org/1999/XSL/Transform`"/>`n"
Write-Text 'sample.kml' "<?xml version=`"1.0`"?>`n<kml xmlns=`"http://www.opengis.net/kml/2.2`"><Document/></kml>`n"
Write-Text 'sample.gpx' "<?xml version=`"1.0`"?>`n<gpx version=`"1.1`" creator=`"x`" xmlns=`"http://www.topografix.com/GPX/1/1`"/>`n"
Write-Text 'sample.drawio' "<mxfile host=`"app.diagrams.net`"><diagram id=`"a`" name=`"Page-1`">x</diagram></mxfile>`n"
Write-Text 'sample.xhtml' "<?xml version=`"1.0`"?>`n<html xmlns=`"http://www.w3.org/1999/xhtml`"><head><title>x</title></head><body/></html>`n"
# hostile XML: classified by its root element; the checker expands and fetches nothing
Write-Text 'hostile_xxe.xml' "<?xml version=`"1.0`"?>`n<!DOCTYPE a [<!ENTITY x SYSTEM `"file:///etc/passwd`">]>`n<a>&x;</a>`n"
Write-Text 'hostile_laughs.xml' ("<?xml version=`"1.0`"?>`n<!DOCTYPE l [<!ENTITY l0 `"ha`">" + ((1..9 | ForEach-Object { "<!ENTITY l$_ `"" + ("&l$($_ - 1);" * 10) + "`">" }) -join '') + "]>`n<l>&l9;</l>`n")
Write-Text 'sample.txt' "$text`n"

# --- wrong names and damaged copies
Copy-Item (Out 'sample.exe') (Out 'program_named.pdf')
Copy-Item (Out 'sample.xlsx') (Out 'workbook_named.docx')
Copy-Item (Out 'sample.png') (Out 'image_named.svg')
$pdf = [IO.File]::ReadAllBytes((Out 'sample.pdf'))
[IO.File]::WriteAllBytes((Out 'truncated.pdf'), $pdf[0..([int]($pdf.Length / 2))])
$docx = [IO.File]::ReadAllBytes((Out 'sample.docx'))
[IO.File]::WriteAllBytes((Out 'truncated.docx'), $docx[0..([int]($docx.Length / 2))])
[IO.File]::WriteAllBytes((Out 'empty.pdf'), [byte[]]@())

Get-ChildItem $OutDir | Sort-Object Name | ForEach-Object { '{0,-26} {1,10}' -f $_.Name, $_.Length }
