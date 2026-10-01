@echo off
REM Regenerate Hostinger-safe SQL from local XAMPP cenlearn_db (no procedures/triggers/events).
set MYSQL=c:\xampp\mysql\bin\mysql.exe
set DUMP=c:\xampp\mysql\bin\mysqldump.exe
set OUT=%~dp0cenlearn_db.sql

"%MYSQL%" -u root cenlearn_db -e "DROP PROCEDURE IF EXISTS sp_resequence_all_ids;"
"%DUMP%" -u root cenlearn_db --skip-routines --skip-triggers --skip-events --skip-add-locks --single-transaction -r "%OUT%"
echo.
echo Wrote: %OUT%
echo Import on Hostinger: phpMyAdmin - select u520834156_dbCenLearn26 - Import - choose cenlearn_db.sql
pause
