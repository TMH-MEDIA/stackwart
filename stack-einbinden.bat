@echo off
rem Stackwart - connect the folder of your compose setup, so updates can be applied directly.
rem Double-click, paste the folder when asked. Safe to run again (it overwrites the folder in .env).
setlocal
cd /d "%~dp0"

echo.
echo  Stackwart - Compose-Ordner einbinden
echo  ------------------------------------------------------------
echo  Damit das Tool Updates (z.B. n8n) selbst einspielen kann, muss es den
echo  Ordner deiner Docker-Einrichtung kennen - den Ordner, in dem die Datei
echo  docker-compose.yml deiner Dienste liegt. Das Dashboard nennt ihn dir
echo  im Bereich "Update-Plan" unter "Naechster Schritt" in Klammern.
echo.
set "STACK="
set /p "STACK=Ordner einfuegen (oder nur Enter zum Abbrechen): "
if not defined STACK goto cancelled
set "STACK=%STACK:"=%"
if not exist "%STACK%\" goto missing
set "STACK=%STACK:\=/%"

rem keep the other lines of .env, replace an old UT_STACK line
if exist .env findstr /v /b /c:"UT_STACK=" .env > .env.new
if exist .env move /y .env.new .env >nul
>> .env echo UT_STACK=%STACK%

echo.
echo  Gespeichert. Das Tool wird jetzt mit dem eingebundenen Ordner neu gestartet ...
call "%~dp0start-windows.bat"
exit /b %errorlevel%

:cancelled
echo  Abgebrochen. Es wurde nichts geaendert.
pause
exit /b 0

:missing
echo.
echo  Diesen Ordner gibt es nicht: %STACK%
echo  Es wurde nichts geaendert.
pause
exit /b 1
