# Attendance & Leave Upgrade: Audit and Implementation Plan

Written before implementation, from the code at `bf25d6a`. Covers deliverables 1 (audit), 2 (missing features) and 3 (database plan).

## 1. What exists today

| Area | Where | State |
|---|---|---|
| Check-in / out, breaks, selfie, GPS, geofence | `Attendance` model, `AttendanceController` | Working. One row per user per day. |
| Attendance report, Excel export, LOP rules | `AttendanceReportService`, `AttendanceExcelService` | Working, unit-tested. Payroll uses the same LOP function. |
| Auto-absent | `Attendance::autoMarkAbsentRange` | Runs when a report or payroll run opens. The cron file exists but is not in `bin/scheduler.php`. |
| Leave apply, manager then HR approval, balances | `Leave`, `LeavesController` | Working. |
| Leave ledger | `employee_leave_balances`, `employee_leave_transactions` | Working. A second legacy table, `leave_balances`, is still written. |
| Holidays | `holidays` | Table only, no management screen. |
| Payroll LOP | `PayrollController::recalculateRunForMonth` | Uses `max(manual LOP, attendance LOP)`. `overtime_hours`, `late_marks` and `leave_days` are always stored as 0. |
| Notifications, audit log | `notifications`, `activity_logs` | Working, reusable. |
| Teams, departments, managers | `employees.team_id`, `.department`, `.reporting_manager_id`, `teams` | Working, reusable. |

## 2. Defects found that affect this work

1. **Shift and leave-type settings do nothing.** Settings lets an admin edit shift templates, roster mode, week-off days, alternate Saturdays and leave types. No code reads them. Week-offs are saved to `attendance.week_off_days`, but the calculation reads `attendance.weekly_off`.
2. **Leave is hard-coded to 2026.** Holds, approvals and adjustments all write to `leave_year = 2026`, so they go wrong from 1 January 2027.
3. **Permission checks are bypassed.** `PermissionService::can()` returns true for *every* action on `attendance`, `leave`, `payroll` and others for every operational role. New features therefore use new permission modules that are checked properly.
4. **Managers see everyone in the attendance report.** The required matrix says Team.
5. **Night shifts cannot check out.** After midnight, "today" has no row.
6. **Fresh installs stop at migration 0104**, because `tasks.team_id` is never created. Existing databases are not affected.
7. **Leave day counts always assume Saturday and Sunday off**, whatever the week-off setting says.

## 3. Gap checklist

| # | Feature | Exists | To build | DB | Depends on |
|---|---|---|---|---|---|
| 1 | Attendance Muster | Report only | Grid, filters, edit, history, Excel | `attendance` columns, `attendance_corrections` | 2, 3 |
| 2 | Attendance Calendar | Leave calendar only | Month / week / day, employee and team views | `employee_week_offs`, `attendance_day_overrides` | 3 |
| 3 | Shift Roster | Unused settings | Shift master, assignment, rotation, history | `shifts`, `shift_assignments` | none |
| 4 | Late login | Flag on row | Tiers, deduction, leave or LOP | `attendance_deductions` | 3, 8 |
| 5 | Early logout | Flag on row | Requests, monthly allowance, deduction | `attendance_requests` | 3, 8 |
| 6 | Working hours, OT | Net minutes | Elapsed / break / net basis, OT, reports, approval | `attendance` columns | 3 |
| 7 | Regularization | None | Employee, manager, HR workflow | `attendance_requests`, `attendance_request_events` | 4, 5 |
| 8 | Leave setup | Hard-coded types | Type master, credit engine, carry-forward, expiry, encashment | `leave_types`, ledger enum + `period_key` | none |
| 9 | RBAC | Bypassed | New modules with team / all scope | `permissions` rows | none |
| 10 | Dashboard | Report tiles | 10 metrics, 7 filters, Excel / CSV / PDF | none | 1 to 6 |
| 11 | Notifications | Infrastructure | 10 event types | none | all |
| 12 | Payroll | LOP hook | Deduction LOP, OT hours, late marks, lock guard | none | 4 to 6 |

## 4. Business rules decided

**Deductions are cumulative targets, not increments.** With tiers `2 → 0.5` and `4 → 1.0`, the month's *total* is 0 for one late, 0.5 for two or three, and 1.0 for four or more. There is one row per employee, month and rule, recalculated from scratch each time. Running it twice, or in a different order, cannot charge twice.

| Lates in month | 0 | 1 | 2 | 3 | 4 | 5+ |
|---|---|---|---|---|---|---|
| Total deduction (days) | 0 | 0 | 0.5 | 0.5 | 1.0 | 1.0 |

- **Deductions start switched off.** HR sets an "effective from" month on the policy page. Until then lates are counted but nothing is charged, so deploying changes nobody's pay.
- **Source of the deduction:** available leave in the configured order, then LOP.
- **Early logout:** one per month, up to 120 minutes. Anything beyond that is charged at the configured rate unless approved.
- **Overtime:** time beyond the shift maximum. Default basis is elapsed time including breaks, which matches the examples in the brief. "Net of breaks" is selectable.
- **Current behaviour is kept as the default.** The seeded shift copies today's settings (for example 09:30 to 18:30, 15 minutes grace), not the 9 to 6 example. Existing leave quotas stay as up-front annual allocations until HR changes the credit method.
- **Locked payroll months cannot be edited.** Once a run is approved, locked or released, attendance changes for that month are refused.

## 5. Database plan (migration 0109, additive only)

- **New tables:** `shifts`, `shift_assignments`, `employee_week_offs`, `attendance_day_overrides`, `attendance_corrections`, `attendance_requests`, `attendance_request_events`, `attendance_deductions`, `leave_types`.
- **Extended:** `attendance` (shift snapshot, late / early / elapsed / OT minutes, waivers, leave type, extra status values) and `employee_leave_transactions` (extra types, `period_key` for run-once credits).
- **Reused as they are:** `holidays`, `employee_leave_balances`, `breaks`, `notifications`, `activity_logs`, `payroll_details`.
- Nothing is dropped and no historical attendance row is rewritten.
- `shift_assignments` and `employee_week_offs` are append-only: the newest row covering a date wins, so the table is its own history.
