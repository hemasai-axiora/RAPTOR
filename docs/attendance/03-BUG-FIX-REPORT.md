# Attendance & Leave Management: bugs fixed

## Already in the application

| Problem | Effect | Fix |
|---|---|---|
| Leave year fixed at 2026 | From January, leave would still be charged to 2026 | Uses the year the leave starts in |
| Half day over several dates cost 0.5 day | Under-charged leave | A half day must be one date |
| Encashment could add days | Wrong balances | Encashment always reduces |
| Managers saw everyone's attendance report and balances | Privacy | Limited to their team |
| Week-off chosen in Settings was never used | Wrong working days | Settings, roster, reports and payroll share one value |
| Payroll leave days, overtime hours and late marks were always 0 | Wrong payslip details | Filled from attendance |
| Payroll generation crashed for an employee with a salary but no salary structure | The whole run stopped | `PayrollController` calls the method correctly |
| Leave ledger tables missing on a fresh install (migration 0033 is never run) | Balances failed | 0109 creates them if missing |
| Text collation mismatch when reading approved leave | Query could fail on some databases | Collation stated in the query |

## Found while testing the new pages

HR could not see the shift and week-off options in the day dialog; the calendar title showed the wrong text; filters overlapped; status chips overflowed on phones. All fixed, and the first is now covered by a test.

## Not fixed

- **Payroll write actions are open to every employee.** Confirmed on a test database: an employee added an arrear to their own pay. Needs its own change.
- A completely fresh install stops at migration 0104 (`tasks.team_id` is missing). Existing databases may already have the column; fix this before setting up a new one.
