# Improvement plan — DILG Bohol LMS

Work through the phases in order. Each task lists the flaws it closes, what to do, and how to
know it's done ("Done when"). Flaw IDs match the review report
(`DILG-Bohol-LMS-Review-and-Improvement-Plan.pdf`).

Before starting: confirm the code here matches what is deployed at DILG Bohol.
*(Not yet confirmed: Phase 0–1 were done against `master` at commit b65c4d4.)*

---

## Phase 0 — Set up

- [x] **0.1 Test setup.** Configure `phpunit.xml` for a test database. Add factories so a test
      can create an employee with balances, an admin, an HR user, a supervisor, a `Leave`,
      an `OvertimeRequest` and a `CocLog`. Add a `tests/Feature/Support` helper if useful.
      *Done when:* `php artisan test` runs green with one new smoke test that files a leave.
      → In-memory SQLite (`phpunit.xml`), MySQL functions shimmed in `tests/TestCase.php`,
      factories in `database/factories`, helpers in `tests/Feature/Support/LeaveTestHelpers.php`,
      smoke test `tests/Feature/LeaveFilingTest.php`.
- [x] **0.2 Baseline.** Run `php artisan route:list` and save the output to
      `docs/routes-before.txt` so route changes can be compared later.

---

## Phase 1 — Lock down (highest priority)

- [x] **1.1 (S2) Disable public registration.** Remove the `register` routes from
      `routes/auth.php` and any "Register" links in views. HR already creates users.
      *Done when:* `GET /register` returns 404; test added.
      → `tests/Feature/Auth/RegistrationDisabledTest.php`

- [x] **1.2 (S1) Protect COC routes.** Move `/coc-logs` store/update/destroy into the HR/Admin
      route group. In `CocLogController`, validate `user_id` exists, `coc_earned` is
      `numeric|min:0.5|max:40`, and wrap the balance change in a transaction with row lock.
      *Done when:* an employee POSTing to the COC store route gets 403 and no balance changes;
      HR can still issue COC; tests for both.
      → All `/coc-logs` routes behind `can:manage-coc` (HR, Admin). `tests/Feature/Security/CocAccessTest.php`

- [x] **1.3 (S3) Policies for ownership.** Create `LeavePolicy` and `OvertimeRequestPolicy`
      (`view`, `update`, `delete`, `cancel`, `restore`). Owner can view and act on own records;
      HR/admin can view all. Use route model binding and `$this->authorize()` in every
      `EmployeeController` action that takes an ID (`show`, `editLeave`, `updateLeave`,
      `deleteLeave`, `cancel`, `restore`, `viewPdf`) and the CTO cancel/restore actions.
      *Done when:* employee A gets 403 on every one of these actions for employee B's record;
      one test per action.
      → Also applied to the HR/Admin "my requests" copies and to `OvertimeRequestController`.
      Employee leave detail and PDF routes and the shared leave and CTO actions bind their models and call `authorize()`.
      `tests/Feature/Security/OwnershipTest.php`

- [x] **1.4 (B1) Cancel refunds once, to the owner.**
      *Done when:* file 2 days → cancel → cancel again → balance equals the starting value.
      → `LeaveRequestService::cancel`. `tests/Feature/Balances/LeaveRefundTest.php`

- [x] **1.5 (B2) CTO cancel double refund.**
      *Done when:* cancelling an approved 8 h CTO adds exactly 8 h; test added.
      → `LeaveRequestService::cancelCto`. `tests/Feature/Balances/CtoRefundTest.php`

- [x] **1.6 (B5) Supervisor rejection refunds.** Uses lowercase `'rejected'` (W3).
      *Done when:* supervisor reject restores the balance once; test added.
      → Admin and HR rejections now go through the same `LeaveRequestService::reject`.

- [x] **1.7 (B4) Delete must not lose days.** (Implemented as "withdraw": pending and
      untouched only, refunds, keeps the row as cancelled.)
      *Done when:* deleting/withdrawing a pending 3-day leave restores 3 days; deleting an
      approved leave is refused. Same for CTO.

- [x] **1.8 (B3) Edit must follow the balance.**
      *Done when:* file 1 day → edit to 3 days → 3 days deducted; edit sick → vacation moves the
      days between balances; editing an approved leave is refused.
      → `tests/Feature/Balances/LeaveEditTest.php`. CTO edits also move hours through COC entries.

- [x] **1.9 (S4, C8) Private attachments and signatures.** Command `files:make-private`
      written, **not run** (user runs it on the server).
      *Done when:* a logged-out request for an attachment redirects to login; another employee
      gets 403; the owner can download.
      → `app/Support/PrivateFiles.php`, `FileController`, routes `files.*`.
      Logged-out requests redirect to `/` (the app's existing login entry point).
      `tests/Feature/Security/PrivateFilesTest.php`, `tests/Feature/MakeFilesPrivateCommandTest.php`

- [x] **1.10 (S5) Production config checklist.** → `docs/DEPLOYMENT_CHECKLIST.md`

**Phase 1 exit:** all tests pass (91 tests); `docs/routes-before.txt` vs `docs/routes-after.txt`
reviewed (only change: `register` removed, five `files/*` routes added; COC routes gained
`can:manage-coc`); server steps in `docs/DEPLOYMENT_CHECKLIST.md` → "Release steps for Phase 1".

---

## Phase 2 — Correct balances

- [x] **2.1 (R1) `leave_ledger` table.** Columns: `id, user_id, leave_type, entry_type
      (CREDIT|HOLD|RELEASE|DEBIT|FORFEIT|EXPIRE|ADJUST), amount (decimal, signed),
      source_type, source_id (nullable morph), period (nullable string), reason, created_by,
      created_at`. Unique index on `(user_id, leave_type, entry_type, period)` where period is
      not null. Rows are never updated or deleted (no update/delete methods on the model).
- [x] **2.2 (B8, O1) `LeaveBalanceService`.** Methods: `hold`, `release`, `commit`, `reverse`,
      `credit`, `forfeit`, `expire`, `adjust`. Each runs in a transaction, locks the owner's
      user row, writes ledger rows, and updates the cached balance column. `release`/`reverse`
      are no-ops if there is no open hold/debit (idempotent).
      Request edits, approvals and refunds use the ledger. Legacy requests retain their existing refund behavior.
- [x] **2.3 Replace direct balance code.** Route every deduction/refund in Employee, Admin, Hr,
      Supervisor, OvertimeRequest and CocLog controllers through the service. Delete the copied
      helpers. `grep` for `_balance +=`, `_balance -=`, `increment(`, `decrement(` should find
      nothing outside the service.
      Leave and CTO filing, request transitions, COC maintenance and COC expiry now use the service.
- [x] **2.4 HR adjustments.** `EmployeeBalanceController@update` writes `ADJUST` rows with a
      required reason instead of overwriting columns.
- [x] **2.5 Opening balances.** Command `ledger:opening-balances` that writes one `ADJUST`
      row per user per leave type from current column values, with reason "Opening balance".
      Plus `ledger:verify` that reports any user whose column ≠ sum of ledger rows.
      (User runs these on the server after HR reconciles paper leave cards.)
- [x] **2.6 (B6) Monthly credit.** Post Vacation Leave and Sick Leave using Table III for
      the previous Manila calendar month's HR-approved days without pay. The table uses
      a 30-day basis and a full monthly credit of 1.250 days per balance. Requests spanning
      months allocate paid days first and save the unpaid split. Credits are recorded once
      per posting month, including months that earn zero.
      Eligibility continues to use existing accounts with the employee role.
- [x] **2.7 (C3) Mandatory Leave allowance.** Reset the balance to 5 working days on January 1,
      Manila time. Unused days expire. Charge the working days at HR approval against the
      approval year's allowance. Refund the recorded year on cancellation or rejection.
      Historical refunds stay in the ledger and are excluded from the current balance.
      Vacation Leave is separate. The annual reset runs once per year through
      `leave:reset-yearly`, and a first approval can open a missed annual reset.
- [x] **2.8 (C4) Yearly resets.** Schedule SPL reset to 3 and solo-parent counter reset on Jan 1,
      via the service, idempotent per year. Wellness Leave resets to 5 in the same Manila-time job.
- [x] **2.9 (C1, C2, B9) COC rules.** Add `date_rendered` (date) to `coc_logs`; expiry = 1 year
      from it. Enforce 40 h/month and 120 h unused at issue time. CTO holds record which
      `coc_logs` rows they used; refunds go back to those same rows.
      Older entries keep their recorded expiry and use the certification or creation date for cap checks until the rendered date is known. Older requests use the existing refund order and exclude hours allocated to tracked requests.
- [x] **2.10 (B7) Holidays.** Fix repeating-holiday matching across month boundaries (compare
      full dates per year). Clear the holiday cache on create/update/delete.
- [x] **2.11 (O4) Job monitoring.** Record each scheduled run (table or log); a check that
      emails the system owner if the monthly credit hasn't run by the 2nd.
      Run outcomes are recorded in `scheduled_job_runs`. Configure `SYSTEM_OWNER_EMAIL` for the 08:00 Manila check.
- [x] **2.12 (O2) Tests.** Cover every item above, including "run twice" tests for jobs.
      Current coverage includes ledger history, adjustments, eligibility, monthly and annual retries, expiry, filing, refunds, recurring holidays, and Mandatory Leave approval and cancellation across years.

---

## Phase 3 — Fit the office

Needs decisions from DILG Bohol first: divisions, who recommends, who approves, OIC rules.
**Do not start until the user provides these.**

- [ ] **3.1 (W1, W3) Single status enum** `LeaveStatus` (submitted, recommended, certified,
      approved, returned, disapproved, cancelled) with `canMoveTo()`. Migrate old 3-field
      statuses. One `LeaveWorkflow` service performs transitions and calls the balance service.
- [ ] **3.2 (W2) Divisions, chiefs, delegations.** `divisions` table, `users.division_id`,
      `delegations (from_user, to_user, starts_at, ends_at)`. Approver resolved per employee.
      PDF form shows the people who actually acted.
- [ ] **3.3 (W4) Reminders/escalation** after 2 and 5 working days; turnaround on dashboard.
- [ ] **3.4 (W5) Remove the leaderboard**; replace with a private filing-compliance report.
- [ ] **3.5 (R2) Reports:** leave card from the ledger (CSC format), monthly LWOP, COC certificates.
- [ ] **3.6 (C5, C7) Leave rules settings table** (credits, advance days, max consecutive days,
      attachments, eligibility by employment type) + `users.employment_type`.
      Add WL 5-day advance filing with an "emergency, filed on return" option.
- [ ] **3.7 Mobile-friendly layout** for filing, balances and approvals.

## Phase 4 — Extend

- [ ] DTR/biometric import → automatic tardiness/undertime deduction (C6)
- [ ] QR-verifiable approval records on printed forms
- [ ] Management dashboards, forced-leave schedule
- [ ] Cleanup: dead code, duplicate routes, missing imports (O3); split controllers by feature;
      FormRequest validation; handover docs (O5)

---

## Found during work

Fixed in Phase 1 (they sat on the same code paths):

- **`CocLog.consumed` was cast to boolean** (`app/Models/CocLog.php`). It holds the hours
  used, so 8 used hours read back as `1` and every CTO refund wrote wrong values (e.g. `-7`).
  Now cast to float. **Existing rows may hold wrong `consumed` values;** check them during the
  Phase 2 opening-balance reconciliation (2.5).
- **Cancel refunded leave types that were never deducted** (Maternity, Paternity, Solo Parent,
  Study, VAWC, etc.): filing only checks those balances, but cancel added the days back,
  inflating them. Refunds now apply only to the types deducted at filing
  (`LeaveRequestService::HELD_COLUMNS`).
- **Restore deducted twice** for a cancelled HR-approved leave (`deductLeaveBalance` and then a
  second per-type deduction), and could "restore" a pending leave, deducting again.
- **Edit counted calendar days** (weekends included), wiped `leave_details`, replaced the
  attachments with only the newly uploaded ones, and overwrote the signature with null.
- **HR `overtime.reject` (`HrController@reject`) rejected a CTO without returning its hours.**
- **HR could approve a cancelled or rejected leave/CTO**, granting leave without any deduction.
  HR approval now refuses requests that no longer hold their days/hours.
- **Deleting an expired COC entry subtracted its hours from the balance again**
  (expiry had already done so) (`CocLogController@destroy`).
- **COC detail route `/coc-logs/{id}` was readable by any logged-in user**; now HR/Admin only.
- **Email verification and password confirmation redirected to a non-existent route**
  `employee.dashboard` (500 error) (`app/Http/Controllers/Auth/VerifyEmailController.php`,
  `ConfirmablePasswordController.php`). Now redirect to the user's role dashboard.
- **Downloaded files were sent with `Cache-Control: public`**; now `private, no-store`.
- The stock Breeze tests had never been adapted to this app (all failing); adapted.

Open (not fixed, need a decision or belong to a later phase):

- **`Others` and `Other Purposes` leave can never be filed.** Filing checks a balance column for
  every type and those two have none (falls back to 0), so filing always fails with "not enough
  balance" through `LeaveRequestService`. Confirm with HR how these should work.
- **Dead routes:** `coc-logs.edit` → `CocLogController@edit` and `coc-logs.pdf` →
  `CocLogController@generateCocLogsPdf` point to methods that do not exist (O3).
- **Admin CTO rejection only sets `admin_status`**, leaving `status = pending`
  (`AdminController@ctoreview`). The balance code handles it, but screens that read `status`
  may still show it as pending (W3, Phase 3.1).
- **Some profile and official signature uploads retain the client's file name.** New signatures uploaded during leave or CTO filing use generated names.
- **`/api/leaves` and the leave calendar show every employee's leave dates and status** to any
  logged-in user. Leave type and reason are not included; confirm this is acceptable.
- **Attachment visibility rule needs confirmation:** Admin and Supervisor can no longer open
  attachments of Sick, Wellness, Maternity, Rehabilitation, SLBW and VAWC leave
  (`Leave::CONFIDENTIAL_TYPES`). If Admin needs medical certificates for first review, decide
  whether that is acceptable under the Data Privacy Act before widening it.
