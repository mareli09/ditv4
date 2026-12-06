@echo off
REM 4CESO background worker: runs training, feedback analysis and predictions queued from the web pages.
cd /d "%~dp0"
echo 4CESO queue worker started  (press Ctrl+C to stop)
php -d display_startup_errors=0 -d "error_reporting=E_ALL & ~E_DEPRECATED" artisan queue:work --timeout=0
pause
