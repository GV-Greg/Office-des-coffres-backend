# Office des Coffres — Backend

> Outil communautaire non officiel pour le jeu [Renaissance Kingdoms](https://www.renaissancekingdoms.com/).
> Ce site n'est pas affilié à Celsius Online, l'éditeur du jeu.

Deux interfaces exposées :
- **Interface d'administration** (Blade) : `odc-admin.creacube.be` — gestion des utilisateurs et personnages
- **API REST** consommée par le frontend Vue.js : `odc-admin.creacube.be/api/v1/`

Dépôt frontend : [Office-des-coffres-vuejs](https://github.com/GV-Greg/Office-des-coffres-vuejs)

---

## Stack technique

| Outil | Version | Rôle |
|---|---|---|
| PHP | 8.4 | Langage — 8.4.27 en prod depuis le 18/11/2026 (avant : 8.2), même version dans le conteneur de dev et en CI |
| Laravel | 13.x | Framework — 12.71 → 13.43 le 18/11/2026 (`chore/laravel-13`) |
| Pest | 4.x | Tests (PHPUnit 12) |
| Laravel Passport | 13.12 | Authentification API (OAuth2 — access + refresh token, « Rester connecté ») |
| Spatie Permission | 6.x | Gestion des rôles et permissions |
| MariaDB | 11.4.13 | Base de données — même moteur en dev, en CI (job `migrations`) et en prod (relevé sur la prod O2Switch le 04/10/2026, `php artisan db:show`). Pilote Laravel : `mysql`, comme en prod |
| Vite | 6.x | Build des assets Blade |

---

## Structure du projet

Voir `docs/ARCHITECTURE.md` (source unique — modèles, routes, contrôleurs, middleware, flux
d'inscription/vérification). `resources/views/{auth,layouts,components,profile}/` : scaffolding
Breeze standard, non modifié.

---

## Déploiement

### Production

Déploiement automatique via **GitHub Actions** sur push `main` :
1. Build des assets Vite (`npm run build`)
2. Envoi vers l'hébergement (`odc-admin.creacube.be`) par l'**action d'envoi du dépôt du frontend**
   (`Office-des-coffres-vuejs`, dossier `.github/actions/deploy-site`), appelée **par son commit complet** : le
   certificat du serveur est **vérifié** et sa clé **épinglée** (connexion chiffrée obligatoire), seuls les fichiers
   modifiés sont envoyés — `vendor/` exclu. Les fichiers suivis et retirés du dépôt sont **supprimés** du serveur
   (un dossier seulement vide) ; un fichier exclu (même envoyé autrefois) ou ajouté à la main reste. Un envoi
   interrompu se rattrape au passage suivant, même si le commit est annulé. Secrets GitHub : `FTP_BACK_SERVER`,
   `FTP_BACK_USERNAME`, `FTP_BACK_PASSWORD`, `FTP_CERT_NAME`. Voir `docs/DECISIONS.md`.

#### Secret `FTP_CERT_NAME`

Le nom que le certificat du serveur porte **aujourd'hui** : celui de la **machine d'hébergement** (le nom que
l'hébergeur donne au serveur du compte, volontairement pas écrit ici), **pas** l'adresse de connexion (secret
`FTP_BACK_SERVER`). **Secret** (une variable s'afficherait dans les journaux publics), à créer dans ce dépôt **et**
dans le frontend, même valeur. Sans lui, le déploiement et la maintenance s'arrêtent avant tout envoi. Quand la
vérification échoue (« Certificat du serveur refusé (CODE) » : le journal public ne donne que le code, jamais
un nom), relever les noms que le certificat porte avec l'outil de lecture de certificats de votre poste, puis
mettre à jour le secret dans les deux dépôts. Un secret qui commence ou finit par un blanc est refusé (message
clair, rien n'est envoyé) : le recopier sans espace. Si un certificat futur porte l'adresse de connexion, elle est essayée la première et le secret
devient inutile.

#### Mettre à jour l'action d'envoi (réépinglage)

Le commit de l'action est écrit **trois fois** (deux dans `deploy.yml`, une dans `maintenance.yml`), toujours le même
(`WorkflowSecurityTest`), avec le commentaire `# front #NNN` (la PR du frontend qui l'a introduit). Dependabot est
ignoré pour elle. Quand le frontend modifie l'action, sa PR le dit et rappelle celle-ci : remplacer les trois
commits par le **commit de fusion** de la PR du frontend. Le job `retard` de `deploy.yml` (sans accès aux
identifiants d'envoi) compare le dossier de l'action au commit épinglé et à la tête de `main` du frontend, puis
avertit sur Discord s'ils diffèrent, **sans bloquer**. Ne pas renommer le dépôt du frontend (GitHub ne redirige pas
les actions) ; s'il passait en privé, ouvrir l'accès à ses actions dans ses réglages.

**Mode maintenance** (18/11/2026) : le déploiement **ferme l'Office** (l'API répond 503 `maintenance`, le site des
joueurs affiche sa page) juste avant l'envoi et le **rouvre** juste après — sans SSH, `scripts/maintenance.sh`
dépose/retire `storage/framework/down` directement sur le serveur, après avoir vérifié le certificat (clé épinglée,
étape `Vérifier le certificat du serveur`, avant toute fermeture : un certificat refusé laisse l'Office ouvert).
Un échec de lecture de l'état n'est jamais lu comme « open » (état inconnu, arrêt). Il exige le secret GitHub **`MAINTENANCE_SECRET`** (32 caractères
minimum, `[A-Za-z0-9_-]`) : absent, le déploiement part sans maintenance, avec un avertissement. Un Office **déjà
fermé** à l'arrivée le **reste** (pour essayer une mise à jour avant d'ouvrir) : workflow **Maintenance**
(`workflow_dispatch`, `down` puis `up`). Un envoi en échec laisse l'Office fermé. Bypass : `/{secret}` sur l'API
(panneau Blade ; mécanisme de Laravel, le secret y est dans l'adresse) ; sur le site des joueurs, le secret **se tape**
dans le champ « Accès administrateur » de la page de maintenance (plus d'adresse `/maintenance/{secret}` depuis le
06/12/2026 : elle ne lit rien). Détail : `docs/ARCHITECTURE.md`.

Après chaque déploiement, lancer manuellement en SSH (PHP 8.4 en prod) :
```bash
cd <chemin du backend sur l'hébergement>
composer install --no-dev --optimize-autoloader
php artisan migrate
php artisan config:cache
php artisan route:cache
php artisan view:clear
```
- **`vendor/` n'est jamais déployé** : toute modification de `composer.lock` — **y compris chaque montée Dependabot**
  (ex. `laravel/framework` 12.71.0, resté inactif en prod du 17 au 18/11/2026) — reste sans effet tant que ce
  `composer install` n'est pas relancé. Sous PHP 8.2 l'extension `sodium` manquait (d'où l'ancien drapeau
  `--ignore-platform-req=ext-sodium`) ; **sous PHP 8.4 elle est présente** (vérifié en SSH le 18/11/2026) : le drapeau n'est plus nécessaire.
- **La configuration et les routes sont en cache** : une modification d'un `config/*.php` ou du `.env`, ou une **route
  ajoutée**, reste sans effet (route en **404**) jusqu'à `config:cache` / `route:cache`. Un NOUVEAU fichier `config/*.php`
  est absent du cache (`config('x.y')` vaut `null`) : voir `CLAUDE.md`, « Pièges de prod ».
- **Vérifier** : `composer show | grep -E "^(laravel/framework|monolog/monolog) "` à comparer à `composer.lock`
  (`composer show` n'accepte qu'un paquet à la fois sans `grep`), puis une sonde `curl` sur `/api/v1/map` (200) et sur une
  route protégée en JSON (`-H "Accept: application/json"`, 401 attendu sans jeton, jamais 404).

**Une seule fois** (première mise en place de Passport, ou si les clés ou le secret du client OAuth
doivent être régénérés) — génère les clés et les écrit dans `.env` sans jamais afficher la clé
privée dans le terminal. Les lignes sont **remplacées**, jamais ajoutées en double ; la base n'est
**pas** vidée. Régénérer les clés invalide les jetons d'accès en cours.
```bash
cd /chemin/vers/le/déploiement/back
cp -p .env ~/env-avant-passport && chmod 600 ~/env-avant-passport   # contient les secrets

openssl genrsa -out /tmp/oauth-private.key 4096
openssl rsa -in /tmp/oauth-private.key -pubout -out /tmp/oauth-public.key
PRIV=$(awk 'BEGIN{ORS="\\n"}1' /tmp/oauth-private.key)
PUB=$(awk 'BEGIN{ORS="\\n"}1' /tmp/oauth-public.key)
sed -i -E '/^PASSPORT_(PRIVATE_KEY|PUBLIC_KEY|PASSWORD_CLIENT_SECRET)=/d' .env
sed -i -e '$a\' .env   # garantit un retour à la ligne final
printf 'PASSPORT_PRIVATE_KEY="%s"\n' "$PRIV" >> .env
printf 'PASSPORT_PUBLIC_KEY="%s"\n' "$PUB" >> .env
rm /tmp/oauth-private.key /tmp/oauth-public.key

echo "PASSPORT_PASSWORD_CLIENT_SECRET=$(openssl rand -base64 30)" >> .env
# L'identifiant du client est conservé s'il existe : un nouveau laisserait l'ancien client actif.
if ! grep -q '^PASSPORT_PASSWORD_CLIENT_ID=.' .env; then
  sed -i '/^PASSPORT_PASSWORD_CLIENT_ID=/d' .env
  echo "PASSPORT_PASSWORD_CLIENT_ID=$(uuidgen)" >> .env
fi

php artisan config:cache   # AVANT le seeder, qui lit la configuration
php artisan db:seed --class=PassportClientSeeder --force   # crée ou met à jour le client OAuth
```
**Format attendu** : le PEM tient sur **une seule ligne**, sauts de ligne réels remplacés par des
`\n` littéraux (`config/passport.php` fait `str_replace('\\n', "\n", ...)` à la lecture) — **pas**
de base64. Contrôle : `grep -c '^PASSPORT_' .env` doit retourner 4. Une fois la connexion vérifiée
sur le site, supprimer la copie (`rm ~/env-avant-passport`).

⚠️ En production, les commandes qui détruisent des données (`migrate:fresh`, `migrate:refresh`,
`migrate:reset`, `migrate:rollback`, `db:wipe`) sont **refusées**, `--force` compris
(`AppServiceProvider`).

### Développement local

**Laravel Boost** (18/11/2026, `laravel/boost` en `require-dev` : absent de la prod, `composer install --no-dev` l'ignore) — serveur MCP
de Laravel pour les assistants de code (schéma de la base, journaux, documentation, dernière erreur…). PHP n'existe que dans le
conteneur : le serveur se déclare donc **par Docker**, pas par `php artisan boost:mcp` seul :
`claude mcp add -s local -t stdio laravel-boost -- docker exec -i atelier-odc-backend php artisan boost:mcp` (conteneur `atelier-odc-backend` démarré).
`boost.json` ne retient que le volet MCP (`php artisan boost:install --mcp`) : ni fichier de consignes (`CLAUDE.md`, `AGENTS.md`),
ni skills dans le dépôt.

Via Docker (`docker-compose.dev.yml` à la racine du workspace, conteneurs `atelier-odc-backend` +
`atelier-odc-db`) — PHP/Composer ne sont généralement pas installés sur l'hôte :

```bash
docker compose -f ../docker-compose.dev.yml up -d db backend
docker exec atelier-odc-backend composer install
docker exec atelier-odc-backend sh -c '[ -f .env ] || cp .env.example .env'   # jamais par-dessus un .env existant
docker exec -e APP_ENV=local atelier-odc-backend php artisan key:generate     # première installation seulement ; `.env.example` dit APP_ENV=production, où la commande est refusée
docker exec atelier-odc-backend php artisan migrate
```

⚠️ **Poste déjà installé : ne recopier ni `.env.example` sur `.env`, ni relancer `key:generate`.**
`MODULE_DATA_KEY` chiffre les données de module (relevés, inventaires, activités…) : un `.env` écrasé
sans copie de cette clé rend les données déjà chiffrées de la base **définitivement illisibles**. Gardez
une copie du `.env` hors du dépôt avant toute manipulation, puis vérifiez avec
`docker exec atelier-odc-backend php artisan module-data:check`.

Le démarrage du conteneur (`docker-entrypoint.sh`) lance `composer install` si `vendor/` est absent ;
s'il échoue (réseau, `composer.lock`), le conteneur s'arrête avec un message : il ne bascule **jamais**
sur `composer update`, qui réécrirait `composer.lock`.

Les assets Vite (`resources/js`, `resources/sass`) doivent être compilés **depuis l'hôte**
(Node n'est pas installé dans le conteneur `atelier-odc-backend`) :

```bash
npm install
npm run build   # ou npm run dev pour le live-reload — nécessite Node sur l'hôte
```

**Aperçu d'un email sans l'envoyer** — `gen_proposals.php` (racine du backend, **ignoré par git**, local
seulement) génère trois variantes HTML de l'email de décision d'un mandat de maire (décision en gras,
encadrée, ou en badge de statut) pour en comparer la mise en forme. Il **supprime puis recrée** l'utilisateur
`preview_proposals@example.com` (personnage, mandat approuvé) dans la base de dev, et écrit
`storage/app/proposal_{c_gras,a_encadre,b_badge}.html`, à ouvrir dans un navigateur. Il sert de modèle pour
prévisualiser tout autre email : changer le tableau de lignes et le gabarit passé à `buildMail()`.

```bash
docker exec atelier-odc-backend php artisan tinker --execute="include 'gen_proposals.php';"
```

---

## Variables d'environnement (`.env`)

Copier `.env.example` et renseigner les valeurs :

```
APP_KEY=
DB_DATABASE=
DB_USERNAME=
DB_PASSWORD=

MAIL_MAILER=
MAIL_HOST=
MAIL_PORT=
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=

FRONTEND_URL=

SEEDER_SUPER_ADMIN_EMAIL=
SEEDER_SUPER_ADMIN_PASSWORD=

PASSPORT_PASSWORD_CLIENT_ID=
PASSPORT_PASSWORD_CLIENT_SECRET=
PASSPORT_PRIVATE_KEY=
PASSPORT_PUBLIC_KEY=

DISCORD_TECH_WEBHOOK_URL=

SWEET_ALERT_ALWAYS_LOAD_JS=true
```

`PASSPORT_PASSWORD_CLIENT_ID`/`_SECRET` : identifiants du client OAuth interne utilisé par
`AuthController` pour émettre les tokens de connexion (`PassportClientSeeder` : en développement,
rejoué à chaque `migrate:fresh --seed` ; en production, voir « Une seule fois » ci-dessus). `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` : clés de chiffrement
Passport en variables d'environnement plutôt qu'en fichiers `storage/oauth-*.key` — évite un
problème de permissions sous WSL/DrvFs en dev, rien à déposer en plus de `.env` en prod. Voir
`docs/DECISIONS.md` pour le détail, et la commande de génération ci-dessous.

`DISCORD_TECH_WEBHOOK_URL` : webhook du salon Discord où sont signalés le début et la fin des
maintenances annoncées (page d'administration « Annonces »). Il vaut un mot de passe ; vide, rien
n'est envoyé. Nécessite le planificateur (`schedule:run` chaque minute) ; vérification :
`php artisan announcements:discord-test`.

`SWEET_ALERT_ALWAYS_LOAD_JS` : le package `realrashid/sweet-alert` ne charge son JS que si
un flash de session (`alert.config`/`alert.delete`) est présent — à `true`, il est chargé sur
toute page, nécessaire pour les popups de confirmation Valider/Invalider du dashboard.

`FRONTEND_URL` : URL du frontend Vue, utilisée par `AuthController::verifyEmail()` pour
rediriger après validation du lien de vérification signé (`?token=...` ou `?error=invalid`).
En local : `http://localhost:5001`.

En local (`.env` de dev), `MAIL_MAILER=log` : les emails (dont celui de vérification) ne
sont pas réellement envoyés, ils sont écrits dans `storage/logs/laravel.log` — récupérer le
lien signé `verify-email` depuis ce fichier pour tester le flux de bout en bout sans SMTP.

---

## Routes API

Préfixe : `/api/v1/`

| Méthode | Route | Auth | Description |
|---|---|---|---|
| POST | `/auth/register` | Non | Inscription (email + mot de passe uniquement, envoie l'email de vérification) |
| POST | `/auth/login` | Non | Connexion par email — bloque (403) si l'email n'est pas vérifié, sinon émet un couple access/refresh token (`remember_me` optionnel) |
| POST | `/auth/refresh` | Non (le `refresh_token` fait foi) | Renouvelle le couple access/refresh token |
| POST | `/auth/resend-verification` | Non | Renvoie l'email de vérification (`throttle:6,1`) |
| GET | `/auth/verify-email/{id}/{hash}` | Signé | Valide le lien reçu par email, émet un access token (sans refresh), redirige vers `FRONTEND_URL` |
| POST | `/auth/logout` | Oui | Déconnexion — révoque l'access token courant et son refresh token |
| GET | `/auth/me` | Oui | Profil utilisateur (avec la liste de ses personnages) |
| GET | `/characters` | Oui | Liste des personnages du compte connecté (avec ville/province/royaume) |
| POST | `/characters` | Oui | Crée un personnage (pseudo + ville obligatoires) |
| PATCH | `/characters/{id}` | Oui | Change la ville d'un personnage (le sien uniquement, 404 sinon) — repasse `is_validated` à `false` et `pending_residence_change` à `true` |
| GET | `/map` | Non | Arbre royaumes → provinces → villes (sélecteur de ville) |
| GET | `/announcements/current` | Non | Annonce du site en cours (maintenance à venir), FR et EN, `{quand}` déjà remplacé — bandeau de l'accueil ; `announcement: null` s'il n'y en a pas |

Un compte peut avoir plusieurs personnages, chacun validé individuellement via le dashboard
admin (`characters.validate`) — la connexion n'est plus bloquée par un personnage non validé,
seul l'email doit être vérifié.

---

## Routes admin (Blade)

| Méthode | Route | Auth | Description |
|---|---|---|---|
| GET | `/dashboard` | rôle `admin` | Tableau de bord (personnages, valider/invalider) |
| GET | `/users` | rôle `admin` | Tous les comptes, recherche par email ou pseudo de personnage, colonnes email vérifié + personnage(s) |
| DELETE | `/users/{user}` | rôle `admin` | Supprimer un utilisateur |
| PATCH | `/characters/{character}/validate` | rôle `admin` | Bascule `is_validated` |
| GET/POST/PUT/PATCH/DELETE | `/announcements` | rôle `admin` | Annonces du site : créer (date précise ou période, visibilité), modifier, retirer/remettre, supprimer |
| GET/PATCH | `/profile` | connecté | Profil de l'admin connecté |

`dashboard`, `users`, `users.destroy` et `characters.validate` nécessitent le rôle Spatie
`admin` (middleware `role:admin`) en plus de `auth`+`verified`. Pour attribuer ce rôle à un
compte :
```bash
docker exec atelier-odc-backend php artisan tinker --execute="
\App\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
\App\Models\User::where('email', 'ton@email.com')->first()->assignRole('admin');
"
```
`UserSeeder` l'attribue automatiquement au compte `SEEDER_SUPER_ADMIN_EMAIL`.

---

## Base de données

**MariaDB 11.4.13** — base `office-des-coffres` (`utf8mb4_unicode_ci`). Version de prod relevée le
04/10/2026 : à revérifier à chaque accès au serveur — si O2Switch change de version, l'image du dev
(`docker-compose.dev.yml`) et celle de la CI (`.github/workflows/tests.yml`) suivent. Avant le
04/10/2026, le dev tournait en MySQL 5.7 : `council_office_periods` en garde des colonnes `dateTime`
(MySQL 5.7 refusait un second `timestamp` NOT NULL ; MariaDB 11.4 l'accepte).

| Table | Description |
|---|---|
| `users` | Comptes utilisateurs |
| `characters` | Personnages liés aux utilisateurs (`city_id` obligatoire à la création, `pending_residence_change` distingue "en attente : nouveau" de "en attente : changement de résidence") |
| `rk_kingdoms` / `rk_provinces` / `rk_cities` | Géographie du jeu (seedées via `MapSeeder`) |
| `site_announcements` | Annonces du site (maintenance à venir) : message FR/EN, échéance précise ou en période, visibilité. Aucun lien vers un compte |
| `roles` / `permissions` | RBAC Spatie |
| `model_has_roles` / `model_has_permissions` / `role_has_permissions` | Pivots Spatie |

---

## Tests

```bash
docker exec atelier-odc-backend composer pest              # Tous les tests, one-shot
docker exec atelier-odc-backend composer test:auth         # Un domaine ciblé — voir docs/TESTS.md
docker exec atelier-odc-backend ./vendor/bin/pint --test    # Vérifier le style (sans corriger)
docker exec atelier-odc-backend ./vendor/bin/pint           # Corriger le style
```

Base SQLite in-memory configurée dans `phpunit.xml`. Attention : `CharacterFactory` utilise `RAND()` (MySQL/MariaDB) — passer `'city_id' => null` explicitement dans les factories de test.

Le décompte s'affiche à la fin de `php artisan test` et dans la CI : il n'est **plus recopié ici** (source de presque tous les conflits entre PR ; `scripts/docs-sync-check.sh` refuse sa réapparition). Suite répartie par domaine (`Feature/Security/{CustomsAccessTest,CustomsProvinceTest,CustomsReportsTest,CustomsWatchlistTest,CustomsRemovePseudoTest}`, `Unit/CustomsPseudoTest`, `Feature/Enforcement/SecurityNotConsultableTest`, `Feature/Security/{CustomsOfficersTest,CustomsAdminTest}`, `Feature/Announcements/AnnouncementsTest`, `Feature/Maintenance/MaintenanceModeTest`, `Feature/AdminNotifications/AdminNotificationsTest`, `Feature/ItemIcons/{ItemIconsTest,ItemIconRefTest,ItemIconRefMigrationTest,ItemIconImportTest,ItemIconLookupTest}`, `Feature/Anim/{DecodeWorkflowTest,DecodeActivityApiTest,DecodeAnonymousApiTest,DecodeExporterTest,CloseInactiveTest,PurgeClosedTest,AnimAdminTest}`, `Unit/Anim/{DecodeScoringTest,DecodeSlugTest}`, `Feature/Mines/{MinePriceTest,MineReportSchemaTest,MineRegistryWriteTest,MineRegistryReadTest,MineRedateTest}`, `Feature/Inventory/{InventorySettingsTest,ProvinceInventoryTest,InventoryReservesTest}`, `Feature/Enforcement/InventoryNotConsultableTest`, `Feature/Api/{AuthTest,CharacterControllerTest,CorsTest,LastSeenTest,MapTest,RateLimitTest,RejectedTokenReportingTest}`,
`Feature/Mandates/{RealignOfficeStartsTest,MandateAdminTest,MandateApiErrorsTest,MandateApiTest,ProvinceHistoryApiTest,MandateAuthorityTest,MandateLanguageTest,MandateOfficeTest,MandateScheduleTest}`,
`Feature/Policy/{AccountPurgeTest,PolicyNotifyTest,PruneLogsTest}`, `Feature/Mail/EmailLayoutTest`, `Feature/Auth/*`, `Feature/{DashboardTest,ProfileTest}`,
`Feature/Enforcement/{LoggingRetentionTest,UserDataLifecycleTest}`, `Feature/ModuleDataEncryptionTest`,
`Unit/Enforcement/{AdminIconsTest,AdminRobotsTest,CookieUsageTest,DeployExcludeTest,HtaccessCanonicalOriginTest}`) —
scripts et découpage détaillés dans `docs/TESTS.md`.

---

## Conventions

Voir `CLAUDE.md` à la racine du workspace (source unique) et `admin/strategies/git.md` pour le
nommage de branche.
