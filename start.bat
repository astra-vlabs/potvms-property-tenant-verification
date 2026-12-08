@echo off
rem ============================================================================================
rem  POTVMS one-click launcher for Windows: double-click this file.
rem
rem  First run: installs what POTVMS needs (the PHP and Node packages), writes config\env.php,
rem  creates the database with its demo data and builds the demo blockchain, then starts
rem  everything and opens the browser. Later runs see that setup is complete and only start the
rem  system (repairing anything that has gone missing). The work is done by bin\launcher.php;
rem  this file finds PHP 8.2 (XAMPP) and Node.js first, and offers to install them with winget
rem  when they are missing.
rem
rem    start.bat                 set up if needed, start POTVMS, open the browser
rem    start.bat stop            stop everything the launcher started
rem    start.bat status          show what is running
rem    start.bat --no-chain      start without the blockchain layer
rem    start.bat help            every option
rem
rem  In a terminal, type start.bat in full: a bare "start" is the Windows START command.
rem  To use a PHP other than XAMPP's, set POTVMS_PHP to its php.exe first.
rem ============================================================================================
setlocal EnableExtensions DisableDelayedExpansion
cd /d "%~dp0"
title POTVMS launcher

rem Show the tools' UTF-8 output correctly; the previous code page is restored at the end.
set "POTVMS_OLD_CP="
for /f "tokens=2 delims=:." %%C in ('chcp') do set "POTVMS_OLD_CP=%%C"
chcp 65001 >nul

set "POTVMS_CODE=1"
set "POTVMS_PAUSE=1"
set "POTVMS_NEED_NODE=1"
for %%A in (%*) do (
    if /i "%%~A"=="--no-pause" set "POTVMS_PAUSE="
    if /i "%%~A"=="--no-chain" set "POTVMS_NEED_NODE="
    if /i "%%~A"=="stop" set "POTVMS_NEED_NODE="
    if /i "%%~A"=="status" set "POTVMS_NEED_NODE="
    if /i "%%~A"=="help" set "POTVMS_NEED_NODE="
    if /i "%%~A"=="--help" set "POTVMS_NEED_NODE="
)

if not exist "%~dp0bin\launcher.php" (
    echo  bin\launcher.php is missing: this copy of POTVMS is incomplete. Copy the whole project folder again.
    goto :end
)

rem ---------------------------------------------------------------------------- PHP 8.2
set "PHP_EXE="
set "PHP_TOO_OLD="
set "PHP_BROKEN="
if defined POTVMS_PHP call :try_php "%POTVMS_PHP%"
if not defined PHP_EXE if defined XAMPP_HOME call :try_php "%XAMPP_HOME%\php\php.exe"
if not defined PHP_EXE call :try_php "C:\xampp\php\php.exe"
if not defined PHP_EXE call :try_php "D:\xampp\php\php.exe"
if not defined PHP_EXE for /f "delims=" %%P in ('where php.exe 2^>nul') do if not defined PHP_EXE call :try_php "%%P"
if defined PHP_EXE goto :have_php

echo.
echo  PHP 8.2 was not found. POTVMS runs on XAMPP for PHP 8.2, which brings PHP 8.2 and MariaDB 10.4.
if defined PHP_TOO_OLD echo  Found "%PHP_TOO_OLD%", but it is older than PHP 8.2.
if defined PHP_BROKEN echo  Found "%PHP_BROKEN%", but it does not run: the Microsoft Visual C++ Redistributable may be missing.
where winget >nul 2>&1
if errorlevel 1 goto :php_manual
echo.
choice /c YN /m " Install XAMPP for PHP 8.2 now with winget, into C:\xampp"
if errorlevel 2 goto :php_manual
winget install --id ApacheFriends.Xampp.8.2 --exact --accept-package-agreements --accept-source-agreements
call :try_php "C:\xampp\php\php.exe"
if defined PHP_EXE goto :have_php
echo  The XAMPP installation did not finish, or it went somewhere other than C:\xampp.
:php_manual
echo.
echo  Install XAMPP for PHP 8.2 from https://www.apachefriends.org into C:\xampp,
echo  then double-click start.bat again. Using another PHP 8.2? Set POTVMS_PHP to its php.exe.
goto :end

:have_php
if defined POTVMS_NEED_NODE call :ensure_node
set "POTVMS_LAUNCHER_RESTARTED="
:run_launcher
"%PHP_EXE%" "%~dp0bin\launcher.php" %*
set "POTVMS_CODE=%ERRORLEVEL%"
rem Exit code 3: the launcher switched on PHP extensions in php.ini, which PHP reads only when it starts. Run it once more.
if not "%POTVMS_CODE%"=="3" goto :end
if defined POTVMS_LAUNCHER_RESTARTED goto :end
set "POTVMS_LAUNCHER_RESTARTED=1"
echo.
goto :run_launcher

rem ---------------------------------------------------------------------------- helpers

rem :try_php <path> sets PHP_EXE when <path> is a PHP 8.2+ that runs.
:try_php
if not exist "%~1" exit /b 1
"%~1" -n -v >nul 2>&1 || goto :try_php_broken
"%~1" -n -r "exit(PHP_VERSION_ID >= 80200 ? 0 : 1);" >nul 2>&1 || goto :try_php_old
set "PHP_EXE=%~1"
exit /b 0
:try_php_broken
set "PHP_BROKEN=%~1"
exit /b 1
:try_php_old
set "PHP_TOO_OLD=%~1"
exit /b 1

rem :ensure_node makes Node.js reachable, offering to install it; POTVMS starts without the chain if it stays missing.
:ensure_node
where node >nul 2>&1 && exit /b 0
if exist "%ProgramFiles%\nodejs\node.exe" goto :node_add_path
echo.
echo  Node.js was not found. It runs the blockchain layer; POTVMS itself also runs without it.
where winget >nul 2>&1 || goto :node_manual
choice /c YN /m " Install Node.js LTS now with winget"
if errorlevel 2 goto :node_manual
winget install --id OpenJS.NodeJS.LTS --exact --accept-package-agreements --accept-source-agreements
if exist "%ProgramFiles%\nodejs\node.exe" goto :node_add_path
:node_manual
echo  Continuing without the blockchain layer. To add it later, install Node.js 22 or later
echo  from https://nodejs.org and double-click start.bat again.
exit /b 0
:node_add_path
set "PATH=%ProgramFiles%\nodejs;%PATH%"
exit /b 0

rem ---------------------------------------------------------------------------- end
:end
if defined POTVMS_OLD_CP chcp %POTVMS_OLD_CP% >nul
if not defined POTVMS_PAUSE goto :exit
echo.
if not "%POTVMS_CODE%"=="0" echo  Something went wrong: the reason is shown above.
echo  Press any key to close this window.
pause >nul
:exit
endlocal & exit /b %POTVMS_CODE%
