@echo off
rem Google Chrome kurulu olmayan bilgisayarlar icin: "NadirKitap Oturumu Ac" uygulamanin kendi
rem Chromium tarayicisini kullanir (ilk kullanimda internetten yaklasik 150 MB indirir).
set "APP_BROWSER=playwright"
set "APP_BROWSER_EXECUTABLE_PATH="
cd /d "%~dp0"
"%~dp0kitapaktar.exe"
