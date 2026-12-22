# DILG Bohol LMS and CTO Change Log

**Last updated:** December 22, 2026

This log documents the work from the initial clone of the original DILG Bohol LMS through the published workflow updates. The initial scope covered Phases 0 and 1 of the supplied improvement plan. Subsequent changes address individual requested fixes and workflows. Production deployment and historical data reconciliation are pending.

## Initial clone and Phase 0 — Test setup

- Created a separate working checkout based on original revision `b65c4d4`.
- Configured PHPUnit to use an isolated in-memory SQLite database. Added or expanded factories for the employee, admin, HR and supervisor roles, leave requests, CTO requests and COC logs.
- Added an end-to-end leave-filing test and captured the initial route inventory in [routes-before.txt](routes-before.txt).

**Why this matters.** Automated regression tests can run independently of real employee balances and the route inventory provides a reference for reviewing security changes.

## Phase 1 — Access control, request integrity and deployment preparation

| Change | Relevance |
| --- | --- |
| Disabled public registration routes and removed registration links. | User creation is controlled by HR. |
| Restricted COC management to authorized roles, validated employee and hours inputs, and made issuance and balance changes transactional. | Prevents unauthorized issuance and inconsistent credit balances. The later HR activity/Admin issuance workflow further refines these permissions. |
| Added leave and CTO ownership policies, model binding and authorization checks. | Employees can only access or act on their own records. Authorized reviewers retain review access. |
| Corrected leave and CTO cancellation refunds, including the CTO duplicate addition. | Refunds go to the request owner and occur once within a transaction. Later changes restrict cancellation to requests awaiting final approval. |
| Fixed supervisor rejection refunds and standardized the rejected status. | Supervisor rejection restores held leave credits once. |
| Made pending leave edits reconcile the old and new leave type, duration and balances within one transaction. | Changing a request cannot leave its previous deduction in place. Requests already reviewed are protected from editing. |
| Initially protected request withdrawal with status and refund checks. | The subsequent request-retention change removed deletion and withdrawal actions entirely. |
| Moved new leave attachments and signatures to private storage and added authorized downloads. Added `php artisan files:make-private` for existing documents. | Protects sensitive files and preserves their recorded paths during deployment. |
| Added the [deployment checklist](DEPLOYMENT_CHECKLIST.md) and recorded the Phase 1 route inventory in [routes-after.txt](routes-after.txt). | Documents production configuration, storage migration, backup and verification steps. |

The Phase 1 route comparison recorded 199 routes before the changes and 197 afterward. Automated tests cover registration, request ownership, COC permissions, balance reconciliation and protected files.

## Local testing and startup

An isolated manual MySQL database was configured on port 3308, using `.env.manual` and fictional demo accounts. The Windows launcher at `scripts/start-manual.cmd` starts the system on port 8001, waits for the database to become ready and uses a single PHP development-server worker. Local setup and testing commands are recorded in [Local Testing](LOCAL_TESTING.md).

**Why this matters.** The separate test environment allows manual testing against MySQL while protecting the original installation and employee records.

## 1. Monthly leave crediting

The monthly credit process records each account's credited month and prevents duplicate postings. It checks hourly for missed eligible months and retries unsuccessful credits independently. Accounts of all roles that existed at the start of a calendar month receive 1.25 vacation and 1.25 sick leave credits.

This addresses the reported possibility that some employees could receive credits while others miss them after an interrupted run. Historical missing credits require HR verification before targeted recovery.

See [Monthly Leave Credit Fix](MONTHLY_LEAVE_CREDIT_FIX.md) for the investigation, recovery commands and implementation details.

## 2. Request deletion removed

- Removed Delete and withdrawal actions from employee, admin and HR leave and CTO request lists, including mobile and desktop views.
- Removed the corresponding request-deletion routes and controller actions. The policies now deny request deletion.
- Requests remain available in the request history under their recorded statuses.

**Why this matters.** Retaining request records protects the approval history and prevents deletion from causing discrepancies between request records and employee balances.

## 3. Cancellation restricted to requests awaiting final approval

| Request status | Cancellation |
| --- | --- |
| Pending or awaiting final approval | Allowed for the owner |
| Final approval recorded | Blocked |
| Rejected | Blocked |
| Cancelled | Blocked |

Employee, admin and HR cancellation routes share the same ownership, status and transactional refund checks. Successful cancellation restores the held leave credits or COC hours once, then marks the request cancelled. Restoring an eligible cancelled request deducts its credits again exactly once. Staff cannot approve or reject a cancelled request from a stale review screen.

**Why this matters.** Approved requests remain reliable official records. A repeated cancellation, inconsistent role-specific handler or stale review action cannot issue an additional refund through these workflows.

## 4. HR-created COC activities and admin issuance

### HR activity creation

The new form, **Create new activity for COC**, contains:

- Activity Name
- Activity Date
- Issuance Details
- Optional attachments

HR creates an activity without changing employee COC balances. HR can view issued logs and their supporting attachments.

### Admin issuance

The **Create New COC Log** form allows the admin to select multiple employees and choose an existing HR-created activity using the **Select an Activity** dropdown. The date, issuance details and attachments come from the selected activity. One entered COC hours amount applies to every selected employee.

The system creates an individual COC log per employee, using the HR-provided activity details. Batch issuance is transactional and a unique employee/activity relationship prevents duplicate issuance. Admin can adjust the hours of an unused log. Existing logs retain their historical data and balances.

Attachments are stored privately and made available through authorized HR/admin download routes. The HR activity list displays up to 10 activities per page, and issued COC logs have independent pagination of 10 per page.

**Why this matters.** Activity preparation and employee credit issuance are assigned to the appropriate roles. Multiple employees can receive consistent credits in a single submission, with less duplicate entry and a traceable connection between the activity and each COC award.

## 5. Notification and request-list badges

- Opening the notification panel automatically marks notifications as read for the signed-in account. The red unread-count badge clears when the read operation succeeds, while the notification messages remain available.
- Admin and HR Pending Requests badges, and the supervisor List of Requests badge, now reflect unseen requests. Opening the applicable list marks its current eligible requests as seen for the reviewing account.
- Newly submitted or updated eligible requests can display a new badge. Each reviewing account and role has its own read history.

**Why this matters.** A badge indicates outstanding unread information and clears when the relevant content is opened. Reading a request does not change the request's workflow status.

## 6. Four-day workweek leave deductions

The employee, admin and HR leave request forms include a required radio selection directly below **Days Applied**.

**Is LGU/Office implementing four-day workweek?**

- **Yes:** 1.25 leave credits per applicable day.
- **No:** 1.00 leave credit per applicable day, selected by default for new requests.

| Actual days applied | No | Yes |
| ---: | ---: | ---: |
| 1 | 1.00 | 1.25 |
| 2 | 2.00 | 2.50 |
| 3 | 3.00 | 3.75 |
| 4 | 4.00 | 5.00 |

The actual days applied remain the duration calculated using the existing working-day and holiday rules. The form displays a separate leave credit deduction based on the selected rate. The server calculates both the duration and the resulting credit deduction from the submitted dates and workweek selection.

The multiplier applies to the existing balance-deducting leave types: vacation leave, sick leave, mandatory/forced leave, wellness leave and special privilege leave. Mandatory leave continues to deduct from both its mandatory and vacation balances. Other leave types that are managed as entitlements retain their existing eligibility rules.

The workweek choice is stored with each leave request. When an authorized owner edits a pending request, the previous deduction is released and the new amount is charged in the same transaction. Cancellation and rejection restore the amount calculated using the saved choice. Restoration reapplies that same amount. Insufficient balances are rejected before the request is committed.

Existing requests default to the standard rate. The special privilege leave balance column and adjustment form now support fractional credits. Leave details and certification reports distinguish the actual duration from the credits charged.

**Why this matters.** Employees following a four-day workweek receive the requested 1.25-credit deduction per day, while the standard deduction remains available to other employees. Storing the choice ensures refunds, edits and certification calculations remain consistent with the original deduction.

## Per-date leave approval by Admin and HR

Multi-day leave requests now display each requested leave date in the Admin verification form above Proceed to HR. All dates default to Approved. Admin can mark individual dates Disapproved and enter an optional reason for each date. HR receives the saved decisions and reasons and can change either before final approval.

Admin and HR use the compact checklist layout. Checked dates are approved, unchecked dates are disapproved, and the optional reason input appears only for an unchecked date. Color-coded statuses and a live approved-date count make the selection easy to verify. Longer applications scroll inside the checklist to keep the review buttons accessible.

The original dates and days applied are retained. New requests store the exact eligible leave dates at filing or pending edit, using the existing holiday and working-day rules. Older pending requests can use individual dates if their recorded duration matches the reconstructed dates. Otherwise, they retain whole-request review so the existing credit calculation is preserved.

Credits are adjusted when Admin forwards the request and again when HR confirms any changes. A disapproved date restores 1 credit, or 1.25 credits for a four-day workweek, for leave types that deduct balances. Reapproving a date deducts that amount again. Mandatory leave adjusts both applicable balances. The review and balance changes occur in one locked database transaction. HR can reject the entire application if all dates are disapproved, and Admin may forward an entirely disapproved recommendation for HR to revise. Cancellation, restoration and rejection use the remaining approved credit amount.

HR may still specify approved days with and without pay. Their total must match the selected approved dates for multi-day reviews. If both fields are blank, the selected dates are counted as with pay. Employee request details and the leave PDF display the dates and decisions, and attendance summaries reflect partial approvals.

**Why this matters.** Reviewers can authorize only the dates that are justified by the application, promptly restore credits for disapproved dates, and make final corrections without duplicating refunds or changing the original filing.

## Approval confirmation

Admin and HR now see a confirmation dialog before forwarding or finally approving leave and CTO requests. For multi-day leave requests the dialog displays how many dates are approved and disapproved. Reviewers can go back to adjust the form before submitting.

**Why this matters.** The additional confirmation reduces accidental approvals and provides a final opportunity to verify the date decisions before applying credit adjustments or changing the request status.

## GitHub publication

The tested project was published on December 20, 2026 to `HmmKez/DILG-LeaveManagementSystem` at commit `af6f88f`. The upload initially used `workflow-updates`, then the repository's default `main` branch was advanced to the same commit on the user's instruction. Previous commit `d1fe729` remains in the destination repository's history.

The publication used sanitized demo seeders and assets. Employee profile photos, real employee seed records, private local databases, credentials and generated dependencies were excluded. The published snapshot passed 89 tests with 812 assertions. The original source repository was kept separate from the destination repository.

## Deployment and verification

| Migration | Purpose |
| --- | --- |
| `2026_12_19_000000_create_monthly_leave_credit_tables.php` | Monthly credit history and automatic starting period. |
| `2026_12_19_010000_create_coc_activities_table.php` | HR activities, attachments and employee COC issuance relationships. |
| `2026_12_19_020000_create_request_list_reads_table.php` | Per-reviewer request-list read records. |
| `2026_12_19_030000_add_four_day_workweek_to_leaves.php` | Workweek selection and decimal special privilege leave balances. |
| `2026_12_19_040000_add_leave_date_decisions.php` | Exact requested dates and per-date review decisions and reasons. |

All migrations have been applied to the isolated local MySQL database. The most recent full automated test suite passed **89 tests with 812 assertions**. The per-date tests verify the review forms, saved reasons, standard and fractional refunds, HR reapproval, insufficient balance, cancellation, restoration, and full rejection. The four-day workweek tests verify the required selection, default value, scaled deductions and refunds, insufficient balances, edits, working-day estimates and all three filing roles. Additional MySQL and rendered JavaScript checks confirmed fractional deduction/refund and the live deduction preview.

Run the full regression suite with:

```powershell
php artisan test
```

Follow the [deployment checklist](DEPLOYMENT_CHECKLIST.md) before rolling out the changes to production. For local manual testing, see [Local Testing](LOCAL_TESTING.md). The broader ledger implementation and other remaining improvement-plan phases are on hold.
