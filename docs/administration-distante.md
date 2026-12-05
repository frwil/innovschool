# Administration distante (SSH via Tailscale)

Depuis la machine de la maison, on administre la machine distante (école)
sans y toucher : mise à jour de l'app, commandes docker, rclone, base MySQL…
Le trafic passe par le **tailnet** (aucun port exposé sur Internet), et
l'accès est verrouillé par **clé SSH** (aucun mot de passe ne transite).

## Prérequis

- Tailscale installé et connecté sur les deux machines (même compte).
- La distante doit être **allumée et réveillée** (SSH ne réveille pas une
  machine en veille).

## Installation initiale sur la machine distante (une seule fois)

PowerShell **en administrateur** :

```powershell
# 1. Serveur OpenSSH intégré (téléchargement Windows Update, ~1-5 min, AUCUN affichage pendant)
Add-WindowsCapability -Online -Name OpenSSH.Server~~~~0.0.1.0
Set-Service sshd -StartupType Automatic
Start-Service sshd
New-NetFirewallRule -Name sshd -DisplayName 'OpenSSH Server (sshd)' -Enabled True -Direction Inbound -Protocol TCP -Action Allow -LocalPort 22 -ErrorAction SilentlyContinue

# 2. Compte local dédié « claudeops » (administrateur : Docker Desktop l'exige)
$pwd = Read-Host -AsSecureString "Mot de passe claudeops"
New-LocalUser -Name claudeops -Password $pwd -FullName "Claude Ops" -PasswordNeverExpires
# ⚠️ Windows FRANÇAIS : le groupe s'appelle « Administrateurs » — toujours passer par le SID :
Add-LocalGroupMember -SID S-1-5-32-544 -Member claudeops

# 3. Clé publique de la maison (à recoller telle quelle, une seule ligne)
$pubKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKIOT9/EN7BCETb68kXDLBTJlpO83GDMoB8teljPyhcq claudeops-innovskool'
Add-Content -Path C:\ProgramData\ssh\administrators_authorized_keys -Value $pubKey -Encoding ascii
# ⚠️ Piège : pour un compte ADMINISTRATEUR, sshd lit la clé dans
#    C:\ProgramData\ssh\administrators_authorized_keys — PAS dans le profil.
#    ACL par SID (le nom « Administrators » n'existe pas en français) :
icacls C:\ProgramData\ssh\administrators_authorized_keys /inheritance:r /grant "*S-1-5-32-544:F" /grant "SYSTEM:F"
Restart-Service sshd
```

## Se connecter depuis la maison

```bash
# commande unique
ssh -i ~/.ssh/innovskool_remote claudeops@100.94.47.15

# ou session interactive (le shell par défaut est cmd ; taper « powershell »)
ssh -i ~/.ssh/innovskool_remote claudeops@100.94.47.15
```

Clés sur la maison : `~/.ssh/innovskool_remote` (privée, ne pas partager) +
`~/.ssh/innovskool_remote.pub` (publique, ci-dessus).
Nom Tailscale de la distante : `desktop-vqogp2q` (IP 100.94.47.15).
Chemin du projet sur la distante : `C:\ProgramData\ish\innovschool`.

## Procédure de mise à jour de l'app sur la distante

```bash
ssh -i ~/.ssh/innovskool_remote claudeops@100.94.47.15 "cd /d C:\ProgramData\ish\innovschool && git pull && docker exec innovschool-php-1 php bin/console doctrine:migrations:migrate -n && docker exec innovschool-php-1 php bin/console cache:clear --no-warmup && docker exec innovschool-php-1 kill -USR2 1"
```

(Mêmes règles que sur la maison : `migrate` + `cache:clear` + reload FPM
obligatoires après un pull, cf. le README des sauvegardes et la mémoire
projet.)

## Révoquer l'accès

- Supprimer la clé : vider `C:\ProgramData\ssh\administrators_authorized_keys`
  (ou retirer la ligne `claudeops-innovskool`), puis `Restart-Service sshd`.
- Ou supprimer le compte : `Remove-LocalUser -Name claudeops`.
- Ou arrêter le serveur : `Stop-Service sshd` (+ `Set-Service sshd -StartupType Disabled`).

## Pièges connus (Windows français + OpenSSH)

1. Le groupe Administrateurs = SID `S-1-5-32-544` (nom localisé « Administrateurs »).
2. Compte admin ⇒ clé dans `administrators_authorized_keys`, pas dans le profil.
3. La tâche planifiée de sauvegarde en mode « Interactive uniquement » ne
   tourne que si la session USER est ouverte — cocher « Exécuter même si
   l'utilisateur n'est pas connecté » (demande le mot de passe de USER).
4. `Add-WindowsCapability` n'affiche aucune progression : attendre sans
   interrompre ; vérifier avec `Get-WindowsCapability -Online -Name OpenSSH.Server*`.
