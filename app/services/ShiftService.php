<?php
/**
 * ShiftService — pure rules for shifts, late login, early logout, overtime and deductions.
 * No database access, so every rule here can be unit-tested directly.
 */
class ShiftService {

    public const DEFAULT_POLICY = [
        'effective_from'     => '',      // YYYY-MM; empty = count only, deduct nothing
        'late_tiers'         => [['count' => 2, 'days' => 0.5], ['count' => 4, 'days' => 1.0]],
        'early_allowed'      => 1,       // free early logouts per month
        'early_max_minutes'  => 120,     // longest free early logout
        'early_excess_days'  => 0.5,     // charged for each one beyond the allowance
        'deduct_order'       => ['Casual Leave', 'Earned Leave'],
        'ot_basis'           => 'elapsed', // 'elapsed' includes breaks, 'net' excludes them
        'ot_approval'        => 0,
        'short_hours_action' => 'none',  // 'none' or 'half_day'
    ];

    /** Merge stored policy JSON over the defaults and force every value into a valid range. */
    public static function normalizePolicy($raw): array {
        $p = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
        $out = array_merge(self::DEFAULT_POLICY, array_intersect_key($p, self::DEFAULT_POLICY));
        $out['effective_from'] = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $out['effective_from']) ? $out['effective_from'] : '';
        $tiers = [];
        foreach ((array) $out['late_tiers'] as $t) {
            $count = (int) ($t['count'] ?? 0);
            $days = round((float) ($t['days'] ?? 0) * 2) / 2;
            if ($count > 0 && $days > 0 && $days <= 31) { $tiers[$count] = ['count' => $count, 'days' => $days]; }
        }
        ksort($tiers);
        $out['late_tiers'] = array_values($tiers);
        $out['early_allowed'] = max(0, (int) $out['early_allowed']);
        $out['early_max_minutes'] = max(0, (int) $out['early_max_minutes']);
        $out['early_excess_days'] = min(1.0, max(0.0, round((float) $out['early_excess_days'] * 2) / 2));
        $out['deduct_order'] = array_values(array_unique(array_filter(array_map('strval', (array) $out['deduct_order']))));
        $out['ot_basis'] = $out['ot_basis'] === 'net' ? 'net' : 'elapsed';
        $out['ot_approval'] = empty($out['ot_approval']) ? 0 : 1;
        $out['short_hours_action'] = $out['short_hours_action'] === 'half_day' ? 'half_day' : 'none';
        return $out;
    }

    /** Start and end timestamps of a shift on a work date. An end at or before the start is next day. */
    public static function window(array $shift, string $workDate): array {
        $start = strtotime($workDate . ' ' . substr($shift['shift_start'], 0, 5) . ':00');
        $end = strtotime($workDate . ' ' . substr($shift['shift_end'], 0, 5) . ':00');
        if ($end <= $start) {
            $end = strtotime('+1 day', $end);
        }
        return [$start, $end];
    }

    public static function isOvernight(array $shift): bool {
        return substr($shift['shift_end'], 0, 5) <= substr($shift['shift_start'], 0, 5);
    }

    /**
     * Evaluate one day. Working on a week off or holiday is never late or early.
     * @return array{is_late:bool,late_minutes:int,is_early:bool,early_minutes:int,elapsed_minutes:int,
     *               net_minutes:int,overtime_minutes:int,short_minutes:int,status:?string}
     */
    public static function evaluateDay(array $shift, string $workDate, ?string $in, ?string $out, int $breakMinutes = 0, array $policy = self::DEFAULT_POLICY, bool $isOffDay = false): array {
        $r = ['is_late' => false, 'late_minutes' => 0, 'is_early' => false, 'early_minutes' => 0, 'elapsed_minutes' => 0,
              'net_minutes' => 0, 'overtime_minutes' => 0, 'short_minutes' => 0, 'status' => null];
        if (!$in) {
            return $r;
        }
        [$start, $end] = self::window($shift, $workDate);
        $inTs = strtotime($in);
        if (!$isOffDay && $inTs > $start + (int) $shift['grace_minutes'] * 60) {
            $r['is_late'] = true;
            $r['late_minutes'] = (int) ceil(($inTs - $start) / 60);
        }
        $r['status'] = 'present';
        if (!$out) {
            return $r;
        }
        $outTs = max($inTs, strtotime($out));
        if (!$isOffDay && $outTs < $end) {
            $r['is_early'] = true;
            $r['early_minutes'] = (int) ceil(($end - $outTs) / 60);
        }
        $r['elapsed_minutes'] = (int) round(($outTs - $inTs) / 60);
        $r['net_minutes'] = max(0, $r['elapsed_minutes'] - max(0, $breakMinutes));
        $basis = ($policy['ot_basis'] ?? 'elapsed') === 'net' ? $r['net_minutes'] : $r['elapsed_minutes'];
        $r['overtime_minutes'] = max(0, $basis - (int) $shift['max_work_minutes']);
        $r['short_minutes'] = max(0, (int) $shift['min_work_minutes'] - $r['elapsed_minutes']);
        if ($r['net_minutes'] < (int) ($shift['halfday_minutes'] ?? 240)
            || ($r['short_minutes'] > 0 && ($policy['short_hours_action'] ?? 'none') === 'half_day' && !$isOffDay)) {
            $r['status'] = 'half_day';
        }
        return $r;
    }

    /**
     * Total deduction for a month's late count: the highest tier reached, NOT the sum of tiers.
     * With 2 => 0.5 and 4 => 1.0, four lates cost 1.0 day in total, never 1.5.
     */
    public static function lateDeduction(int $count, array $tiers): float {
        $days = 0.0;
        foreach ($tiers as $t) {
            if ($count >= (int) $t['count']) {
                $days = max($days, (float) $t['days']);
            }
        }
        return $days;
    }

    /**
     * Total deduction for a month's early logouts. Each one that fits within the length limit uses
     * the monthly allowance in date order; approved ones use it too but are never charged.
     * @param array<int, array{minutes:int, approved:bool}> $events in date order
     */
    public static function earlyDeduction(array $events, array $policy): float {
        $used = 0;
        $days = 0.0;
        foreach ($events as $e) {
            $free = $used < (int) $policy['early_allowed'] && $e['minutes'] <= (int) $policy['early_max_minutes'];
            if ($free || $e['approved']) {
                $used++;
                continue;
            }
            $days += (float) $policy['early_excess_days'];
        }
        return $days;
    }

    /**
     * Split a deduction across available leave in order; whatever is left is loss of pay.
     * @param array<string, float> $available leave type => days
     * @return array{leave: array<string, float>, lop: float}
     */
    public static function allocate(float $days, array $available, array $order): array {
        $leave = [];
        foreach ($order as $type) {
            // Only whole half-days are taken, so fractional monthly credits never leave odd remainders.
            $take = min($days, floor(max(0.0, (float) ($available[$type] ?? 0)) * 2) / 2);
            if ($take > 0) {
                $leave[$type] = $take;
                $days = round($days - $take, 2);
            }
        }
        return ['leave' => $leave, 'lop' => max(0.0, $days)];
    }
}
