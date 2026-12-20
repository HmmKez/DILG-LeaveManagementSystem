# Deployment checklist

- Confirm the checkout matches the currently deployed DILG Bohol revision before rollout.
- Back up the database and uploaded files, and verify a restore is possible.
- Configure production with APP_ENV=production and APP_DEBUG=false.
- Configure real SMTP credentials and verify outbound mail. Keep credentials outside version control.
- Configure HTTPS, the application URL, and secure session cookies.
- Use Supervisor or an equivalent process manager to keep php artisan queue:work running.
- Configure cron to run php artisan schedule:run every minute.
- Deploy the changes during a maintenance window. Run php artisan migrate --force if needed.
- Run php artisan files:make-private on the server after backup. It moves existing signatures and leave attachments while preserving disk-relative database paths. Verify the old public folders no longer serve private documents.
- Clear and rebuild application caches as appropriate. Restart queue workers.
- Verify employee and HR access, submission, cancellation, withdrawal, PDFs, and attachment downloads.
- Keep regular database and file backups off the application server.

## Phase 0 and 1 route review

The baseline contains 199 routes and the updated list contains 197. Both public registration routes and the generic local storage serving route were removed. The private file route was added. Six COC routes now require HR/admin. Seven employee leave routes and two CTO routes use named model binding parameters while preserving their URL structure.

The automated suite uses in-memory SQLite. Before rollout, confirm the deployed revision and validate against the production database engine. Existing leave types that are checked against an entitlement but do not deduct on filing keep that legacy behavior pending the balance reconciliation work in Phase 2.

## Monthly leave credits

The monthly credit fix records 1.25 vacation days and 1.25 sick days per account and calendar month. All account roles qualify if their account existed at the start of that month. Accounts with a missing legacy creation timestamp are also eligible.

- Stop the old scheduler during deployment, back up the database, deploy the updated code, and run `php artisan migrate --force`.
- On an existing installation, the first automatic credit period is the next calendar month. Earlier payments are unknown to the new history and require HR reconciliation. A fresh, empty installation starts from the current calendar month.
- Resume the scheduler that invokes `php artisan schedule:run` every minute. Check `php artisan schedule:list` for the hourly `leave:update-balance` job. The command catches up missing eligible months starting from the configured automatic period and skips recorded credits.
- `php artisan leave:update-balance` can be run manually to retry automatic credits. A database error for one account rolls back that credit and is logged with its account ID and period. Other accounts can still be processed.
- HR should compare the affected account's leave card and existing balances before recovering a pre-rollout credit. For example, if account ID 123 is confirmed missing both December 2026 credits, run `php artisan leave:update-balance --period=2026-12 --user=123`. The command credits only that account and period, and subsequent runs skip the recorded credit. Account creation time is an automatic eligibility criterion. A targeted recovery is an explicit verified adjustment.

To inspect recorded credits, use this read-only query in the database console, replacing the example account ID as needed.

```sql
SELECT user_id, period, vacation_days, sick_days, created_at
FROM monthly_leave_credits
WHERE user_id = 123
ORDER BY period;
```

The `period` is the first day of the credit month and `created_at` is when the balance actually changed. A missing historical record from before the automatic start period does not establish that the credit was unpaid. HR must verify any historical correction before executing it.

## HR activity creation and admin COC issuance

- Deploy the new migration with `php artisan migrate --force` to create `coc_activities` and link new employee COC logs to activities.
- HR creates the activity name, date, issuance details and optional attachments. Creating an activity does not change employee COC balances.
- Admin selects employees and an HR-created activity, then enters one amount of COC hours per selected employee. The entire batch is committed together and the system prevents a second issuance for the same employee and activity.
- Existing COC logs retain their original details and balances. They have no linked HR activity unless created through the new workflow. Admin can still manage unused logs, and HR has read-only access to issued logs.
- Attachments are stored under the private `local` disk and downloaded through the authenticated HR/admin route. Include private activity attachments in file backups.
- Verify the HR form and admin batch issuance in a test environment before using production employee accounts.

## Request-list badges

Run `php artisan migrate --force` to create `request_list_reads`. Request-list badges now count unseen requests separately for each reviewing account and role. Opening Pending Requests (admin/HR) or List of Requests (supervisor) records the current requests as seen. Newly submitted or updated eligible requests can show a new badge. This records visibility without changing any approval status.

## Four-day workweek leave credit deduction

Run `php artisan migrate --force` to add the required workweek selection to leave records and support fractional special privilege leave balances. Existing requests default to the standard deduction rule. New requests retain their actual days applied and record the selected workweek option. The Yes selection charges 1.25 credits per applicable leave day, and No charges 1 credit per applicable day. Vacation, sick, mandatory, wellness, and special privilege balances use the selected rate for deductions and refunds. Existing entitlement-only leave types retain their eligibility calculation.

Rebuild the front-end assets and verify the leave request and pending edit forms, including the live working-day estimate. Test cancellation, rejection and restoration using a fractional credit amount before production rollout. Keep the database backup when deploying the decimal balance migration because reverting to an integer special privilege balance could lose fractional credits.

## Per-date leave review

Run `php artisan migrate --force` to add the requested dates and per-date review decisions to leave records. Test a multi-day request in which Admin disapproves a date, HR changes the decision, and balances are reconciled at both stages. Include the four-day workweek multiplier. Confirm the original application dates remain visible and partial approvals are shown in the employee details.

See [Change Log](CHANGE_LOG.md) for the implemented workflow changes, their relevance, and verification results.
