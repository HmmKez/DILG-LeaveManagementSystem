# Monthly Leave Credit Fix

**Date implemented:** December 19, 2026

**Status:** Implemented and tested locally. Production deployment is pending.

## 1. Reported issue

An employee reported that expected monthly leave credits were missing while other employees received theirs.

The previous implementation attempted to add 1.25 days of vacation leave and 1.25 days of sick leave to every user at midnight on the first day of each month. Investigation reproduced both partial crediting following an interrupted run and duplicate crediting following a rerun. The exact cause of the reported production incident still requires verification against the deployed server's logs and the employee's leave records.

## 2. Problems and changes

| Previous behavior | Change | Why it matters |
| --- | --- | --- |
| Each user's balance was saved independently without a credit record. An interruption could leave some accounts credited and others uncredited. | Each account's two balance increases and monthly record are written in one database transaction. | A failed credit rolls back in full. Other accounts can continue processing. |
| Rerunning the command added the same monthly amount again. | A unique database constraint prevents multiple credit records for the same account and month. The command checks the existing record under a row lock. | Manual retries and overlapping runs cannot grant the same monthly credit twice through the new command. |
| The scheduler ran only once a month. | The scheduler checks for outstanding credits every hour and processes missing eligible months from its configured starting period. | The next available run can recover a missed execution or retry an unsuccessful credit. |
| The system lacked an individual monthly credit history. | The `monthly_leave_credits` table records the account, credit month, vacation days, sick days, and posting timestamp. | HR can inspect the credits recorded for an employee and reconcile balances against leave records. |
| The success log incorrectly stated 1.5 days. | Output and logs use 1.25 vacation days and 1.25 sick days per credit, with counts of credited and failed accounts. Failures identify the account and month. | System operators can diagnose incomplete runs and interpret the credited amounts accurately. |

## 3. Confirmed eligibility rule

Each account present at the start of a calendar month qualifies for:

- 1.25 days of vacation leave.
- 1.25 days of sick leave.

This applies to employee, administrator, HR, and supervisor accounts. An account created later in the month first qualifies at the start of the following month. Accounts with a missing legacy creation timestamp are also eligible.

The account creation date is the existing system's available eligibility reference. The system currently has no employment-status or hire-date field.

## 4. Implementation details

| File | Responsibility |
| --- | --- |
| `app/Console/Commands/UpdateLeaveBalance.php` | Monthly credit processing, catch-up, individual recovery, transactions, duplicate protection, and run reporting. |
| `bootstrap/app.php` | Registers the hourly credit check and prevents overlapping scheduled runs. |
| `database/migrations/2026_12_19_000000_create_monthly_leave_credit_tables.php` | Creates monthly credit history and stores the automatic credit starting period. |
| `tests/Feature/MonthlyLeaveCreditTest.php` | Regression coverage for eligibility, duplicate prevention, catch-up, rollback, retry, and targeted recovery. |
| `docs/DEPLOYMENT_CHECKLIST.md` | Production rollout and reconciliation instructions. |

## 5. Deployment and historical reconciliation

Existing installations begin automatic credit processing from the calendar month following migration. This avoids automatically adding credits that may already have been issued by the previous command. On an empty installation, the automatic starting period is the current month.

During deployment, stop the old scheduler, back up the database, deploy the updated code, and run:

```bash
php artisan migrate --force
php artisan schedule:list
```

Resume the server scheduler that invokes `php artisan schedule:run` every minute. The monthly credit check is now scheduled hourly.

To manually retry outstanding automatic credits, run:

```bash
php artisan leave:update-balance
```

For a pre-rollout missing credit, HR must first verify that both leave credits for that account and month are outstanding. For example, to post confirmed missing December 2026 credits for account ID 123, run:

```bash
php artisan leave:update-balance --period=2026-12 --user=123
```

Use the actual account ID and missing month. The new history prevents duplicate postings of the same recovered credit. Credits from before the migration require independent reconciliation because the previous implementation recorded no individual monthly credit history.

Inspect the recorded monthly credits for an account using a read-only database query:

```sql
SELECT user_id, period, vacation_days, sick_days, created_at
FROM monthly_leave_credits
WHERE user_id = 123
ORDER BY period;
```

## 6. Testing and verification

The implementation passed 45 automated tests with 162 assertions. The five monthly credit regression tests cover:

- All existing account roles receiving the correct credit exactly once.
- Recovery of multiple missing months while respecting account creation dates.
- Rollback of a simulated failure and continued processing of other accounts.
- Safe retries and targeted recovery for verified pre-rollout credits.
- Rejection of invalid and future recovery requests.

The isolated local MySQL database was also migrated successfully. An additional MySQL verification confirmed exact decimal balances and a single credit record after two executions. The verification transaction was rolled back to preserve the demo balances.

Run the monthly credit tests independently with:

```powershell
php artisan test --filter=MonthlyLeaveCreditTest
```

Run the full regression suite with:

```powershell
php artisan test
```

This standalone fix addresses the reported monthly credit issue from Phase 2.6. Broader leave ledger implementation, employment eligibility modeling, and the remaining improvement phases are on hold.

For subsequent workflow changes and their verification results, see the [project change log](CHANGE_LOG.md).
