<?php
/**
 * AttendanceExcelService — Generates a styled native .xlsx workbook for the
 * Daily / Range Attendance Report (pure PHP, zero external extension dependencies).
 */
class AttendanceExcelService {

    /**
     * Build a binary .xlsx workbook matching the styled Attendance Report layout.
     *
     * @param array<int, object> $rows         Checked-in attendance rows
     * @param array<int, object> $notCheckedIn Pending / not-checked-in user rows
     */
    public static function buildWorkbook(string $from, string $to, array $rows, array $notCheckedIn, array $summary = [], array $teamSummary = []): string {
        $isSingleDay = ($from === $to);
        $sheetTitle = $isSingleDay
            ? 'Attendance ' . date('d-M-Y', strtotime($to))
            : 'Attendance ' . date('d-M', strtotime($from)) . ' to ' . date('d-M', strtotime($to));
        $sheetTitle = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $sheetTitle), 0, 31);

        $bannerText = $isSingleDay
            ? 'Daily Attendance Report — ' . date('j F Y', strtotime($to))
            : 'Attendance Report — ' . date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to));

        $records = [];
        foreach ($rows as $r) {
            $statusNorm = ucwords(str_replace('_', ' ', strtolower((string) ($r->status ?? 'present'))));
            $approvalRaw = strtolower((string) ($r->attendance_status ?? 'approved'));
            $approvalNorm = ucfirst($approvalRaw !== '' ? $approvalRaw : 'approved');
            $teamRaw = trim((string) ($r->team_name ?? ''));
            $records[] = [
                'date'      => (string) ($r->work_date ?? $to),
                'employee'  => (string) ($r->employee_name ?? ''),
                'team'      => $teamRaw !== '' ? $teamRaw : '—',
                'checkin'   => !empty($r->login_at) ? date('H:i:s', strtotime((string) $r->login_at)) : '—',
                'checkout'  => !empty($r->logout_at) ? date('H:i:s', strtotime((string) $r->logout_at)) : '—',
                'worked'    => (int) ($r->worked_minutes ?? 0),
                'break'     => (int) ($r->break_minutes ?? 0),
                'late'      => !empty($r->is_late) ? 'Yes' : 'No',
                'early'     => !empty($r->is_early_logout) ? 'Yes' : 'No',
                'geofence'  => $r->geofence_ok === null ? 'N/A' : ($r->geofence_ok ? 'In' : 'Out'),
                'status'    => $statusNorm,
                'approval'  => $approvalNorm,
            ];
        }
        foreach ($notCheckedIn as $nc) {
            $teamRaw = trim((string) ($nc->team_name ?? ''));
            $records[] = [
                'date'      => $to,
                'employee'  => (string) ($nc->employee_name ?? ''),
                'team'      => $teamRaw !== '' ? $teamRaw : '—',
                'checkin'   => '—',
                'checkout'  => '—',
                'worked'    => 0,
                'break'     => 0,
                'late'      => 'No',
                'early'     => 'No',
                'geofence'  => 'N/A',
                'status'    => 'Not Checked In',
                'approval'  => 'Pending',
            ];
        }

        $totalCount = count($records);
        $presentCount = 0;
        $notCheckedCount = 0;
        $lateCount = 0;
        foreach ($records as $rec) {
            if ($rec['status'] === 'Not Checked In') {
                $notCheckedCount++;
            } elseif (in_array($rec['status'], ['Present', 'Wfh', 'Half Day'], true)) {
                $presentCount++;
            }
            if ($rec['late'] === 'Yes') {
                $lateCount++;
            }
        }

        $lastRow = max(5, 4 + $totalCount);

        // Style IDs (must match styles.xml <cellXfs> order)
        // 0: default, 1: banner (#4B2C83), 2: KPI Blue (#5B6CFF), 3: KPI Green (#2E9E5B),
        // 4: KPI Red (#D64545), 5: KPI Orange (#E08A00), 6: Table Header (#1F4E79),
        // 7: Zebra even (#F7F9FC), 8: Zebra odd (#FFFFFF),
        // 9: Green badge (#C6EFCE), 10: Red badge (#FFC7CE), 11: Yellow badge (#FFEB9C), 12: Orange badge (#FFD8A8),
        // 13: Team IT (#DCEBFF), 14: Team Hiring (#FFE4D6), 15: Team Intern (#FFF2CC), 16: Team Mgmt (#F3E1FF), 17: Team DM (#E2F7F3),
        // 18: Zebra even centered, 19: Zebra odd centered
        $sheetRows = [];
        $sheetRows[] = '<row r="1" ht="30" customHeight="1">' . self::strCell('A1', $bannerText, 1) . str_repeat('', 0) . self::emptyRange('B', 'L', 1, 1) . '</row>';
        $sheetRows[] = '<row r="2" ht="24" customHeight="1">'
            . self::formulaCell('A2', '="Total: "&COUNTA(B5:B' . $lastRow . ')', 'Total: ' . $totalCount, 2) . self::emptyRange('B', 'C', 2, 2)
            . self::formulaCell('D2', '="Present: "&(COUNTIF(K5:K' . $lastRow . ',"Present")+COUNTIF(K5:K' . $lastRow . ',"Wfh")+COUNTIF(K5:K' . $lastRow . ',"Half Day"))', 'Present: ' . $presentCount, 3) . self::emptyRange('E', 'F', 2, 3)
            . self::formulaCell('G2', '="Not checked in: "&COUNTIF(K5:K' . $lastRow . ',"Not Checked In")', 'Not checked in: ' . $notCheckedCount, 4) . self::emptyRange('H', 'I', 2, 4)
            . self::formulaCell('J2', '="Late: "&COUNTIF(H5:H' . $lastRow . ',"Yes")', 'Late: ' . $lateCount, 5) . self::emptyRange('K', 'L', 2, 5)
            . '</row>';
        $sheetRows[] = '<row r="3" ht="8" customHeight="1"></row>';

        $headers = ['Date', 'Employee', 'Team', 'Check-in', 'Check-out', 'Worked (min)', 'Break (min)', 'Late', 'Early Logout', 'Geofence', 'Status', 'Approval'];
        $hdrCells = '';
        $cols = range('A', 'L');
        foreach ($headers as $i => $h) {
            $hdrCells .= self::strCell($cols[$i] . '4', $h, 6);
        }
        $sheetRows[] = '<row r="4" ht="22" customHeight="1">' . $hdrCells . '</row>';

        $rowNum = 5;
        foreach ($records as $idx => $rec) {
            $baseStyle = ($idx % 2 === 0) ? 7 : 8;
            $ctrStyle  = ($idx % 2 === 0) ? 18 : 19;

            $teamStyle = self::teamStyle($rec['team'], $baseStyle);
            $lateStyle = ($rec['late'] === 'Yes') ? 12 : $ctrStyle;
            $statusStyle = in_array($rec['status'], ['Not Checked In', 'Absent'], true) ? 10 : (in_array($rec['status'], ['Present', 'Wfh'], true) ? 9 : 11);
            $appStyle = $rec['approval'] === 'Approved' ? 9 : ($rec['approval'] === 'Pending' ? 11 : 10);

            $cells = ''
                . self::strCell('A' . $rowNum, $rec['date'], $ctrStyle)
                . self::strCell('B' . $rowNum, $rec['employee'], $baseStyle)
                . self::strCell('C' . $rowNum, $rec['team'], $teamStyle)
                . self::strCell('D' . $rowNum, $rec['checkin'], $ctrStyle)
                . self::strCell('E' . $rowNum, $rec['checkout'], $ctrStyle)
                . self::numCell('F' . $rowNum, $rec['worked'], $ctrStyle)
                . self::numCell('G' . $rowNum, $rec['break'], $ctrStyle)
                . self::strCell('H' . $rowNum, $rec['late'], $lateStyle)
                . self::strCell('I' . $rowNum, $rec['early'], $ctrStyle)
                . self::strCell('J' . $rowNum, $rec['geofence'], $ctrStyle)
                . self::strCell('K' . $rowNum, $rec['status'], $statusStyle)
                . self::strCell('L' . $rowNum, $rec['approval'], $appStyle);

            $sheetRows[] = '<row r="' . $rowNum . '" ht="20" customHeight="1">' . $cells . '</row>';
            $rowNum++;
        }

        $colWidths = [
            [1, 1, 13], [2, 2, 28], [3, 3, 18], [4, 4, 12], [5, 5, 12], [6, 6, 14],
            [7, 7, 13], [8, 8, 9],  [9, 9, 13], [10, 10, 11], [11, 11, 16], [12, 12, 13],
        ];
        $colsXml = '<cols>';
        foreach ($colWidths as [$min, $max, $w]) {
            $colsXml .= '<col min="' . $min . '" max="' . $max . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
            . '<pane xSplit="2" ySplit="4" topLeftCell="C5" activePane="bottomRight" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . $colsXml
            . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
            . '<autoFilter ref="A4:L' . $lastRow . '"/>'
            . '<mergeCells count="5">'
            . '<mergeCell ref="A1:L1"/><mergeCell ref="A2:C2"/><mergeCell ref="D2:F2"/><mergeCell ref="G2:I2"/><mergeCell ref="J2:L2"/>'
            . '</mergeCells>'
            . '</worksheet>';

        $sheets = [['title' => $sheetTitle, 'xml' => $sheetXml]];
        if ($summary) {
            $sheets[] = ['title' => 'Employee Summary', 'xml' => self::employeeSummarySheet($from, $to, $summary)];
        }
        if ($teamSummary) {
            $sheets[] = ['title' => 'Team Summary', 'xml' => self::teamSummarySheet($from, $to, $teamSummary)];
        }
        return self::package($sheets);
    }

    /** One styled table as a workbook. @param array<string, int> $cellStyles cell text => style id */
    public static function buildTable(string $title, array $headers, array $rows, array $widths, array $cellStyles = [], int $freeze = 1): string {
        return self::package([['title' => 'Report', 'xml' => self::tableSheet($title, $headers, $rows, $widths, -1, $freeze, $cellStyles)]]);
    }

    /** Zip the sheets into an .xlsx package. @param array<int, array{title:string, xml:string}> $sheets */
    private static function package(array $sheets): string {
        $overrides = '';
        $sheetEntries = '';
        $rels = '';
        $sheetFiles = [];
        foreach ($sheets as $i => $sh) {
            $n = $i + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetEntries .= '<sheet name="' . self::esc(mb_substr($sh['title'], 0, 31)) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $sheetFiles['xl/worksheets/sheet' . $n . '.xml'] = $sh['xml'];
        }
        $stylesRel = 'rId' . (count($sheets) + 1);

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . $overrides
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets>' . $sheetEntries . '</sheets>'
                . '</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $rels
                . '<Relationship Id="' . $stylesRel . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => self::stylesXml(),
        ] + $sheetFiles;

        return self::buildZip($files);
    }

    /** Sheet 2: one row per employee - working days, present, leaves, LOP, late, hours. */
    private static function employeeSummarySheet(string $from, string $to, array $summary): string {
        $headers = ['Emp ID', 'Employee', 'Team', 'Working Days', 'Present', 'WFH', 'Half Days', 'Paid Leave', 'Leave Types',
                    'Unpaid Leave', 'Absent', 'LOP Days', 'Unmarked', 'Late', 'Early Logout', 'Missed Logout', 'Avg In', 'Avg Out', 'Worked (h)', 'Attendance %'];
        $rows = [];
        foreach ($summary as $s) {
            $types = [];
            foreach ($s['leave_by_type'] as $type => $days) { $types[] = $type . ': ' . self::days($days); }
            $rows[] = [
                $s['employee_code'] ?: '—', $s['employee_name'], $s['team_name'] ?: '—',
                (float) $s['working_days'], (float) $s['present_days'], (float) $s['wfh_days'], (float) $s['half_days'],
                (float) $s['paid_leave_days'], $types ? implode(', ', $types) : '—', (float) $s['unpaid_leave_days'],
                (float) $s['absent_days'], (float) $s['lop_days'], (float) $s['unmarked_days'], (float) $s['late_count'],
                (float) $s['early_logout_count'], (float) $s['missed_logout_count'], $s['avg_login'] ?? '—', $s['avg_logout'] ?? '—',
                round($s['worked_minutes'] / 60, 1), (float) $s['attendance_percent'],
            ];
        }
        $title = 'Employee Attendance, Leaves & LOP — ' . date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to));
        return self::tableSheet($title, $headers, $rows, [10, 26, 18, 13, 10, 8, 10, 11, 26, 13, 9, 10, 11, 8, 13, 14, 9, 9, 11, 13], 11, 2);
    }

    /** Sheet 3: one row per team. */
    private static function teamSummarySheet(string $from, string $to, array $teams): string {
        $headers = ['Team', 'Members', 'Working Days', 'Present', 'WFH', 'Half Days', 'Paid Leave', 'Unpaid Leave', 'Absent', 'LOP Days', 'Late', 'Early Logout', 'Worked (h)', 'Attendance %'];
        $rows = [];
        foreach ($teams as $t) {
            $rows[] = [
                $t['team_name'], (float) $t['members'], (float) $t['working_days'], (float) $t['present_days'], (float) $t['wfh_days'],
                (float) $t['half_days'], (float) $t['paid_leave_days'], (float) $t['unpaid_leave_days'], (float) $t['absent_days'],
                (float) $t['lop_days'], (float) $t['late_count'], (float) $t['early_logout_count'], round($t['worked_minutes'] / 60, 1),
                (float) $t['attendance_percent'],
            ];
        }
        $title = 'Team Attendance, Leaves & LOP — ' . date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to));
        return self::tableSheet($title, $headers, $rows, [24, 10, 13, 10, 8, 10, 11, 13, 9, 10, 8, 13, 11, 13], 9, 1);
    }

    /**
     * Generic styled table sheet: banner row 1, header row 3, data from row 4, a SUM totals row,
     * the LOP column highlighted red when > 0, frozen header + first $freezeCols columns, autofilter.
     */
    private static function tableSheet(string $title, array $headers, array $rows, array $widths, int $lopColIdx, int $freezeCols, array $cellStyles = []): string {
        $colCount = count($headers);
        $lastCol = self::colName($colCount - 1);
        $xml = [];
        $xml[] = '<row r="1" ht="30" customHeight="1">' . self::strCell('A1', $title, 1) . self::emptyCols(1, $colCount - 1, 1, 1) . '</row>';
        $xml[] = '<row r="2" ht="8" customHeight="1"></row>';
        $hdr = '';
        foreach ($headers as $i => $h) { $hdr .= self::strCell(self::colName($i) . '3', $h, 6); }
        $xml[] = '<row r="3" ht="22" customHeight="1">' . $hdr . '</row>';

        $r = 4;
        foreach ($rows as $idx => $row) {
            $base = ($idx % 2 === 0) ? 7 : 8;
            $ctr = ($idx % 2 === 0) ? 18 : 19;
            $cells = '';
            foreach ($row as $i => $v) {
                $ref = self::colName($i) . $r;
                if (is_float($v) || is_int($v)) {
                    $style = ($i === $lopColIdx && $v > 0) ? 10 : $ctr;
                    $cells .= '<c r="' . $ref . '" s="' . $style . '"><v>' . (0 + $v) . '</v></c>';
                } else {
                    $cells .= self::strCell($ref, (string) $v, $cellStyles[(string) $v] ?? ($i <= $freezeCols ? $base : $ctr));
                }
            }
            $xml[] = '<row r="' . $r . '" ht="20" customHeight="1">' . $cells . '</row>';
            $r++;
        }

        if ($rows) {
            // Totals row with live SUM formulas (not for percentages or text columns).
            $first = 4;
            $last = $r - 1;
            $cells = self::strCell('A' . $r, 'Total', 6);
            foreach ($rows[0] as $i => $v) {
                if ($i === 0) { continue; }
                $col = self::colName($i);
                if ((is_float($v) || is_int($v)) && !str_ends_with($headers[$i], '%')) {
                    $sum = 0;
                    foreach ($rows as $row) { $sum += is_numeric($row[$i]) ? $row[$i] : 0; }
                    $cells .= '<c r="' . $col . $r . '" s="6"><f>SUM(' . $col . $first . ':' . $col . $last . ')</f><v>' . round($sum, 2) . '</v></c>';
                } else {
                    $cells .= '<c r="' . $col . $r . '" s="6"/>';
                }
            }
            $xml[] = '<row r="' . $r . '" ht="22" customHeight="1">' . $cells . '</row>';
        }

        $cols = '<cols>';
        foreach ($widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $cols .= '</cols>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane xSplit="' . $freezeCols . '" ySplit="3" topLeftCell="' . self::colName($freezeCols) . '4" activePane="bottomRight" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . $cols
            . '<sheetData>' . implode('', $xml) . '</sheetData>'
            . '<autoFilter ref="A3:' . $lastCol . max(4, 3 + count($rows)) . '"/>'
            . '<mergeCells count="1"><mergeCell ref="A1:' . $lastCol . '1"/></mergeCells>'
            . '</worksheet>';
    }

    private static function colName(int $idx): string {
        $name = '';
        for ($n = $idx + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + (($n - 1) % 26)) . $name;
        }
        return $name;
    }

    private static function emptyCols(int $startIdx, int $endIdx, int $row, int $style): string {
        $out = '';
        for ($i = $startIdx; $i <= $endIdx; $i++) {
            $out .= '<c r="' . self::colName($i) . $row . '" s="' . $style . '"/>';
        }
        return $out;
    }

    private static function days($v): string {
        return rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    }

    private static function teamStyle(string $team, int $fallback): int {
        $t = strtolower($team);
        if (str_contains($t, 'digital') || str_contains($t, 'marketing')) { return 17; }
        if (str_contains($t, 'hiring') || str_contains($t, 'recruit')) { return 14; }
        if (str_contains($t, 'intern')) { return 15; }
        if (str_contains($t, 'manag')) { return 16; }
        if (preg_match('/\bit\b/', $t)) { return 13; } // whole word "it" only (IT Team), never inside Digital
        return $fallback;
    }

    private static function esc(string $v): string {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function strCell(string $ref, string $val, int $style): string {
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t>' . self::esc($val) . '</t></is></c>';
    }

    private static function numCell(string $ref, int $val, int $style): string {
        return '<c r="' . $ref . '" s="' . $style . '"><v>' . $val . '</v></c>';
    }

    private static function formulaCell(string $ref, string $formula, string $cached, int $style): string {
        return '<c r="' . $ref . '" s="' . $style . '" t="str"><f>' . self::esc(ltrim($formula, '=')) . '</f><v>' . self::esc($cached) . '</v></c>';
    }

    private static function emptyRange(string $startCol, string $endCol, int $row, int $style): string {
        $out = '';
        foreach (range($startCol, $endCol) as $c) {
            $out .= '<c r="' . $c . $row . '" s="' . $style . '"/>';
        }
        return $out;
    }

    private static function stylesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="4">'
            . '<font><sz val="10"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="13"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="19">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF4B2C83"/></patternFill></fill>' // 2: Banner
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF5B6CFF"/></patternFill></fill>' // 3: KPI Blue
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF2E9E5B"/></patternFill></fill>' // 4: KPI Green
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFD64545"/></patternFill></fill>' // 5: KPI Red
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE08A00"/></patternFill></fill>' // 6: KPI Orange
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E79"/></patternFill></fill>' // 7: Header Navy
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF7F9FC"/></patternFill></fill>' // 8: Zebra even
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/></patternFill></fill>' // 9: Zebra odd
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFC6EFCE"/></patternFill></fill>' // 10: Green badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/></patternFill></fill>' // 11: Red badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFEB9C"/></patternFill></fill>' // 12: Yellow badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFD8A8"/></patternFill></fill>' // 13: Orange badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCEBFF"/></patternFill></fill>' // 14: IT Team
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFE4D6"/></patternFill></fill>' // 15: Hiring Team
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/></patternFill></fill>' // 16: Internship
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF3E1FF"/></patternFill></fill>' // 17: Management
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2F7F3"/></patternFill></fill>' // 18: Digital Marketing
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFD9E2EC"/></left>'
            . '<right style="thin"><color rgb="FFD9E2EC"/></right>'
            . '<top style="thin"><color rgb="FFD9E2EC"/></top>'
            . '<bottom style="thin"><color rgb="FFD9E2EC"/></bottom>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="20">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                 // 0 default
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'   // 1 banner
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 2 KPI Blue
            . '<xf numFmtId="0" fontId="2" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 3 KPI Green
            . '<xf numFmtId="0" fontId="2" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 4 KPI Red
            . '<xf numFmtId="0" fontId="2" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 5 KPI Orange
            . '<xf numFmtId="0" fontId="3" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 6 Header
            . '<xf numFmtId="0" fontId="0" fillId="8" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>' // 7 Zebra even
            . '<xf numFmtId="0" fontId="0" fillId="9" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>' // 8 Zebra odd
            . '<xf numFmtId="0" fontId="0" fillId="10" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 9 Green
            . '<xf numFmtId="0" fontId="0" fillId="11" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 10 Red
            . '<xf numFmtId="0" fontId="0" fillId="12" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 11 Yellow
            . '<xf numFmtId="0" fontId="0" fillId="13" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 12 Orange
            . '<xf numFmtId="0" fontId="0" fillId="14" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 13 IT
            . '<xf numFmtId="0" fontId="0" fillId="15" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 14 Hiring
            . '<xf numFmtId="0" fontId="0" fillId="16" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 15 Intern
            . '<xf numFmtId="0" fontId="0" fillId="17" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 16 Mgmt
            . '<xf numFmtId="0" fontId="0" fillId="18" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 17 DM
            . '<xf numFmtId="0" fontId="0" fillId="8" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'  // 18 Zebra even center
            . '<xf numFmtId="0" fontId="0" fillId="9" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'  // 19 Zebra odd center
            . '</cellXfs>'
            . '</styleSheet>';
    }

    /** Pure-PHP PKZIP STORE builder (no ZipArchive extension required). */
    private static function buildZip(array $entries): string {
        $data = '';
        $central = '';
        $offset = 0;
        foreach ($entries as $name => $content) {
            $len = strlen($content);
            $crc = crc32($content);
            $nlen = strlen($name);

            $localHeader = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $len, $len, $nlen, 0) . $name;
            $data .= $localHeader . $content;

            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $len, $len, $nlen, 0, 0, 0, 0, 0, $offset) . $name;
            $offset += strlen($localHeader) + $len;
        }
        $count = count($entries);
        $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $offset, 0);
        return $data . $central . $eocd;
    }
}
