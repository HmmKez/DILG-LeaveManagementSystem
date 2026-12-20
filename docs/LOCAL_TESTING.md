# Local manual testing

This checkout has an isolated MySQL database on 127.0.0.1:3308. It uses a dedicated data directory under storage/manual-mysql and an ignored .env.manual configuration. The original .env remains available for the original configuration.

From the project directory in PowerShell, run:

```powershell
.\scripts\start-manual.cmd
```

Open http://127.0.0.1:8001. Stop the application with Ctrl+C. If the application is already running, use the existing browser URL.

The launcher waits for the isolated MySQL server to become ready and uses a single PHP server worker on Windows. If startup fails, the terminal reports missing PHP, database readiness problems, or the Laravel database error. MySQL startup details are in `storage/manual-mysql/server.err`.

The database contains synthetic demo users. Each has the password `password`.

| Role | Email |
| --- | --- |
| Employee | employee@example.test |
| Second employee | employee2@example.test |
| Admin | admin@example.test |
| HR | hr@example.test |
| Supervisor | supervisor@example.test |

These accounts are for local manual tests. The seeder is guarded against execution outside this named manual environment and database.

The compiled front-end assets are available. If editing CSS or JavaScript, run the following in another terminal:

```powershell
npm.cmd run dev -- --configLoader runner
```

To rebuild the static assets, run:

```powershell
npm.cmd run build -- --configLoader runner
```

To run automated regression tests, use a regular terminal with no APP_ENV override:

```powershell
php artisan test
```

The manual database, credentials, and built assets are excluded from Git. The launch script uses the MySQL installation and isolated data initialized on this computer.
