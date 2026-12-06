@echo off
REM 4CESO web server: http://127.0.0.1:8000
REM The flags hide PHP start-up warnings (broken intl extension) and PHP 8.5 deprecation notices,
REM which otherwise break page requests and redirects.
cd /d "%~dp0public"
echo 4CESO is running at http://127.0.0.1:8000  (press Ctrl+C to stop)
php -d display_startup_errors=0 -d display_errors=0 -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
pause
