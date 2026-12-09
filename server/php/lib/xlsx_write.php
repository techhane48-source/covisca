<?php
declare(strict_types=1);

/*
 * covisca — minimal XLSX yazıcı (tek sayfa, satır dizisi).
 * Trendyol'a yüklenecek fiyat güncelleme dosyası için kullanılır.
 */

/** XML kaçışı (kontrol karakterleri atılır). */
function xlsx_x(string $s): string {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Sütun indeksini A, B, … AA biçimine çevirir. */
function xlsx_col(int $i): string {
    $name = '';
    $i++;
    while ($i > 0) {
        $mod = ($i - 1) % 26;
        $name = chr(65 + $mod) . $name;
        $i = intdiv($i - 1, 26);
    }
    return $name;
}

/**
 * Satırları XLSX olarak yazar.
 * @param array<int, array<int, string|int|float|null>> $rows ilk satır başlık
 */
function xlsx_write(string $path, array $rows, string $sheetName = 'Sheet1'): bool {
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>';
    $r = 0;
    foreach ($rows as $row) {
        $r++;
        $sheet .= '<row r="' . $r . '">';
        $c = 0;
        foreach ((array)$row as $value) {
            $ref = xlsx_col($c) . $r;
            $c++;
            if ($value === null || $value === '') {
                $sheet .= '<c r="' . $ref . '"/>';
            } elseif (is_int($value) || is_float($value)) {
                $sheet .= '<c r="' . $ref . '"><v>' . (string)$value . '</v></c>';
            } else {
                // Metinler her zaman metin olarak yazılır (barkodlar sayıya dönüşmesin).
                $sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_x((string)$value) . '</t></is></c>';
            }
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData></worksheet>';

    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . xlsx_x($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ];

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return false;
    }
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    return $zip->close();
}
