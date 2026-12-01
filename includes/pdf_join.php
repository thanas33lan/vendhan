<?php
/**
 * Join PDFs into one, in pure PHP (no pdfunite / exec — Hostinger has them switched off).
 * Made for dompdf output (classic xref table, no object streams, no encryption): every file's objects are copied with
 * new numbers, and each file's page tree is hung under one new Pages root, so page sizes, fonts and inherited
 * resources stay exactly as they were. Anything it cannot read safely throws RuntimeException.
 */

/** @param string[] $pdfs PDF file contents, in order. Returns the joined PDF's bytes. */
function pdf_join(array $pdfs): string
{
    if (!$pdfs) throw new RuntimeException('No PDFs to join.');
    $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];      // new object number => byte offset
    $next = 1;          // next free object number
    $kids = []; $count = 0;
    $parts = [];
    foreach ($pdfs as $i => $pdf) $parts[] = pdf_join_parse($pdf, $i + 1);

    $pagesRoot = 1 + array_sum(array_map(fn($p) => $p['max'], $parts));   // numbers after every copied object
    foreach ($parts as $p) {
        $shift = $next - 1;
        foreach ($p['objs'] as $n => $body) {
            $body = pdf_join_renumber($body, $shift);
            if ($n === $p['pages']) {   // the file's own Pages node becomes a child of the new root
                $at = strpos($body, '<<');
                if ($at === false) throw new RuntimeException('Bad page tree in PDF.');
                $body = substr($body, 0, $at + 2) . " /Parent $pagesRoot 0 R " . substr($body, $at + 2);
            }
            $offsets[$n + $shift] = strlen($out);
            $out .= ($n + $shift) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $kids[] = ($p['pages'] + $shift) . ' 0 R';
        $count += $p['count'];
        $next += $p['max'];
    }
    $offsets[$pagesRoot] = strlen($out);
    $out .= "$pagesRoot 0 obj\n<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count $count >>\nendobj\n";
    $catalog = $pagesRoot + 1;
    $offsets[$catalog] = strlen($out);
    $out .= "$catalog 0 obj\n<< /Type /Catalog /Pages $pagesRoot 0 R >>\nendobj\n";

    $xref = strlen($out);
    $size = $catalog + 1;
    $out .= "xref\n0 $size\n0000000000 65535 f \n";
    for ($n = 1; $n < $size; $n++) {
        $out .= isset($offsets[$n]) ? sprintf("%010d 00000 n \n", $offsets[$n]) : "0000000000 65535 f \n";
    }
    $out .= "trailer\n<< /Size $size /Root $catalog 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $out;
}

/** Read one PDF: its objects (number => body without "n 0 obj"/"endobj"), highest number, Pages node and page count. */
function pdf_join_parse(string $pdf, int $which): array
{
    $bad = fn($why) => new RuntimeException("PDF $which cannot be joined: $why.");
    if (strncmp($pdf, '%PDF-', 5) !== 0) throw $bad('not a PDF');
    if (!preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $m)) throw $bad('no end marker');
    $xref = (int) $m[1];
    if (substr($pdf, $xref, 4) !== 'xref') throw $bad('compressed cross-reference');
    $tpos = strpos($pdf, 'trailer', $xref);
    if ($tpos === false) throw $bad('no trailer');
    $trailer = substr($pdf, $tpos);
    if (strpos($trailer, '/Encrypt') !== false) throw $bad('encrypted');
    if (strpos($trailer, '/Prev') !== false) throw $bad('edited after saving');
    if (!preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $trailer, $m)) throw $bad('no catalog');
    $root = (int) $m[1];
    $info = preg_match('/\/Info\s+(\d+)\s+\d+\s+R/', $trailer, $m) ? (int) $m[1] : 0;

    // xref subsections: "start count" then count 20-byte lines
    $table = substr($pdf, $xref + 4, $tpos - $xref - 4);
    $at = [];
    if (!preg_match_all('/(\d+)\s+(\d+)\s*[\r\n]+((?:\d{10} \d{5} [nf][ \r\n]{1,2})*)/', $table, $subs, PREG_SET_ORDER)) throw $bad('empty cross-reference');
    foreach ($subs as $s) {
        preg_match_all('/(\d{10}) (\d{5}) ([nf])/', $s[3], $rows, PREG_SET_ORDER);
        foreach ($rows as $k => $r) if ($r[3] === 'n') $at[(int) $s[1] + $k] = (int) $r[1];
    }
    if (!$at) throw $bad('no objects');

    // each object runs to the next object's offset (or the xref), so stream bytes are never searched
    $ends = array_values(array_unique(array_merge(array_values($at), [$xref])));
    sort($ends);
    $objs = [];
    foreach ($at as $n => $off) {
        $end = $ends[array_search($off, $ends, true) + 1];
        $raw = substr($pdf, $off, $end - $off);
        if (!preg_match('/^\s*' . $n . '\s+\d+\s+obj\b\s*/', $raw, $h)) throw $bad("object $n is not where the table says");
        $e = strrpos($raw, 'endobj');
        if ($e === false) throw $bad("object $n has no end");
        $objs[$n] = rtrim(substr($raw, strlen($h[0]), $e - strlen($h[0])));
    }
    if (!isset($objs[$root]) || !preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $objs[$root], $m)) throw $bad('no page tree');
    $pages = (int) $m[1];
    if (!isset($objs[$pages]) || !preg_match('/\/Count\s+(\d+)/', $objs[$pages], $m)) throw $bad('no page count');
    unset($objs[$root], $objs[$info]);   // the old catalog and info are not needed; a new catalog is written
    return ['objs' => $objs, 'max' => max(array_keys($at)), 'pages' => $pages, 'count' => (int) $m[1]];
}

/** Add $shift to every "n g R" reference in the object's dictionary part (never inside stream data). */
function pdf_join_renumber(string $body, int $shift): string
{
    if ($shift === 0) return $body;
    $dict = $body; $stream = '';
    if (preg_match('/\bstream\r?\n/', $body, $m, PREG_OFFSET_CAPTURE)) {
        $dict = substr($body, 0, $m[0][1]);
        $stream = substr($body, $m[0][1]);
    }
    return preg_replace_callback('/(?<![\d.])(\d+)(\s+\d+\s+R)\b/', fn($x) => ((int) $x[1] + $shift) . $x[2], $dict) . $stream;
}
