# Deployment checklist — DILG Bohol LMS

For whoever deploys and runs the system on the office server. Work through it on every
new server and re-check it after each release. Do not copy `.env.example` to production
as-is: several of its defaults are for a developer's laptop.

## 1. Application settings (`.env` on the server)

| Setting | Production value | Why |
|---|---|---|
| `APP_ENV` | `production` | Turns off developer behaviour. |
| `APP_DEBUG` | `false` | With `true`, any error page shows code, file paths and settings to the visitor. |
| `APP_URL` | `https://<the real address>` | Links in emails and PDFs use it. |
| `APP_KEY` | set once with `php artisan key:generate`, then never changed | Changing it logs everyone out and breaks encrypted values. |
| `LOG_LEVEL` | `warning` or `error` | `debug` fills the disk and may log personal data. |
| `SESSION_SECURE_COOKIE` | `true` | Session cookie is only sent over HTTPS. |
| `MAIL_MAILER` | `smtp` (not `log`) | With `log`, "emails" are written to a file and staff are never notified. |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` | the office mail account | Use the office's official account; keep the password only in `.env`. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | office address, "DILG Bohol LMS" | Replaces `hello@example.com`. |
| `QUEUE_CONNECTION` | `database` | Emails are queued; see section 3. |
| `BROADCAST_CONNECTION` | `pusher` with real keys, or `null` | Live notifications. `null` is safe if Pusher is not used. |

After editing `.env`:

```
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Check: open any page that does not exist (e.g. `/this-does-not-exist`). You should see a plain
"Not Found" page, not a page with code or a stack trace.

## 2. HTTPS

- Serve the site only over HTTPS (a certificate from the office's provider or Let's Encrypt).
- Redirect `http://` to `https://` in the web server.
- Check: `http://<address>` ends up on `https://<address>`, and the browser shows a padlock.

## 3. Queue worker (emails)

Queued emails are sent only while a worker is running. Run it under a supervisor so it
restarts after a crash or reboot.

Linux (Supervisor), `/etc/supervisor/conf.d/lms-worker.conf`:

```
[program:lms-worker]
command=php /path/to/lms/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
stdout_logfile=/path/to/lms/storage/logs/worker.log
```

Windows server: create a Task Scheduler task that runs
`php C:\path\to\lms\artisan queue:work --sleep=3 --tries=3` at startup, restarting on failure.

After each deployment: `php artisan queue:restart` so the worker loads the new code.

Check: `php artisan queue:failed` lists no failures; file a test leave and confirm the email arrives.

## 4. Scheduler (monthly credits, year-end jobs, COC expiry)

All scheduled jobs (`leave:update-balance`, `coc:expire`, year-end resets) run only if the
scheduler is called every minute.

Linux cron (`crontab -e -u www-data`):

```
* * * * * cd /path/to/lms && php artisan schedule:run >> /dev/null 2>&1
```

Windows: a Task Scheduler task running `php C:\path\to\lms\artisan schedule:run` every minute.

Check: `php artisan schedule:list` shows the jobs and their next run times.

## 5. Files and storage

- The web server user must be able to write to `storage/` and `bootstrap/cache/`.
- `php artisan storage:link` is still needed for profile pictures (they remain public).
- Leave attachments and signatures are now private (`storage/app/private`). They must
  **not** be reachable at `/storage/...`. See "Release steps for Phase 1" below.

## 6. Backups

- **Database:** a nightly `mysqldump` of the LMS database, kept for at least 30 days,
  with one copy stored off the server.
- **Files:** back up `storage/app/private` (attachments and signatures) and `.env` on the
  same schedule. Keep these backups as protected as the live data: they contain medical
  certificates.
- **Test the restore** every quarter on a spare machine: restore the latest backup,
  log in, open a leave with an attachment. A backup that has never been restored is not
  a backup.

## 7. Accounts

- Public self-registration is disabled. HR creates accounts from the Users screen.
- Remove or disable accounts of staff who have left.

---

## Release steps for Phase 1 (lock-down)

Run these once, in order, when deploying this release:

1. Back up the database and the `storage/` folder (section 6).
2. Deploy the code, then:
   ```
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   php artisan queue:restart
   ```
   (This release adds no database tables or columns.)
3. Move existing attachments and signatures out of public storage. First see what would move:
   ```
   php artisan files:make-private --dry-run
   ```
   then move them:
   ```
   php artisan files:make-private
   ```
   It copies each file to `storage/app/private`, checks the copy, and only then deletes the
   public one. It is safe to run again. Database rows do not change.
4. Check:
   - `/register` shows "Not Found".
   - Logged out, an old link such as `/storage/leave_files/<a file name>` no longer opens the file.
   - Logged in as an employee, your own attachments still open from your request.
   - Logged in as HR, a sick leave attachment opens; as Admin it shows the "confidential" note.
   - An employee account cannot add COC credits (the request is refused).
5. Tell HR and Admin about the behaviour changes listed in the release notes
   (editing/deleting only before anyone acts; "Delete" now withdraws and keeps the record;
   Admin no longer sees medical attachments).

## Phase 2 ledger rollout

Back up the database before migration. The MySQL migration creates triggers that protect ledger history, so the migration account needs permission to create triggers. After HR reconciles the paper leave cards and stored COC balances, run `php artisan ledger:opening-balances` and `php artisan ledger:verify`. Opening entries are written once per account. Verification reports each discrepancy and returns a failing exit code if any cached balance differs from its ledger total.

Monthly credits and annual resets run on Manila time. If the office already posted credits for the rollout month, reconcile that month before running the monthly command on the new release.

### COC and scheduled-job monitoring

- Back up and migrate before running scheduled commands. Existing COC entries retain their stored expiry. For legacy monthly caps, the migration estimates issued hours from the remaining and recorded consumed amounts, and uses the certification date or creation date until a rendered date is available. Reconcile incomplete legacy COC records with HR.
- Set `SYSTEM_OWNER_EMAIL` to the system owner's address, configure the SMTP mailer, and refresh the application config cache. The missed-credit check runs daily at 08:00 Asia/Manila and can email once per month from day two onward.
- Review `scheduled_job_runs` for scheduled successes and failures, monthly credit completions, and alerts. The alert requires the Laravel scheduler and mail transport to be running.
- COC expiry now relies on `coc:expire`, scheduled daily at 00:05 Asia/Manila. Verify that the server invokes `schedule:run` every minute and that the public application uses the same database as the scheduler.

### Mandatory Leave cutover

The migration preserves existing balances for the rollout year and uses the recorded filing year to identify legacy holds. Reconcile those balances against HR's records. Existing pending requests that already held Mandatory and Vacation Leave release their old hold before the new approval-year charge. Cancellations of older requests can also reverse a legacy Vacation Leave deduction. New requests only affect Mandatory Leave. Confirm that `leave:reset-yearly` runs on January 1 Manila time and that the old forfeiture job is removed from any separate server task list.

### Monthly credits under Table III

The monthly job posts the preceding Manila calendar month's earnings. It uses HR-approved unpaid days and credits the same earned amount to Vacation Leave and Sick Leave. The table uses a 30-day basis. For requests spanning months, HR approval allocates paid days first, then unpaid days. Older approvals with an unpaid total and a blank paid total allocate the unpaid days from the end of the request.

Review the previous month's unpaid approvals before the first-of-month job. The posting remains locked to one credit per balance and posting month, including zero. If an unpaid approval is entered or changed after credits were posted, reconcile the difference with a reasoned HR balance adjustment.
