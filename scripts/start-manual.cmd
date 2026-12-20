@echo off
setlocal
cd /d "%~dp0.."

set "MYSQL_BIN=C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin"
set "MANUAL_DATA=%CD%\storage\manual-mysql"

if not exist ".env.manual" (
    echo The local manual testing configuration is missing.
    exit /b 1
)
if not exist "%MANUAL_DATA%\mysql" (
    echo The isolated MySQL data directory has not been initialized.
    exit /b 1
)
if not exist "%MYSQL_BIN%\mysqld.exe" (
    echo The configured Laragon MySQL executable is missing.
    exit /b 1
)

where php >nul 2>&1
if errorlevel 1 (
    echo PHP is not on PATH. Open a Laragon terminal or add its PHP directory to PATH.
    exit /b 1
)

"%MYSQL_BIN%\mysqladmin.exe" --no-defaults --host=127.0.0.1 --port=3308 --user=root --connect-timeout=2 ping >nul 2>&1
if errorlevel 1 (
    echo Starting the isolated MySQL database...
    start "" /b "%MYSQL_BIN%\mysqld.exe" --no-defaults --datadir="%MANUAL_DATA%" --port=3308 --bind-address=127.0.0.1 --mysqlx=OFF --log-error="%MANUAL_DATA%\server.err"
    "%MYSQL_BIN%\mysqladmin.exe" --no-defaults --host=127.0.0.1 --port=3308 --user=root --connect-timeout=2 --wait=15 ping >nul 2>&1
    if errorlevel 1 (
        echo MySQL did not become ready. Check storage\manual-mysql\server.err.
        exit /b 1
    )
)

set "APP_ENV=manual"
set "PHP_CLI_SERVER_WORKERS=1"
php artisan migrate:status --env=manual >nul
if errorlevel 1 (
    echo Cannot connect to the isolated manual database. Check storage\manual-mysql\server.err.
    php artisan migrate:status --env=manual
    exit /b 1
)

echo Open http://127.0.0.1:8001
php artisan serve --env=manual --no-reload --host=127.0.0.1 --port=8001 --tries=1
