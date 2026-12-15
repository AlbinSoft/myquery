@echo off
rem Updates MyQuery to the latest version of the GitHub main branch.
rem Overwrites the repo files; connections.data.php, auth_config.php, restapi_tokens.php
rem and restapi.log are not in the repo, so they are never touched.
rem
rem Requires Windows 10 (1803) or later: uses the system curl.exe and tar.exe.

setlocal

set "REPO_URL=https://github.com/AlbinSoft/myquery/archive/refs/heads/main.zip"
set "APP_DIR=%~dp0"
set "APP_DIR=%APP_DIR:~0,-1%"
set "TMP_DIR=%TEMP%\myquery-update-%RANDOM%%RANDOM%"

rem Absolute paths: if Git is in the PATH, its (GNU) tar does not understand C:\...
set "CURL=%SystemRoot%\System32\curl.exe"
set "TAR=%SystemRoot%\System32\tar.exe"

if not exist "%APP_DIR%\api.php" (
    echo Error: api.php not found in %APP_DIR%. This does not look like a MyQuery installation.
    exit /b 1
)

mkdir "%TMP_DIR%" || exit /b 1

echo Downloading the latest version...
"%CURL%" -fsSL -o "%TMP_DIR%\myquery.zip" "%REPO_URL%"
if errorlevel 1 (
    echo Error: could not download %REPO_URL%
    rd /s /q "%TMP_DIR%"
    exit /b 1
)

"%TAR%" -xf "%TMP_DIR%\myquery.zip" -C "%TMP_DIR%"
if errorlevel 1 (
    echo Error: could not extract the download.
    rd /s /q "%TMP_DIR%"
    exit /b 1
)

rem The zip contains a single root folder (myquery-main)
set "SRC_DIR=%TMP_DIR%\myquery-main"
if not exist "%SRC_DIR%\api.php" (
    echo Error: the download does not contain a valid MyQuery version.
    rd /s /q "%TMP_DIR%"
    exit /b 1
)

echo Copying files into %APP_DIR%...

rem This .bat is overwritten while copying and cmd reads it in chunks: the block in
rem parentheses is parsed as a whole before it runs, so nothing new is read.
rem robocopy returns less than 8 when everything goes well.
(
    robocopy "%SRC_DIR%" "%APP_DIR%" /E /NFL /NDL /NJH /NJS /NP >nul
    if errorlevel 8 (
        echo Error: failed to copy the files.
        rd /s /q "%TMP_DIR%"
        exit /b 1
    )
    rd /s /q "%TMP_DIR%"
    echo MyQuery updated successfully.
    exit /b 0
)
