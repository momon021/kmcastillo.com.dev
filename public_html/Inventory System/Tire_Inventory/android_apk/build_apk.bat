@echo off
cd /d "%~dp0"
set "JAVA_HOME=C:\Program Files\Android\Android Studio\jbr"
set "ANDROID_HOME=C:\Users\climg\AppData\Local\Android\Sdk"
set "GRADLE_BIN=C:\Users\climg\.gradle\wrapper\dists\gradle-8.13-bin\5xuhj0ry160q40clulazy9h7d\gradle-8.13\bin\gradle.bat"

if exist "C:\xampp\php\php.exe" (
    "C:\xampp\php\php.exe" "%~dp0sync_logo_icons.php"
)

call "%GRADLE_BIN%" assembleDebug --no-daemon

if exist "%~dp0app\build\outputs\apk\debug\app-debug.apk" (
    if not exist "C:\xampp\htdocs\KM Website\KMC Website\downloads" mkdir "C:\xampp\htdocs\KM Website\KMC Website\downloads"
    copy /Y "%~dp0app\build\outputs\apk\debug\app-debug.apk" "C:\xampp\htdocs\KM Website\KMC Website\downloads\KMC-Inventory.apk"
    copy /Y "%~dp0app\build\outputs\apk\debug\app-debug.apk" "%~dp0..\KMC_Inventory_System.apk"
    echo APK built and copied to downloads and Tire_Inventory folder
)
