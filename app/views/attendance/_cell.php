<?php
// Helpers shared by the muster and calendar: the status chip and the data the day dialog needs.
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$fmtMin = fn($m) => intdiv((int) $m, 60) . 'h ' . str_pad((string) ((int) $m % 60), 2, '0', STR_PAD_LEFT) . 'm';
$fmtDays = fn($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
$leaveSet = array_flip(array_values($leave_codes));
$chip = function (array $c) use ($h, $leaveSet) {
    if ($c['code'] === '') { return '<span class="attm-code" title="' . $h($c['label']) . '">·</span>'; }
    $class = $c['code'] !== 'LOP' && (isset($leaveSet[$c['code']]) || $c['code'] === 'L') ? 'is-leave' : 'is-' . $c['code'];
    $notes = array_filter([$c['label'], $c['late'] ? 'late' : '', $c['early'] ? 'early logout' : '']);
    return '<span class="attm-code ' . $h($class) . ($c['late'] ? ' is-late' : '') . ($c['early'] ? ' is-early' : '') . '" title="' . $h(implode(', ', $notes)) . '">' . $h($c['code']) . '</span>';
};
$covers = fn(?array $scope, int $uid) => $uid !== (int) $_SESSION['user_id'] && ($scope === null || in_array($uid, $scope, true));
// null means everyone, so ?? cannot be used here. The muster page has neither scope.
$scopes = get_defined_vars();
$canShift = array_key_exists('shift_scope', $scopes) ? $scopes['shift_scope'] : [];
$canWeekOff = array_key_exists('weekoff_scope', $scopes) ? $scopes['weekoff_scope'] : [];
unset($scopes);
$dayData = function (object $u, string $d, array $c) use ($h, $fmtMin, $covers, $correct_scope, $canShift, $canWeekOff, $locked) {
    $uid = (int) $u->user_id;
    $r = $c['row'];
    $flags = array_filter([
        $r && $r->is_late ? 'Late by ' . (int) $r->late_minutes . ' min' . ($r->late_waived ? ' (regularized)' : '') : '',
        $r && $r->is_early_logout ? 'Left ' . (int) $r->early_minutes . ' min early' . ($r->early_waived ? ' (approved)' : '') : '',
        $c['ot'] > 0 ? 'Overtime ' . $fmtMin($c['ot']) . ' (' . $r->ot_status . ')' : '',
        $c['manual'] ? 'Set by HR' : '',
    ]);
    // Payroll-locked months are read-only; managers may only change shifts from today on.
    $can = $locked ? [] : array_keys(array_filter([
        'correct' => $covers($correct_scope, $uid),
        'shift' => $covers($canShift, $uid) && ($canShift === null || $d >= date('Y-m-d')),
        'weekoff' => $covers($canWeekOff, $uid),
    ]));
    $data = ['user' => $uid, 'name' => $u->employee_name, 'date' => $d, 'date-label' => date('D, d M Y', strtotime($d)), 'code' => $c['code'], 'label' => $c['label'],
             'shift' => $c['shift'] . ' ' . $c['shift_time'], 'shift-id' => $c['shift_id'], 'login' => $r && $r->login_at ? date('H:i', strtotime($r->login_at)) : '',
             'logout' => $r && $r->logout_at ? date('H:i', strtotime($r->logout_at)) : '', 'hours' => $r && $r->logout_at ? $fmtMin($r->worked_minutes) . ' worked, ' . $fmtMin($r->break_minutes) . ' break' : '',
             'flags' => implode(', ', $flags), 'can' => implode(' ', $can)];
    $out = 'data-attm-day';
    foreach ($data as $k => $v) { $out .= ' data-' . $k . '="' . $h($v) . '"'; }
    return $out;
};
