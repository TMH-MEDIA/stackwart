@echo off
rem Stackwart - double-click to INSTALL or UPDATE (Windows, Docker Desktop).
rem Safe to run again: it makes sure the tool is up to date and running. Opening the
rem dashboard later needs no script: use the desktop shortcut or stackwart-oeffnen.url.
setlocal
cd /d "%~dp0"
rem the port: variable, .env (Compose reads it from there too) or the default
if not defined UT_PORT if exist .env for /f "usebackq tokens=1,* delims==" %%A in (".env") do if "%%A"=="UT_PORT" set "UT_PORT=%%B"
if not defined UT_PORT set UT_PORT=8099

echo.
echo  Stackwart - Installieren / Aktualisieren
echo  Updates fuer Windows-Nutzer mit Docker Desktop und lokaler KI,
echo  ohne Linux-Kenntnisse.
echo  ------------------------------------------------------------
echo  Diese Datei installiert das Tool oder bringt es auf den neuesten Stand.
echo  Zum normalen Oeffnen brauchst du sie NICHT: Das Tool laeuft danach
echo  dauerhaft im Hintergrund, auch nach einem Neustart des Rechners.
echo.
docker version >nul 2>&1
if errorlevel 1 (
  echo.
  echo  Docker laeuft nicht oder ist nicht installiert.
  echo  Bitte Docker Desktop starten, warten bis es "running" anzeigt,
  echo  und diese Datei dann noch einmal doppelklicken.
  echo.
  pause
  exit /b 1
)

echo  Das Tool wird gebaut und gestartet. Beim ersten Mal dauert das
echo  ein bis zwei Minuten (Downloads). Bitte dieses Fenster offen lassen.
echo.
set "FILES=-f docker-compose.example.yml"
rem a folder chosen with stack-einbinden.bat (UT_STACK in .env) is connected as well
if exist .env findstr /b /c:"UT_STACK=" .env >nul && set "FILES=%FILES% -f docker-compose.stack.yml"

rem --- prefix of the container and volume names: variable, .env or the default ---
if not defined UT_LEGACY_NAME set "UT_LEGACY_NAME=update-tool"
set "NAME=%UT_NAME%"
if not defined NAME if exist .env for /f "usebackq tokens=1,* delims==" %%A in (".env") do if "%%A"=="UT_NAME" set "NAME=%%B"
if defined NAME goto named
set "NAME=stackwart"
rem an installation made under the earlier name keeps its names, and with them its data
docker volume inspect stackwart-data >nul 2>&1 && goto named
docker volume inspect %UT_LEGACY_NAME%-data >nul 2>&1 || goto named
set "NAME=%UT_LEGACY_NAME%"
>> .env echo.
>> .env echo UT_NAME=%UT_LEGACY_NAME%
:named

docker compose %FILES% build
if errorlevel 1 goto failed
rem containers made with the earlier service names would block the new ones (same
rem container name). Only the containers go - settings and data live in volumes.
for /f %%I in ('docker ps -aq --filter "name=^%NAME%-dashboard$" --filter "label=com.docker.compose.service=update-tool"') do docker rm -f %%I >nul
for /f %%I in ('docker ps -aq --filter "name=^%NAME%-scheduler$" --filter "label=com.docker.compose.service=update-tool-scheduler"') do docker rm -f %%I >nul
docker compose %FILES% up -d
if errorlevel 1 goto failed

echo.
echo  Warte, bis das Dashboard antwortet ...
powershell -NoProfile -Command "$u='http://127.0.0.1:%UT_PORT%/'; for($i=0;$i -lt 60;$i++){ try { Invoke-WebRequest -UseBasicParsing -TimeoutSec 3 $u | Out-Null; exit 0 } catch { Start-Sleep -Seconds 2 } }; exit 1"
if errorlevel 1 (
  echo.
  echo  Das Dashboard antwortet noch nicht. Bitte in Docker Desktop unter
  echo  "Containers" die Eintraege "%NAME%-..." ansehen und dort die Logs lesen.
  echo.
  pause
  exit /b 1
)

rem --- a shortcut on the desktop, so the program is opened like any other ---
if defined UT_NO_PROMPT goto opened
set "DESK=%UT_DESKTOP%"
if not defined DESK for /f "usebackq delims=" %%D in (`powershell -NoProfile -Command "[Environment]::GetFolderPath('Desktop')"`) do set "DESK=%%D"
if not defined DESK goto opened
if exist "%DESK%\Stackwart.url" goto opened
if defined UT_SHORTCUT_YES goto makeshortcut
echo.
choice /c JN /n /m " Verknuepfung 'Stackwart' auf dem Desktop anlegen? [J/N] "
if errorlevel 2 goto opened
:makeshortcut
echo [InternetShortcut]> "%DESK%\Stackwart.url"
echo URL=http://localhost:%UT_PORT%/>> "%DESK%\Stackwart.url"
echo  Die Verknuepfung "Stackwart" liegt jetzt auf dem Desktop.

:opened
echo.
echo  ------------------------------------------------------------
echo  Fertig. Das Tool laeuft und oeffnet sich jetzt im Browser:
echo  http://localhost:%UT_PORT%
echo  Beim ersten Besuch ein Passwort festlegen (mindestens 10 Zeichen).
echo.
echo  Spaeter oeffnest du es ueber die Verknuepfung "Stackwart" auf dem
echo  Desktop oder die Datei stackwart-oeffnen.url in diesem Ordner.
echo  Diese Datei hier brauchst du nur zum Installieren und Aktualisieren.
start "" "http://localhost:%UT_PORT%"
echo.
pause
exit /b 0

:failed
echo.
echo  Das hat nicht geklappt. Haeufige Ursachen:
echo   - Keine Internetverbindung beim ersten Bauen
echo   - Docker Desktop meldet "tls: bad record MAC" beim Herunterladen:
echo     einfach diese Datei noch einmal doppelklicken - bereits geladene
echo     Teile werden wiederverwendet.
echo   - Der Port %UT_PORT% ist belegt: vorher in diesem Fenster
echo     "set UT_PORT=8100" eingeben und die Datei von dort starten.
echo  Die Fehlermeldung oben bitte kopieren und an kontakt@tmh-media.info senden.
echo.
pause
exit /b 1
