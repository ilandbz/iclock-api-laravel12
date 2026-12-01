@echo off
setlocal

REM Detecta automaticamente la raiz del proyecto sin importar el usuario o carpeta de la sede
set "APP_DIR=%~dp0.."
cd /d "%APP_DIR%"

REM Detectar binario de PHP (PATH del sistema o Laravel Herd)
set "PHP_BIN="
for /f "delims=" %%P in ('where php 2^>nul') do (
    if not defined PHP_BIN set "PHP_BIN=%%P"
)
if not defined PHP_BIN if exist "%USERPROFILE%\.config\herd\bin\php.bat" (
    set "PHP_BIN=%USERPROFILE%\.config\herd\bin\php.bat"
)
if not defined PHP_BIN if exist "C:\laragon\bin\php" (
    for /d %%D in ("C:\laragon\bin\php\php-*") do set "PHP_BIN=%%D\php.exe"
)

if not defined PHP_BIN (
    echo [%date% %time%] ERROR: No se encontro php.exe en PATH ni en Herd/Laragon >> "%APP_DIR%\storage\logs\task-scheduler.log"
    exit /b 1
)

call "%PHP_BIN%" artisan attendance:export >> "%APP_DIR%\storage\logs\task-scheduler.log" 2>&1
exit /b %ERRORLEVEL%
