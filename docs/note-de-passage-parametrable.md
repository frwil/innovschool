# Note de passage des bulletins paramétrable (école/année + classe)

Objectif : ne plus saisir la note de passage à chaque impression de bulletins.
Elle est définie une fois par un superadmin, au niveau école/année et/ou
école/année/classe, et résolue automatiquement : classe → école/année → exigée
à l'impression si aucun des deux n'est défini. Pas d'override ponctuel dans le
formulaire des bulletins.

## Décisions validées

- `passingGrade` de la migration d'année prend par défaut la note de passage
  configurée (niveau école/année de la période source), mais reste modifiable.
- Pas d'override ponctuel à l'impression : si la note n'est définie ni au niveau
  de la classe ni au niveau école/année, le système bloque avec un message clair.
- Option « Vide » au niveau classe = suppression de l'override (retour à
  l'héritage école/année).
- Valeurs autorisées : 10 à 14 (comme le select actuel du formulaire bulletins).

## 1. Modèle de données

- **Nouvelle entité `SchoolPeriodSettings`** (`school_period_settings`) :
  - `school` (ManyToOne, CASCADE), `period` (ManyToOne, CASCADE),
    `passingNote` (`?int` nullable — null = non défini)
  - Unicité `(school_id, period_id)` : une ligne par école et par année.
  - Pas de valeur par défaut : absence de ligne **ou** valeur null = non défini.
- **`SchoolClassPeriod`** : champ nullable `passingNote` (`?int`), null = hérite
  du niveau école/année. Table déjà scopée école × année × occurrence :
  l'indépendance entre années est structurelle.
- Une seule migration Doctrine (idempotente, style des migrations récentes).

## 2. Service de résolution

`src/Service/PassingNoteResolver.php` :

```php
resolveForClass(SchoolClassPeriod $scp): ?int
// 1. $scp->getPassingNote()
// 2. SchoolPeriodSettings(school: $scp->getSchool(), period: $scp->getPeriod())?->getPassingNote()
// 3. null

requireForClass(SchoolClassPeriod $scp): int
// InvalidArgumentException si null : « La note de passage n'est définie ni
// pour cette classe, ni pour l'école/année. »
```

Résolution à partir du `SchoolClassPeriod` (sa propre école/période), pas du
contexte de session — nécessaire pour le worker asynchrone, plus sûr partout.

## 3. Routes bulletins — résolution serveur (plus jamais la query)

- `BulletinRequestDTO` : supprimer `passNote` et son parsing (défaut silencieux
  à 10 aujourd'hui).
- `BulletinController::showBulletin` (frame) : résolution via
  `requireForClass()` ; échec → InvalidArgumentException (flash existant).
- `BulletinController::generateIndividualPdf` et `generateAllBulletinsAsync` :
  `BulletinGenerationService` résout lui-même ; suppression des
  `$dto->passNote ?? 10`.
- `GenerateAllBulletinsPdfMessage` : supprimer `passNote` du message ;
  le handler résout depuis `classId` (school/period déjà dans le message) ;
  si null → tâche en échec avec message clair (pas de crash silencieux).
- `BulletinGenerator::generateBulletinA` inchangé (paramètre interne conservé).
- Contrôle final : `grep -r notePass src templates` ne doit plus rien trouver
  côté requête.

## 4. Formulaire bulletins (front)

- `bulletin.index.html.twig` : supprimer le `<select id="notePass">` et toutes
  ses références JS (lignes 100-113, 395, 408, 911, 914, 951, 987, 1010, 1021).
- Nouvelle route AJAX `GET /bulletin/passing-note?classId=X` (perm
  `bulletins.view`) → `{ "value": 12, "source": "class" | "school" }` ou
  `{ "value": null }`.
- Au choix de la classe :
  - défini → badge readonly « Note de passage : 12/20 — définie au niveau de
    la classe » (ou « …de l'école (année 2024/2025) ») ;
  - non défini → boutons bloqués : « La note de passage n'est pas définie pour
    cette classe ni pour l'école/année. Contactez un administrateur. »
- Les URLs de print ne portent plus de `notePass`.

## 5. Paramétrage — superadmin uniquement

- **Niveau classe** : `SchoolClassPeriodController::edit` +
  `school_class/edit.html.twig` — select *Hériter de l'école/année* / 10-14.
  Rendu et traitement réservés à `ROLE_SUPER_ADMIN` (check en corps de méthode,
  comme `SchoolController.php:162`).
- **Niveau école/année** : `SchoolController::edit` + `school/edit.html.twig` —
  bloc réservé `ROLE_SUPER_ADMIN` : select période (toutes) + select note
  (Vide / 10-14). Sauvegarde = upsert `SchoolPeriodSettings(school, period)` ;
  « Vide » = suppression de la ligne. La période n'est pas celle de la session :
  un superadmin peut ajuster une année passée sans toucher aux autres.

## 6. Migration d'année

- **Copie classe → classe** : `SchoolYearMigrationService::cloneClasses`
  (ligne ~1557) — `setPassingNote($scp->getPassingNote())` à la création.
  Classes cibles réutilisées : non touchées (idempotence, pas d'écrasement).
- **Copie école/année → école/année** : dans `startMigration`, copier
  `SchoolPeriodSettings` source → target si absent côté target.
- **Défaut du `passing_grade`** : `SchoolYearMigrationController::index` passe
  une map `periodId => passingNote` au template ; JS : au changement de période
  source, l'input prend la valeur mappée (sinon 10). Garde serveur dans
  `start` : si champ absent, défaut = réglage de la période source ?? 10.
  Champ toujours librement modifiable.

## 7. Déploiement (machines distantes)

- Machine 2 (base séparée) : `doctrine:schema:update --force` après le pull,
  puis `cache:clear` + reload PHP-FPM (prod, opcache).
- Machine 115 : pas de table de migrations — `schema:update` manuel, relancer
  nginx au besoin.
- Déployer les deux côtés en même temps (colonne manquante = 500 sur les
  bulletins).

## 8. Ordre de réalisation

1. ✅ Migration Doctrine + entités (`SchoolPeriodSettings`, champ sur
   `SchoolClassPeriod`)
2. ✅ `PassingNoteResolver`
3. ✅ Paramétrage classe + école (superadmin)
4. ✅ Routes bulletins + DTO + message/handler (résolution serveur)
5. ✅ Formulaire bulletins (AJAX + blocage) — en dernier, pour ne pas casser
   l'impression pendant le développement
6. ✅ Migration d'année (copie + défaut du `passing_grade`) — voir section 6
