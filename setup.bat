@echo off
setlocal enabledelayedexpansion
chcp 65001 >nul
cd /d "%~dp0"

echo ============================================================
echo   Innovskool - Setup d'installation
echo ============================================================
echo.

:: ── 1. Docker installe ? ──────────────────────────────────────
set "dockerPath=C:\Program Files\Docker\Docker\Docker Desktop.exe"
if not exist "%dockerPath%" (
    echo [ERREUR] Docker Desktop est introuvable :
    echo          %dockerPath%
    echo          Installez Docker Desktop puis relancez ce script.
    pause
    exit /b 1
)
echo [1/7] Docker Desktop trouve.

:: ── 2. Daemon Docker lance ? ──────────────────────────────────
docker version >nul 2>&1
if errorlevel 1 (
    echo        Demarrage de Docker Desktop...
    start "" "%dockerPath%"
    set /a count=0
    :wait_docker
    docker version >nul 2>&1
    if not errorlevel 1 goto docker_ok
    set /a count+=1
    if !count! gtr 60 (
        echo [ERREUR] Docker n'a pas demarre en 60s.
        pause
        exit /b 1
    )
    timeout /t 2 /nobreak >nul
    goto wait_docker
)
:docker_ok
echo [2/7] Daemon Docker operationnel.

:: ── 3. Conteneurs lances ───────────────────────────────────────
echo [3/7] Demarrage des conteneurs (docker compose up -d)...
docker compose up -d
if errorlevel 1 (
    echo [ERREUR] Echec du demarrage des conteneurs.
    pause
    exit /b 1
)

:: Attend que php soit sain
set /a count=0
:wait_php
docker compose ps php --format "{{.Health}}" 2>nul | findstr /c:"healthy" >nul
if not errorlevel 1 goto php_ok
set /a count+=1
if !count! gtr 60 (
    echo [ERREUR] Le conteneur php n'est pas sain apres 2 min.
    echo          Consultez : docker compose logs php
    pause
    exit /b 1
)
timeout /t 2 /nobreak >nul
goto wait_php
:php_ok
echo        Conteneurs operationnels (php sain).

:: ── 4. Migrations ──────────────────────────────────────────────
echo [4/7] Application des migrations de base de donnees...
docker compose exec -T php php bin/console doctrine:migrations:migrate -n
echo.

:: ── 5. Identifiant d'installation + cle publique ───────────────
echo [5/7] Configuration de l'environnement (.env)...
set "ENV_CHANGED="

findstr /b /c:"APP_INSTALL_ID=" .env >nul 2>&1
if errorlevel 1 (
    for /f %%i in ('powershell -NoProfile -Command "[guid]::NewGuid().ToString('N').Substring(0,12).ToUpper()"') do set "INSTID=INST-%%i"
    echo APP_INSTALL_ID=!INSTID!>> .env
    echo        Identifiant d'installation genere : !INSTID!
    set "ENV_CHANGED=1"
) else (
    for /f "tokens=2 delims==" %%i in ('findstr /b /c:"APP_INSTALL_ID=" .env') do set "INSTID=%%i"
    echo        APP_INSTALL_ID deja present : !INSTID!
)

findstr /b /c:"APP_LICENSE_PUBLIC_KEY=" .env >nul 2>&1
if errorlevel 1 (
    set /p PUBKEY="        Collez la cle publique de licences (APP_LICENSE_PUBLIC_KEY) fournie par l'editeur, ou Entree pour passer : "
    if not "!PUBKEY!"=="" (
        echo APP_LICENSE_PUBLIC_KEY=!PUBKEY!>> .env
        set "ENV_CHANGED=1"
    )
) else (
    echo        APP_LICENSE_PUBLIC_KEY deja presente.
)

:: ── 6. Recharger les conteneurs si l'env a change ──────────────
if defined ENV_CHANGED (
    echo [6/7] Rechargement des conteneurs pour appliquer l'environnement...
    docker compose up -d
    set /a count=0
    :wait_php2
    docker compose ps php --format "{{.Health}}" 2>nul | findstr /c:"healthy" >nul
    if not errorlevel 1 goto php_ok2
    set /a count+=1
    if !count! gtr 60 goto php_timeout2
    timeout /t 2 /nobreak >nul
    goto wait_php2
    :php_timeout2
    echo [AVERTISSEMENT] php non sain apres rechargement - continuez et verifiez les logs.
    :php_ok2
) else (
    echo [6/7] Environnement deja a jour, pas de rechargement necessaire.
)

:: ── 7. Wizard web ──────────────────────────────────────────────
echo [7/7] Ouverture du wizard d'installation : http://localhost:8000/install
echo        Terminez les etapes dans le navigateur (superadmin, ecole, annee,
echo        mot de passe MySQL, licence), puis cliquez sur "Terminer l'installation".
echo        Ce script attend la fin du wizard...
start "" http://localhost:8000/install

set /a count=0
:wait_lock
if exist "%~dp0installed.lock" goto lock_ok
set /a count+=1
if !count! gtr 540 (
    echo [ERREUR] Timeout apres 45 min : le wizard n'a pas ete termine.
    pause
    exit /b 1
)
timeout /t 5 /nobreak >nul
goto wait_lock

:lock_ok
echo        Marqueur installed.lock detecte : installation terminee.
echo        Rechargement final des conteneurs (mot de passe MySQL, env)...
docker compose up -d
echo.
echo ============================================================
echo   Installation terminee ! L'application est disponible sur :
echo   http://localhost:8000
echo ============================================================
pause
exit /b 0
