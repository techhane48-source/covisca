<?php
declare(strict_types=1);

/**
 * Basit XLSX okuyucu (PhpSpreadsheet olmadan). Sadece ilk sayfayı okur.
 * @return array<int, array<int, string>>
 */
function xlsx_read_rows(string $path, int $maxRows = 0): array {
    // Güvenlik: çok büyük / zip bomb dosyaları belleği tüketmesin.
    $size = is_file($path) ? (int)filesize($path) : 0;
    if ($size > 20 * 1024 * 1024) {
        throw new RuntimeException('Dosya çok büyük (en fazla 20 MB).');
    }
    if ($maxRows <= 0) $maxRows = 50000;

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('xlsx acilamadi: ' . $path);
    }
    // Açılmış içerik toplamı da sınırlanır (sıkıştırılmış dev dosya saldırısı).
    $uncompressed = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $uncompressed += (int)($stat['size'] ?? 0);
        if ($uncompressed > 120 * 1024 * 1024) {
            $zip->close();
            throw new RuntimeException('Dosya açıldığında çok büyüyor (en fazla 120 MB).');
        }
    }

    // Paylaşılan metinler
    $shared = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml !== false) {
        // Bazı üreticiler (ör. .NET) elementleri "x:" önekiyle yazar; öneki temizle.
        $ssXml = preg_replace('/<(\/?)[A-Za-z0-9_]+:/', '<$1', (string)$ssXml);
        $ss = simplexml_load_string($ssXml);
        foreach ($ss->si as $si) {
            $text = '';
            if (isset($si->t)) {
                $text = (string)$si->t;
            } else {
                foreach ($si->r as $r) {
                    $text .= (string)$r->t;
                }
            }
            $shared[] = $text;
        }
    }

    // İlk çalışma sayfası
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        // fallback: ilk bulunan sheet
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            if (strpos($n, 'xl/worksheets/sheet') === 0) {
                $sheetXml = $zip->getFromName($n);
                break;
            }
        }
    }
    $zip->close();
    if ($sheetXml === false) throw new RuntimeException('sheet bulunamadi');

    $rows = [];
    // Önekli (x:) element adlarını normalize et (bkz. yukarıdaki sharedStrings notu).
    $sheetXml = preg_replace('/<(\/?)[A-Za-z0-9_]+:/', '<$1', (string)$sheetXml);
    $xml = simplexml_load_string($sheetXml);
    if ($xml === false) throw new RuntimeException('sheet xml okunamadi');
    foreach ($xml->sheetData->row as $row) {
        $cells = [];
        $maxCol = 0;
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];              // ör. "B12"
            $colLetters = preg_replace('/\d+/', '', $ref);
            $col = 0;
            for ($i = 0; $i < strlen($colLetters); $i++) {
                $col = $col * 26 + (ord($colLetters[$i]) - 64);
            }
            $col--; // 0 tabanlı
            $type = (string)$c['t'];
            $v = isset($c->v) ? (string)$c->v : '';
            if ($type === 's') {
                $v = $shared[(int)$v] ?? '';
            } elseif ($type === 'inlineStr') {
                $v = (string)($c->is->t ?? '');
            }
            $cells[$col] = $v;
            if ($col > $maxCol) $maxCol = $col;
        }
        if ($cells === []) continue;
        $line = [];
        for ($i = 0; $i <= $maxCol; $i++) {
            $line[$i] = $cells[$i] ?? '';
        }
        $rows[] = $line;
        if ($maxRows > 0 && count($rows) >= $maxRows) break;
    }
    return $rows;
}
