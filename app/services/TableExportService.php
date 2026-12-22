<?php
/**
 * Sends one table as Excel, CSV or PDF. No external library is needed.
 * @phpstan-type Table array{title: string, headers: string[], rows: array<int, array<int, string|int|float>>, widths: int[]}
 */
require_once __DIR__ . '/AttendanceExcelService.php';

class TableExportService {

    /** @param array<string, int> $cellStyles cell text => Excel style id, e.g. coloured status codes */
    public static function send(string $format, string $filename, string $title, array $headers, array $rows, array $widths, array $cellStyles = [], int $freeze = 1): void {
        if ($format === 'csv') {
            $body = self::csv($headers, $rows);
            $type = 'text/csv; charset=utf-8';
        } elseif ($format === 'pdf') {
            $body = self::pdf($title, $headers, $rows, $widths);
            $type = 'application/pdf';
        } else {
            $format = 'xlsx';
            $body = AttendanceExcelService::buildTable($title, $headers, $rows, $widths, $cellStyles, $freeze);
            $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $filename . '.' . $format . '"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: private, no-store');
        echo $body;
        exit();
    }

    public static function csv(array $headers, array $rows): string {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF"); // lets Excel read accented names
        fputcsv($f, $headers, ',', '"', '');
        foreach ($rows as $r) {
            // A leading = + - @ in text would run as a formula when the file is opened.
            fputcsv($f, array_map(fn($v) => is_string($v) && !is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $r), ',', '"', '');
        }
        rewind($f);
        $out = stream_get_contents($f);
        fclose($f);
        return $out;
    }

    /** A4 landscape table with a repeated header row and page numbers. */
    public static function pdf(string $title, array $headers, array $rows, array $widths): string {
        $w = 842; $h = 595; $m = 28; $rowH = 15;
        $scale = ($w - 2 * $m) / max(1, array_sum($widths));
        $cols = array_map(fn($x) => $x * $scale, $widths);
        $size = max(4.5, min(8.0, min($cols) / 3.2));
        $enc = fn(string $s) => strtr((string) iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ']);
        $line = function (array $cells, float $y, string $font) use ($cols, $m, $size, $enc) {
            $x = $m;
            $s = '';
            foreach (array_values($cells) as $i => $c) {
                $fit = max(1, (int) floor(($cols[$i] - 3) / ($size * 0.52)));
                $c = (string) $c;
                if (mb_strlen($c) > $fit) { $c = mb_substr($c, 0, max(1, $fit - 1)) . ($fit > 3 ? '…' : ''); }
                $s .= sprintf("BT /%s %.1F Tf %.1F %.1F Td (%s) Tj ET\n", $font, $size, $x + 2, $y + 4.5, $enc($c));
                $x += $cols[$i];
            }
            return $s;
        };
        $perPage = (int) floor(($h - 2 * $m - 46) / $rowH);
        $pages = array_chunk($rows, $perPage) ?: [[]];
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
                    4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        foreach ($pages as $i => $chunk) {
            $y = $h - $m - 12;
            $s = sprintf("BT /F2 13 Tf %d %.1F Td (%s) Tj ET\n", $m, $y, $enc($title));
            $y -= 26;
            $s .= sprintf("0.90 0.93 0.98 rg %d %.1F %d %d re f 0 g\n", $m, $y, $w - 2 * $m, $rowH) . $line($headers, $y, 'F2');
            foreach ($chunk as $r) {
                $y -= $rowH;
                $s .= $line($r, $y, 'F1') . sprintf("0.85 G %d %.1F m %d %.1F l S\n", $m, $y, $w - $m, $y);
            }
            $s .= sprintf("BT /F1 8 Tf %d %d Td (Page %d of %d) Tj ET\n", $w - $m - 60, $m - 12, $i + 1, count($pages));
            $page = 5 + $i * 2;
            $kids[] = "{$page} 0 R";
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$w} {$h}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents " . ($page + 1) . ' 0 R >>';
            $objects[$page + 1] = '<< /Length ' . strlen($s) . " >>\nstream\n{$s}endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $o) {
            $offsets[$n] = strlen($pdf);
            $pdf .= "{$n} 0 obj\n{$o}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) { $pdf .= sprintf("%010d 00000 n \n", $o); }
        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
