# Attendance & Leave Management: test report

Run on 22 December 2026 against a disposable MySQL 8 database, never against live or local data.

| Check | Result |
|---|---|
| End-to-end workflow and roles (`bin/test_attendance_e2e.php`) | 155 passed, 0 failed |
| Rules, offline (`bin/test_attendance_management.php`) | 59 passed, 0 failed |
| All 26 suites in the master runner's list, each run separately | 0 failed |
| Migration 0109: apply, roll back, apply again, run twice | OK |
| Existing rows compared before and after 0109 (112 rows of users, attendance, balances, ledger, holidays, settings) | 0 changed |
| Old pages while 0109 has not run | Work; new pages stay closed and unlinked |
| Browser: HR pages, light theme; five pages in dark theme; muster and calendar at 375 px | Checked by eye |

## Scenarios

Each requested scenario is a named check in `bin/test_attendance_e2e.php`.

| Scenario | Section |
|---|---|
| Fixed shift; changed shift shows in the calendar; rotation; history | 1 |
| HR changes a week-off or holiday and the muster shows it | 2 |
| 9, 11 and 12 hours; overtime | 3 (under 9 hours: offline suite) |
| 1st to 4th late login; no double deduction | 4 |
| Submit, manager approves, HR approves, HR rejects | 5 |
| Early logout, allowance exceeded, no balance becomes loss of pay | 6 |
| Automatic and manual credit, carry forward, expiry | 7 |
| Corrections reach leave balance and payroll; approved payroll is read-only | 8 |
| Check-in, check-out, notifications | 9 |
| Every new page and write action by role, including refusals | 10 |

## Not tested

- A copy of production data, or a large number of employees.
- The new pages while signed in as a manager or employee in a browser (their access and page errors were checked over HTTP).
- Uploading a supporting document, and opening exported Excel/PDF files in Office or a PDF reader (their structure was checked).

## Run it again

The end-to-end test creates users and attendance. It refuses to run unless you name the database:

    ATTENDANCE_E2E_DB=<disposable database> BASE_URL=http://127.0.0.1:8099 php bin/test_attendance_e2e.php
