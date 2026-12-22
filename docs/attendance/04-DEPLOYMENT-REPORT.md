# Attendance & Leave Management: deployment

Status: built and tested; not committed, not deployed.

1. Back up the database.
2. Deploy the code, then run `php bin/raptor migrate:status` and `php bin/raptor migrate:run`. Until 0109 has run, the new pages stay hidden and the old ones work.
3. Check that `bin/scheduler.php` runs on the server. It starts `cron_attendance_daily.php` at 01:10.
4. In **Shift Roster > Shifts**, check the default shift. It is copied from the current settings (9:30–18:30 on a new install), not the 9:00–18:00 example.
5. In **Leave Setup**, check entitlements and codes.
6. In **Attendance > Policy**, choose the first month with deductions. **Nothing is deducted until HR does this.**

## What changes for people straight away

- The nightly job marks past working days with no login or leave as absent, for the last 7 days. Before, this happened only when payroll was generated.
- Managers see only their own team in the attendance report and leave balances.
- Payslip records show real leave days, overtime hours and late marks. Overtime hours are recorded but no overtime pay is added, because no rate is defined.

## Choices to know about

- Late deductions are totals: 2 or 3 late logins = half a day, 4 or more = one day in the month.
- Each early logout beyond the allowance, or longer than 2 hours, costs half a day. Approved ones cost nothing but use the allowance.
- Deductions use casual leave, then earned leave, then loss of pay.
- Months with approved, locked or released payroll never change. After changes to a generated month, generate it again.
- Nobody can correct or approve their own record. Manager approval is never final.
- Carry forward is a button for HR at year end, not automatic.

## Rolling back

Run the matching script in `migrations/rollbacks/` and redeploy the previous code. This deletes shifts assigned, requests and corrections recorded since the upgrade, so back up first.

When committing, add the rollback script with `git add -f`: `.gitignore` excludes `*.sql`.
