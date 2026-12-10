# DILG Bohol LMS — Summary of changes

This is the running changelog for the [improvement plan](IMPROVEMENT_PLAN.md), updated December 9, 2026.

- The local work is in the working tree of `improvements/phase-1-lockdown`, based on commit `b65c4d4`.
- The current full suite passed on SQLite with 140 tests and 555 assertions. The preceding Table III release passed on isolated MySQL 8.4 with 135 tests and 525 assertions.
- The production revision and rollout status still need confirmation.

| Phase | Status | Date |
|---|---|---|
| 0 — Set up | Done | 2026-12-01 |
| 1 — Lock down | Done | 2026-12-01 |
| 2 — Correct balances | Complete locally | 2026-12-09 |
| 3 — Fit the office | Not started (needs divisions, approvers, OIC rules) | |
| 4 — Extend | Not started | |

---

## Phase 0 — Set up

### 0.1 Test setup
- `phpunit.xml`: tests use an in-memory SQLite database, a test-only app key, and the `null`
  broadcaster.
- `.env.testing` (new): minimal test settings, no secrets.
- `tests/TestCase.php`: turns off Vite (front-end assets aren't built in tests) and adds the
  MySQL functions the app uses in raw SQL (`MONTH`, `DAY`, `YEAR`, `GREATEST`, `DATEDIFF`,
  `SUBSTRING_INDEX`) to SQLite.
- Migration `2025_12_18_022717_add_rejected_to_admin_status_in_overtime_requests.php`: the
  MySQL-only `ALTER ... MODIFY ENUM` now runs only on MySQL; SQLite gets an equivalent change.
  No effect on the production database (the migration has already run there).
- Factories: `UserFactory` (now fills required columns; states `withBalances`, `admin`, `hr`,
  `supervisor`), new `LeaveFactory`, `CocLogFactory`, and a filled-in `OvertimeRequestFactory`.
  `Leave` and `CocLog` models got `HasFactory`.
- `tests/Feature/Support/LeaveTestHelpers.php`: shared helpers (file a leave through the real
  route, create requests that already hold days/hours).
- Smoke test `tests/Feature/LeaveFilingTest.php`: an employee files a 2-day vacation leave and
  the balance drops by 2.
- Stock Breeze tests had never been adapted to this app (all 15 failed). Adapted
  `AuthenticationTest`, `EmailVerificationTest`, `ExampleTest`, `ProfileTest` to the app's real
  routes and fields.

### 0.2 Baseline
- `docs/routes-before.txt`: route list before any change (197 routes).

---

## Phase 1 — Lock down

### 1.1 Public registration disabled (flaw S2)
- Removed the `register` GET/POST routes (`routes/auth.php`), `RegisteredUserController`, and
  `resources/views/auth/register.blade.php`. The welcome template has no registration link.
- Accounts are created only by HR from the Users screen.
- Test: `tests/Feature/Auth/RegistrationDisabledTest.php` (`/register` → 404, POST creates nothing).

### 1.2 COC credits restricted to HR and Admin (flaw S1)
- New gate `manage-coc` (`AppServiceProvider`, `User::canManageCoc()`).
- All `/coc-logs` routes (store, update, delete, edit, show, pdf) moved into a
  `can:manage-coc` group in `routes/web.php`; anyone else gets 403.
- `CocLogController`:
  - `store`: `coc_earned` must be numeric, 0.5–40; `user_id` must exist; balance change in a
    transaction with the user row locked. Notification is sent after the transaction.
  - `update`: same validation; balance difference applied under lock.
  - `destroy`: under lock; deleting an already-expired entry no longer subtracts its hours a
    second time.
- Test: `tests/Feature/Security/CocAccessTest.php`.

### 1.3 Ownership checks (flaw S3)
- New policies `app/Policies/LeavePolicy.php` and `OvertimeRequestPolicy.php`:
  - `view`: owner, or HR / Admin / Supervisor (reviewers).
  - `update`, `delete`: owner only, and only while no approver has acted.
  - `cancel`, `restore`: owner only.
  - `viewAttachments` (leave): owner and HR always; Admin/Supervisor only for non-medical types.
- Base `Controller` now uses `AuthorizesRequests`.
- `authorize('view')` added after every leave/CTO lookup in the Employee, HR, Admin,
  Supervisor and OvertimeRequest controllers (25 places).
- The "my requests" actions (edit, update, cancel, restore, delete for leave; update, cancel,
  restore, delete for CTO) existed as three diverging copies in Employee, HR and Admin
  controllers. Replaced by two shared traits:
  `app/Http/Controllers/Concerns/ManagesOwnLeaveRequests.php` and `ManagesOwnCtoRequests.php`
  (about 1,800 duplicated lines removed). `OvertimeRequestController` uses the CTO trait for
  the employee's CTO edit/delete.
- Test: `tests/Feature/Security/OwnershipTest.php` (one case per action; HR/Admin also cannot use
  "my requests" actions on someone else's leave).

### 1.4–1.8 Balances follow every action (flaws B1, B2, B3, B4, B5)
- New `app/Services/LeaveRequestService.php`: the one place where a request gives back or
  takes its days/hours after filing. Each action runs in a transaction, locks the **owner's**
  row, re-reads the request, and checks its state first, so repeating an action never
  refunds twice.
  - Leave: `cancel`, `restore`, `withdraw`, `reject`, `update`.
  - CTO: `cancelCto`, `restoreCto`, `withdrawCto`, `rejectCto`, `updateCto`.
- Refunds apply only to the types actually deducted at filing: Vacation, Mandatory (vacation +
  mandatory under the earlier rule), Sick, Special Privilege, Wellness. Phase 2.7 replaces the dual hold.
- New `app/Exceptions/LeaveActionException.php` for user-facing refusals
  ("already cancelled", "not enough balance", ...).
- New model helpers: `Leave::isAwaitingFirstAction()`, `holdsBalance()`,
  `hasConfidentialAttachments()`, `attachmentPaths()`, `attachmentUrls()`;
  same state helpers on `OvertimeRequest`; `User::isReviewer()`.

| Task | Before | After |
|---|---|---|
| 1.4 Cancel (B1) | Refunded every click, to whoever clicked | Refunds once, to the owner; refused if already cancelled/rejected |
| 1.5 CTO cancel (B2) | Approved CTO refunded twice | Refunded once |
| 1.6 Supervisor reject (B5) | No refund; stored `'Rejected'` | Refunds once; stores `'rejected'`. Admin and HR rejections use the same code |
| 1.7 Delete (B4) | Row deleted, days lost | "Withdraw": pending + untouched only, refunds, keeps the row as cancelled. Same for CTO |
| 1.8 Edit (B3) | Balance untouched; calendar days counted | Pending + untouched only; old days returned, new days checked and taken in one transaction; working days counted like filing (new `app/Services/LeaveDayCounter.php`) |

- Restore: only a cancelled, non-rejected request; deducts once.
- HR can no longer approve a cancelled or rejected leave/CTO.
- HR's separate `overtime.reject` action now returns the CTO hours.
- Tests: `tests/Feature/Balances/LeaveRefundTest.php`, `LeaveEditTest.php`, `CtoRefundTest.php`.

### 1.9 Private attachments and signatures (flaws S4, C8)
- New `app/Support/PrivateFiles.php`: new uploads go to the private disk
  (`storage/app/private`); reads look on the private disk first, then the old public locations,
  so the app works before and after existing files are moved. Rejects `..` paths.
- All upload calls (leave files, signatures, official signatures) switched to the private disk
  in Employee, HR, Admin, OvertimeRequest and HRSupervisor controllers.
- New `app/Http/Controllers/FileController.php` and routes (login required + policy):
  - `files.leave.attachment` — `/files/leaves/{leave}/attachments/{index}`
  - `files.leave.signature`, `files.cto.signature`, `files.my-signature`
  - `files.official-signature` (HR only)
  - Responses are `Cache-Control: private, no-store`.
- Views: 17 templates now link to these routes instead of `/storage/...`; the leave and CTO PDF
  templates embed signatures from private storage; Admin's leave-details page shows a
  "confidential" note instead of medical attachments; the untimely-sick-leave JSON now sends
  authorized URLs only.
- New command `php artisan files:make-private` (`--dry-run`, `--legacy-root=`): moves
  `leave_files/` and `signatures/` from public storage (and old `public/signatures`) to private
  storage, verifying each copy by hash before deleting the public one. Database rows unchanged.
  Safe to re-run. **Not run yet** — to be run on the server.
- Tests: `tests/Feature/Security/PrivateFilesTest.php`, `tests/Feature/MakeFilesPrivateCommandTest.php`.

### 1.10 Production configuration (flaw S5)
- `docs/DEPLOYMENT_CHECKLIST.md`: production `.env` values, HTTPS, queue worker, scheduler cron,
  storage, backups with tested restores, accounts, and the release steps for Phase 1.
  `.env` itself was not edited.

### Phase 1 exit
- The [baseline](routes-before.txt) contains 197 application routes. The [current snapshot](routes-after.txt)
  contains 200. The comparison confirms that the two registration routes were removed and five
  authenticated file routes were added. COC routes use `can:manage-coc`. Employee leave detail and
  PDF routes and shared leave and CTO actions bind their models before checking authorization.

---

## Other bugs found and fixed during Phase 0–1

- `CocLog.consumed` was cast to boolean, so "8 hours used" read back as 1 and CTO refunds wrote
  wrong values. Now a number. **Existing rows may hold wrong values; check during Phase 2
  reconciliation.**
- Cancel credited leave types that are never deducted (maternity, paternity, etc.).
- Restore deducted twice for approved-then-cancelled leave.
- Edit wiped leave details, dropped earlier attachments and blanked the signature.
- Email verification and password confirmation redirected to a non-existent route (error page).
- `/coc-logs/{id}` was readable by any logged-in user.

## Behaviour changes staff will notice

- Leave and CTO can be edited or deleted only before any approver acts; afterwards, use Cancel.
- "Delete" now withdraws the request and keeps it in the list as cancelled.
- Admin and Supervisor can no longer open attachments of Sick, Wellness, Maternity,
  Rehabilitation, Special Leave Benefits for Women and VAWC leave. HR and the employee can.
- Old `/storage/leave_files/...` links stop working once `files:make-private` is run.

---

## Phase 2 — Correct balances

| Task | Changes made |
|---|---|
| 2.1 Ledger schema | Added `leave_ledger` with signed decimal amounts, source references, reasons, operators, and periods. The unique period key prevents duplicate scheduled postings, and database triggers prevent edits and deletions. The migration also gives `coc_logs.consumed` two decimal places to preserve fractional hours. |
| 2.2–2.3 Balance transactions | `LeaveBalanceService` writes ledger entries and updates cached balances under an employee row lock. Leave and CTO filing, edits, approvals, withdrawals, cancellations, rejections, and restorations use the service. COC issuance, corrections, deletions, and expiry also use it. Older requests retain a refund path for balances held before the ledger. |
| 2.4 HR and Admin adjustments | Both balance forms require a reason. The ledger records the signed change and operator, and the forms detect stale balances before saving. |
| 2.5 Reconciliation | `php artisan ledger:opening-balances` creates one opening entry per user and balance type. `php artisan ledger:verify` compares ledger totals against cached balances and exits with a failure status when it finds a discrepancy. |
| 2.6 Monthly credits | Table III prorates both Vacation and Sick Leave using HR-approved days without pay in the previous Manila calendar month. The job preserves the table's half-day values, records zero-credit months, and prevents duplicate credits. HR approvals allocate paid days first and save the unpaid split for requests spanning months. |
| 2.7 Mandatory Leave | Opens a five-day allowance on January 1, Manila time. Charges only Mandatory Leave and uses the HR approval year. Refunds and reinstatements stay with the original allowance year. The migration preserves existing balances and identifies legacy requests that already held days. The old forfeiture schedule was retired. |
| 2.8 Annual resets | On January 1 Manila time, Special Privilege Leave resets to 3 days, Wellness Leave resets to 5 days, and the special-leave and solo-parent counters reset. A retry preserves activity recorded after the first reset. |
| 2.9 COC and CTO allocations | HR and Admin enter the date overtime was rendered. Credits expire on its one-year anniversary in Manila. Issuance and edits enforce the 40-hour rendered-month limit and 120 unused-hour cap. CTO records its active allocations and returns hours to the original entries. Hours returned after their source expires are recorded as expired. Older requests can return only hours unclaimed by tracked allocations. Removing an issuer account preserves the credits they issued. |
| 2.10 Holidays | Recurring holidays are resolved against full dates, including ranges that cross months and years. A February 29 holiday only occurs in a leap year. Creating, editing, or deleting a holiday clears the cache. |
| 2.11 Job monitoring | Scheduled job outcomes and monthly credit completions are stored in `scheduled_job_runs`. A daily check at 08:00 Manila time sends one missing-credit alert per month from the second day onward. COC expiry now runs from the daily schedule. Filings and credit limits exclude overdue hours between runs. |
| 2.12 Regression tests | Added coverage for ledger immutability, adjustment conflicts, reruns, COC limits and exact refunds, scheduled outcomes and alerts, and recurring holidays. Mandatory Leave coverage includes year-end approval, historical refunds, and reset and approval retries. |

### Employee half-day filing

- Employees can file half a day on one working date and edit the duration while the request is still editable. Holidays and weekends are excluded. Vacation Leave, Sick Leave, Wellness Leave and Mandatory Leave use their existing balance rules for fractional days.
- Special Privilege Leave remains in whole days because its balance column stores integers. HR approval checks that a half-day request contains at most 0.5 day across the paid and unpaid fields.
- Table III continues to post zero credit for 30 or more approved unpaid days.

## What comes next

1. **Complete the production checks.** Reconcile older COC records and configure the system-owner email. Verify scheduler and mail delivery in the deployment environment.

## Production rollout

Deployment verification and reconciliation are pending. Confirm the deployed revision, back up the database and storage, and follow the [deployment checklist](DEPLOYMENT_CHECKLIST.md). The server steps cover the private-file migration, HR reconciliation of paper leave cards and COC balances, ledger opening entries, and verification. Confirm whether the rollout month's credits have already been posted before running the new monthly job.

HR also needs to confirm how staff should file “Others” and “Other Purposes,” and whether Admin should have medical attachment access. The [improvement plan](IMPROVEMENT_PLAN.md#found-during-work) tracks the remaining issues.

## Phase 3 — Fit the office

Awaiting DILG Bohol's division structure, recommending and approving officer assignments, and officer-in-charge rules.

## Phase 4 — Extend

Planned after the office workflow work.
