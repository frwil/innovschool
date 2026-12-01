# Système de licences (installation)

Une **seule clé de licence active couvre toute l'application sur une machine**
(toutes les écoles hébergées). Expirée, incohérente ou compromise → **toute
l'application se bloque** (page d'activation pour le superadmin, message
« contactez l'administrateur » pour les autres), y compris le sélecteur d'école.

## Première installation (wizard)

La première installation passe par un assistant en deux parties :

**1. Côté hôte — `setup.bat`** (à lancer sur la machine) :
- vérifie que Docker Desktop est installé et démarré (le démarre au besoin) ;
- lance les conteneurs (`docker compose up -d`) et attend que php soit sain ;
- applique les migrations ;
- génère `APP_INSTALL_ID` dans `.env` s'il manque (identifiant unique de la
  machine) et propose de coller `APP_LICENSE_PUBLIC_KEY` (fournie par
  l'éditeur) ;
- recharge les conteneurs si l'environnement a changé, puis ouvre
  `http://localhost:8000/install`.

**2. Côté web — wizard `/install`** (6 étapes) :
1. Vérifications : PHP + extensions (sodium, pdo_mysql…), connexion MySQL,
   Redis, écriture var/, présence APP_INSTALL_ID / APP_LICENSE_PUBLIC_KEY
   (génération de l'identifiant possible en 1 clic) ;
2. Compte superadmin (créé avec le mot de passe choisi si absent) ;
3. Établissement (créé si absent) ;
4. Année scolaire (créée si absente) ;
5. Protection MySQL : changement du mot de passe root (`ALTER USER` +
   mise à jour de `.env`/`.env.prod` + rechargement PHP-FPM + rollback en cas
   d'échec) — **obligatoire tant que le mot de passe est la valeur par défaut** ;
6. Licence : affiche l'identifiant d'installation et active la clé signée
   (import du fichier `.license` ou génération sur place avec la clé privée).
   **Aucun temps de licence n'est jamais accordé localement** : sans clé
   signée valide, la finalisation est impossible.

La finalisation écrit le marqueur `installed.lock` (racine du projet,
gitignoré) ; `setup.bat` détecte sa création et recharge une dernière fois les
conteneurs.

### Réinstallation (fichier `installed.lock` supprimé)

Toute l'application redirige vers `/install`. Le wizard détecte la base
peuplée et propose :
- **configurer sans rien supprimer**, ou
- **réinitialiser** : TOUTES les données sont supprimées (élèves, notes,
  paiements, écoles…) **sauf le(s) compte(s) superadmin**, après confirmation
  par le mot de passe d'un superadmin actuel.

Après réinitialisation, l'identifiant d'installation (`APP_INSTALL_ID`, dans
`.env`, hors base) **ne change pas** : une réinstallation ne redonne jamais de
temps de licence — la machine doit réactiver une clé signée pour le même
identifiant, et l'éditeur contrôle l'octroi. (Exporter la base, réinstaller et
la réimporter n'apporte rien non plus : la licence signée, bornée par ses
dates, voyage avec la base exportée.)

## Principe de sécurité

- **Signature Ed25519** (ext-sodium, incluse dans PHP ≥ 7.2) : le serveur ne
  connaît que la **clé publique** (`APP_LICENSE_PUBLIC_KEY`) — il vérifie mais
  ne peut pas forger.
- La **clé privée** (seed) vit uniquement chez l'éditeur (machine perso),
  optionnellement chiffrée par passphrase (Argon2id). Elle ne doit JAMAIS être
  stockée sur une machine cliente.
- Le **payload signé** contient tout : `install_id`, `valid_from`,
  `duration_days`, `unlimited` (booléen explicite), `type`. Modifier la base
  (durée, mode illimité, dates) casse la signature → blocage.
- Le payload est lié à l'**identifiant d'installation** (`APP_INSTALL_ID`,
  unique par machine) : une clé émise pour une machine ne vaut pas sur une
  autre.
- **Anti-fraude horloge** : `app_license.last_checked_at` est mis à jour à
  chaque requête ; un retour arrière de la date de la machine hôte bloque
  l'installation (« Date système modifiée »).

## Mise en place sur une installation (machine cliente)

```bash
# 1. Identifiant unique de l'installation (une fois, différent sur chaque machine)
php bin/console license:install-id --generate
# → ajouter APP_INSTALL_ID=INST-XXXX… dans .env.local

# 2. La clé publique : générée UNE fois par l'éditeur (voir ci-dessous),
#    ajouter APP_LICENSE_PUBLIC_KEY=<base64> dans .env.local

# 3. Activer une licence (fichier fourni par l'éditeur)
php bin/console license:activate /chemin/licence-INST-XXXX.license
# ou via le web : page « Licence » → Importer une clé
```

Sans ces valeurs, l'application reste bloquée sur la page d'activation
(comportement fail-closed voulu).

## Chez l'éditeur (machine perso / hors serveur)

```bash
# UNE SEULE FOIS : générer la paire de clés
php bin/console license:keygen --out licence-editeur.key --passphrase
# → la clé publique affichée va dans APP_LICENSE_PUBLIC_KEY de CHAQUE installation
# → conserver licence-editeur.key précieusement (seule capable de signer)

# Générer une clé pour une installation (identifiant visible sur sa page Licence)
php bin/console license:issue INST-XXXX --days 365 --type pro --private-key licence-editeur.key --passphrase --out licence-INST-XXXX.license
# → transmettre le fichier .license à la machine cliente (il ne contient aucun secret)

# Variantes
php bin/console license:issue INST-XXXX --unlimited --private-key ...   # illimitée
php bin/console license:issue INST-XXXX --days 30 --type trial ...      # essai
```

Le fichier de licence ne contient que le payload (public) et sa signature :
**pas besoin de le chiffrer** — la signature garantit son intégrité.

## Sur le serveur installé (génération sur place)

La page « Licence » permet, pour le superadmin (permission `licence.renew`) :

1. **Importer une clé** : fichier `.license` uploadé → vérifié contre la clé
   publique → appliqué.
2. **Générer sur place** : coller la clé privée (jamais stockée) + passphrase +
   durée/illimité + type → la signature produite est vérifiée contre la clé
   publique du serveur avant application.

Même connecté en superadmin web, sans la clé privée il est impossible de
générer une licence valide.

## Commandes

| Commande | Rôle |
|---|---|
| `license:keygen [--out F] [--passphrase]` | Génère la paire de clés (éditeur) |
| `license:install-id [--generate]` | Affiche / génère l'identifiant de l'installation |
| `license:issue <install-id> [--days N\|--unlimited] [--type] [--private-key F] [--out F] [--apply]` | Signe une clé (fichier ou application directe avec `--apply`) |
| `license:activate <fichier.license>` | Applique un fichier de licence sur ce serveur |
| `license:status` | État de la licence de l'installation |
| `license:reissue [--days N\|--unlimited] [--private-key F] [--dry-run]` | Ré-émet la licence d'installation (migration depuis l'ancien modèle par école) |

## Migration depuis l'ancien modèle (par école)

Les licences existantes deviennent « non signées » → blocage jusqu'à
ré-émission. Sur chaque installation migrée :

```bash
php bin/console doctrine:migrations:migrate
php bin/console cache:clear            # + recharger PHP-FPM en prod
php bin/console license:reissue --days 365 --type pro --private-key licence-editeur.key --passphrase
# --dry-run d'abord si besoin ; les anciennes lignes par école sont désactivées.
```

## Déploiement (checklist machine distante)

1. `git pull` puis `composer install` (aucune dépendance nouvelle ; sodium est inclus dans PHP ≥ 7.2).
2. `php bin/console doctrine:migrations:migrate` (ou `doctrine:schema:update --force`).
3. `.env.local` : `APP_LICENSE_PUBLIC_KEY=…` + `APP_INSTALL_ID=…` (générer sur place).
4. Supprimer un éventuel `.env.local.php` périmé (dump Dotenv compilé) s'il ne contient pas les nouvelles variables.
5. `php bin/console cache:clear` + rechargement PHP-FPM (opcache).
6. `php bin/console license:reissue …` avec la clé privée de l'éditeur.

## Affichage du temps restant

- Badge dans la **barre horizontale** (haut de page) : « Licence : X j restants »,
  « Licence illimitée », ou « Licence expirée / invalide » — visible par tous
  les utilisateurs connectés.
- Page **Licence** (sidebar, permission `licence.view`) : état complet, dates,
  barre de progression du temps restant, identifiant d'installation à copier.
