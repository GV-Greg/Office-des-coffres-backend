# Architecture technique — Backend (Laravel 13)

> Référence structurelle chargée automatiquement (voir `CLAUDE.md` racine). Mise à jour :
> 17/12/2026. Vérifier le code avant de citer un détail précis si ce fichier date de plus de
> quelques semaines.

Laravel 13 (PHP 8.4) + Passport (OAuth2) + Spatie Permission + MariaDB 11.4.13. Hébergement
mutualisé O2Switch (cPanel, déploiement FTPS via GitHub Actions).

## Modèles & relations

`User` → hasMany `Character` (cascade SQL) → hasMany `CouncilMandate` (cascade). `Kingdom` →
hasMany `Province` → hasMany `City`. `CouncilMandate` → hasMany `CouncilOfficePeriod` (cascade).
`AnimDecodeActivity` → hasMany `AnimDecodeSecret` → hasMany `AnimDecodeProposal` (cascades).
`AnimRewardsGrid` → hasMany `AnimRewardsList` (cascade). `MineReport` → belongsTo `Province`,
`Character` (nullable). `ProvinceMinePrice` → belongsTo `Province`, `Character` (nullable).
`SiteAnnouncement` — aucune FK vers un compte.

## Schéma de la base

| Table | Rôle | Catégorie |
|---|---|---|
| `users` | email, password, `pending_email`, `last_seen_at`, `deletion_notice_sent_at` | A |
| `characters` | pseudo, `city_id`, `is_validated`, `pending_residence_change` | A |
| `council_mandates` | mandat mayoral ou de conseiller | A |
| `council_office_periods` | titre de poste, période | A |
| `office_history_archive` | survit à la suppression (pseudo texte, lieu texte+id, titre clé) | D |
| `mine_reports` | relevé des mines (`active` 1/NULL), payload chiffré, `character_id` nullable | C |
| `province_mine_prices` | prix par province et date d'effet, `character_id` nullable | C |
| `province_livestock_settings` | espèces élevées dans la province (Livre des naissances), sans lien vers un personnage | — |
| `province_feed_prices` | prix de la nourriture du cheptel par date d'effet, auteurs nullables | C |
| `livestock_births` | naissances, payload chiffré, retrait daté (jamais effacée), `character_id` nullable | C |
| `finance_reports` | bilans financiers d'un jour (Registre financier), payload chiffré, ajout seul (`active` 1/NULL, `replaced_by_id`), `character_id` nullable | C |
| `character_inventory_settings` | réglages + dernier inventaire collé, chiffré | A |
| `city_inventory_settings` | idem ville, `updated_by_character_id` nullable | C |
| `province_inventory_settings` | réglages province, `updated_by_character_id` nullable | C |
| `character_inventory_reserves` | réserves du personnage (Bilan des stocks), payload chiffré | A |
| `city_inventory_reserves` / `province_inventory_reserves` | réserves d'une ville / d'une province, payload chiffré, **aucun lien vers un compte** | poste |
| `province_inventory_snapshots` | historique collages commissaire commerce, chiffré, `active` 1/NULL | C |
| `city_inventory_snapshots` | historique collages du maire (registre des stocks, 20/11), jumeau de la province, `office_key` = `mayor` | C |
| `customs_officers` | douaniers (module Sécurité) : demande opt-in puis accès, `active` 1/NULL, décideur et niveau tracés | A |
| `province_security_settings` | réglages de sécurité de la province (durée d'inactivité du douanier), `updated_by_character_id` nullable | C |
| `customs_reports` | bilans de défense (Registre de douane) : un par ville et par jour du jeu, `active` 1/NULL, payload chiffré (brut + analyse par section), `character_id` nullable | C |
| `customs_watchlist_entries` | listes rouge/verte d'une province, pseudo et raison chiffrés, `added_on`, `added_by_character_id` nullable ; un retrait supprime la ligne | C |
| `anim_activity_types` | référentiel (`key`, `is_active`, `parent_id` : vide pour une entrée de menu, sinon l'entrée dont la ligne dépend) | — |
| `anim_carrousel_competitions` | compétition du Carrousel (toujours avec un compte), slug unique figé, lieu à un, deux ou trois niveaux, décor en texte brut, `status` `open`/`closed` ; rien de chiffré, nom de l'organisateur jamais recopié | C (close par `AccountDeletion`, puis `character_id` vidé) |
| `anim_decode_activities` | activité Décode (privée ou sans compte), slug unique, lieu obligatoire | A (privé) / hors taxinomie (sans compte) |
| `anim_decode_secrets` | coffre, `code` chiffré | suit l'activité |
| `anim_decode_proposals` | proposition, `character_name` texte libre | suit l'activité |
| `anim_rewards_grids` | grille des lots, slug unique, lieu obligatoire | A (privé) / hors taxinomie (sans compte) |
| `anim_rewards_lists` | lots de la grille | suit la grille |
| `item_icons` | noms d'un item (français et anglais, singulier et pluriel) → `icon_ref`, référence de son image chez Celsius Online | hors taxinomie |
| `policy_notifications` | une ligne par entrée du journal de la politique, écrite une fois TOUS les comptes servis | hors taxinomie |
| `policy_notification_recipients` | une ligne par entrée et par compte servi (réservée avant l'envoi, confirmée après) ; **effacée 30 jours après la clôture de l'entrée** par `policy:prune-recipients` | A |
| `site_announcements` | message FR/EN + échéance + visibilité + suivi des messages Discord | hors taxinomie |

**Catégories RGPD** : A = portante (cascade), B = pas utilisée, C = communautaire (nullOnDelete), D = archive pseudonymisée.

## Origine canonique

API : `CANONICAL_ORIGIN` (`.env`, une seule valeur, le domaine `https://` sans slash final).
`VerifyCanonicalOrigin` (groupe `api`) : vérifie `Origin` **ou** `Referer` contre la valeur
configurée ; 403 si aucun ne correspond. ⚠️ Le middleware **lit le header brut**, pas la config
CORS — CORS autorise le préflight, l'origine canonique autorise la requête réelle. Sonde prod
dans `deploy.yml`.

## Routes

### API (`/api/v1`)

| Verbe | Chemin | Contrôleur | Auth | Notes |
|---|---|---|---|---|
| POST | `auth/register` | AuthController@register | — | email+password, envoie vérification |
| GET | `auth/verify-email/{id}/{hash}` | AuthController@verifyEmail | signé | marque vérifié, token, redirige FRONTEND_URL |
| POST | `auth/resend-verification` | AuthController@resendVerification | — | réponse toujours identique ; recherche du compte et envoi **après la réponse** (`defer()`) ; `throttle:6,1` |
| POST | `maintenance/bypass` | MaintenanceBypassController@store | — | secret de maintenance contre cookie natif ; joignable en maintenance ; 422 unique ; `throttle:maintenance-bypass` ; voir « Mode maintenance » |
| POST | `auth/forgot-password` | PasswordResetController@forgot | — | réponse **toujours identique** (pas d'oracle) ; `throttle:password-reset` (3/min par adresse, 10/h par IP) ; voir « Mot de passe oublié » |
| POST | `auth/reset-password` | PasswordResetController@reset | — | jeton+email+nouveau mot de passe ; **une seule** réponse 422 `invalid_token` ; `throttle:password-reset-confirm` (10/min par IP) |
| POST | `auth/login` | AuthController@login | — | par **email**, 403 si non vérifié |
| POST | `auth/refresh` | AuthController@refresh | — | renouvelle access+refresh |
| POST | `auth/logout` | AuthController@logout | api | révoque token courant+refresh |
| GET | `auth/me` | AuthController@me | api | renvoie `user.characters` |
| PATCH | `auth/account/email` | AuthController@updateEmail | api | stocke `pending_email`, envoie vérification |
| GET | `auth/account/email/verify/{id}/{hash}` | AuthController@confirmEmailChange | signé | applique, notifie ancienne, révoque tous tokens |
| PATCH | `auth/account/password` | AuthController@updatePassword | api | vérifie actuel, révoque sauf courant |
| DELETE | `auth/account` | AuthController@destroyAccount | api | art. 17, exige mot de passe |
| GET | `auth/account/export`, `auth/account/export/pdf` | AuthController@exportAccount, @exportAccountPdf | api | art. 20 et 15 RGPD ; voir « Export des données » |
| GET | `characters` | CharacterController@index | api | personnages du compte |
| POST | `characters` | CharacterController@store | api | pseudo + city_id |
| PATCH | `characters/{id}` | CharacterController@update | api | changement de ville → revalidation |
| PATCH | `admin/characters/{id}/pseudo` | AdminCharacterController@updatePseudo | api, role:admin | |
| GET | `map` | MapController@index | — | arbre complet, cache `MapTree` 7j |
| GET/POST/PUT/DELETE | `characters/{id}/mandates`, `mandates/*`, `council-offices` | MandateController | api (sauf GET offices) | voir « Mandats » |
| POST | `characters/{id}/mine-reports` | MineReportController@store | api | voir « Registre des mines » |
| GET | `characters/{id}/mine-registry` | MineRegistryController@index | api | lecture registre |
| GET | `characters/{id}/mine-registry/mandates/{mandate}` | MineReportController@mandate | api | bilans de mandat **passés** (ou en cours), lecture seule, relevés fenêtrés ; 403 `mine_not_reader` ; voir « Registre — bilans de mandat passés » |
| GET/POST/DELETE/PUT | `characters/{id}/customs`, `characters/{id}/customs/settings`, `customs-officers/{id}/{approve,reject,revoke}` | CustomsController | api | douaniers, voir « Sécurité — douaniers » |
| GET/POST | `characters/{id}/customs-access`, `characters/{id}/customs-reports` | CustomsReportController | api | Registre de douane : droits, jours, bilan du jour, saisie ; voir « Registre de douane » |
| GET/POST/PUT/DELETE | `characters/{id}/customs-lists`, `characters/{id}/customs-lists/{entry}` | CustomsListController | api | listes rouge/verte |
| POST | `characters/{id}/customs-preview` | CustomsReportController@preview | api | Relevé unique : couleurs des pseudos collés + guet du dernier bilan de la ville, **sans rien enregistrer** ; `throttle:30,1` |
| GET | `characters/{id}/customs-province` | CustomsReportController@province | api | Vue d'ensemble de la province (PR 5) : couverture par ville (avec la liste des habitants, les arrivées et départs en pseudos) + marques, groupes et armées fusionnés, **lecture seule**, 403 `province_not_readable` sous deux villes lisibles, `?date=` = situation au jour D ; `throttle:30,1` |
| GET/POST/PUT | `provinces/{id}/mine-prices` | MinePriceController | api | voir « Prix des mines » |
| GET/PUT | `characters/{id}/inventory-settings/*` | InventoryController | api | 3 niveaux, version |
| GET/PUT | `characters/{id}/inventory/*` | InventoryController | api | texte collé |
| GET/POST | `characters/{id}/inventory/province` | InventoryController | api | historique province ; POST : 409 `registry_needs_confirmation` puis `confirm_replace` |
| GET/POST | `characters/{id}/inventory/city/registry` | InventoryController | api | historique ville (maire seul), même contrat |
| GET | `characters/{id}/inventory-scopes` | InventoryController | api | niveaux accessibles, `reserves: true` |
| GET/POST | `characters/{id}/inventory-reserves/{niveau}` | InventoryReserveController | api | liste ; création. Jamais de suppression |
| PUT | `characters/{id}/inventory-reserves/{niveau}/{réserve}` | InventoryReserveController | api | nom, objets, état ; à version (409 + liste à jour) |
| POST | `characters/{id}/inventory-settings/personal/copy` | InventoryController | api | copie entre persos même compte |
| GET | `anim/activity-types` | AnimController | — | types actifs |
| GET | `anim/decode-activities/{slug}` | DecodeController | — | page publique |
| GET | `anim/decode-slug` | DecodeController | — | aperçu et dispo |
| POST | `anim/decode-manage` | DecodeController | — | création sans compte |
| POST | `anim/decode-manage/{slug}/*` | DecodeController | — | gestion sans compte (mot de passe dans le corps) |
| GET/POST/DELETE | `characters/{id}/decode-activities`, `decode-activities/{id}/*` | DecodeController | api | mode privé |
| — | `anim/rewards-*`, `characters/{id}/rewards-grids`, `rewards-grids/{id}/*` | RewardsGridController | mixte | même schéma que Décode |
| GET | `anim/carrousel-competitions/{slug}` | CarrouselCompetitionController | — | page partagée d'une compétition, dès sa création |
| GET/POST/PATCH/DELETE | `anim/carrousel-slug`, `anim/carrousel-event-types`, `characters/{id}/carrousel-competitions`, `carrousel-competitions/{id}` (+ `/close`, `/reopen`) | CarrouselCompetitionController | api | toujours avec un compte ; autorisation par propriété |
| GET | `item-icons` | ItemIconController | — | `?names[]=…` (200 max), cache 24h ; `icons` (entiers) et `icon_refs` (texte) |
| GET/POST/PUT/DELETE | `admin/item-icons` | ItemIconController | api, role:admin | |
| GET | `announcements/current` | AnnouncementController | — | annonce en cours, cache 60s |

### Web (panneau d'administration Blade, `role:admin`)

`/dashboard` (personnages, toggleValidation), `/users` (liste, recherche, suppression), mandats (`/mandates/*`), `/anim` (surveillance, recours sans compte), `/item-icons`, `/announcements`, `/customs` (douaniers, niveau 3 ; **retrait d'un pseudo** : formulaire en deux temps, des NOMBRES seulement).

## Contrôleurs

- `Api\AuthController` — `register`, `verifyEmail` (token + redirige `FRONTEND_URL`), `login` (par **email**, 403 si non vérifié, couple access+refresh via grant `password`), `refresh`, `logout`, `me` (renvoie `user.characters`), `destroyAccount`, `exportAccount` (art. 20), `updateEmail`/`confirmEmailChange` (back #75, verify-before-apply), `updatePassword` (révoque sauf courant).
- `Api\CharacterController` — `store`, `index`, `update` (changement de ville → `is_validated = false`).
- `Api\MapController` — arbre complet, **cache `MapTree`** (store par défaut, TTL 7j, clé empreintée). ⚠️ Survit au déploiement : `cache:clear` si migration. Vidé par `FlushesMapTree` sur Kingdom/Province/City.
- `Api\MandateController` / `Web\MandateAdminController` — voir « Mandats ».
- `Web\DashboardController` — tableau de bord (compteurs, alertes, journal : voir « Journal du tableau de bord »), personnages paginés, `toggleValidation`, `users` (recherche email OU pseudo), `destroyUser`.

## Middleware & rôles

- `RecordLastSeen` (groupes `api` et `web`). Un seul middleware maison.
- **Un seul rôle Spatie : `admin`**, seedé via `UserSeeder`. Aucune permission Spatie.

## Dernier passage (`last_seen_at`)

`App\Support\LastSeen` : au plus une écriture/jour, hors Eloquent. Remet `deletion_notice_sent_at` à null. Écriture dans `terminate()`. ⚠️ `register`, `verifyEmail`, `login`, `refresh` hors `auth:api` : ces routes appellent `LastSeen::markForRequest()`. Une nouvelle route publique qui authentifie doit faire de même. Lignes existantes remplies à la date de migration, jamais à `created_at`.

## Notification politique (§10)

`resources/policy/changelog.php` (source unique) → `php artisan policy:notify` (lancée **à la main**). Emails bilingues, **aucun lien de désinscription**. **Une trace par destinataire** (12/12/2026) : `policy_notification_recipients` (catégorie A) est **réservée avant l'envoi**, confirmée après, effacée si l'envoi échoue : aucun compte ne reçoit deux fois, et après un échec ou une interruption **la même commande relancée ne sert que les comptes non servis**. `policy_notifications` (une ligne par entrée) n'est écrite qu'une fois **tous** les comptes servis : un échec, même total, ne ferme jamais l'entrée. Un processus tué net entre la réservation et l'envoi laisse un compte réservé sans confirmation : la reprise le **signale**, ne le renvoie pas et le compte dans `failures` de la trace de l'entrée. Un groupe d'entrées servies à des comptes différents (une entrée relancée seule) est refusé : on termine chaque entrée en la nommant. 🔴 **Purge de la trace par destinataire** (Greg, 12/12/2026) : `policy:prune-recipients`, planifiée chaque jour à 09:00 (Paris, heartbeat `policy_recipients`), efface les lignes **30 jours après la clôture de l'entrée** (durée en **constante** de la commande, jamais en configuration). Elle ne touche que les entrées closes, c'est-à-dire celles qui ont une ligne dans `policy_notifications` (jamais purgée, sans compte ni adresse) : c'est cette ligne qui empêche une entrée close de repartir. Une entrée jamais terminée garde ses lignes : la reprise en dépend. 🔴 **Un seul email par jour** (Greg) : sans argument, regroupe toutes les entrées non envoyées du jour de Paris. ⚠️ N'ajouter une entrée substantielle qu'une fois le texte **en ligne**. 🔴 **Vocabulaire** (Greg, 12/12/2026) : dans les entrées du journal, `lang/`, les e-mails et les messages d'API, on dit « avec un compte » / « sans compte » (EN : « with an account » / « without an account »), **jamais « mode privé » ni « mode public »** ni leurs variantes ; un badge ou libellé court dit « Avec compte » / « Sans compte » (EN : « With account » / « Without account »). Garde-fou : `tests/Feature/AccountVocabularyTest.php` (valeurs de `lang/{fr,en}/*.php` et du journal ; une exception s'y écrit avec sa raison). Les noms techniques (`private`, `anonymous`), les commentaires et cette documentation peuvent les garder.

## Purge des comptes (`accounts:purge`)

Préavis puis suppression (`/legal/privacy` §5). Planifiée 09:00 Paris, heartbeat `accounts`.
- Vérifié inactif : préavis à 335j, suppression à 365j **et** ≥ 30j après préavis.
- Non confirmé : rappel à J+23 (nouveau lien signé), suppression à J+30 **et** ≥ 7j après rappel.
- 🔴 **Aucune suppression sans avis enregistré** (`AccountPurge::delete()` → `AccountNotPurgeable`, une `LogicException`).
- 🔴 **Chaque compte est relu et verrouillé dans la transaction de suppression** (`AccountDeletion::deleteUser()`, paramètre `$recheck`) : disparu, confirmation changée, avis absent ou trop récent, passage récent → gardé (ligne « conservé » de la commande), le passage continue. SQLite ignore le verrou : les tests couvrent la relecture, pas lui.
- 🔴 **Préavis et rappels** : compte relu avant l'envoi (`dueForNotice()`), puis relu et verrouillé avant l'enregistrement (`recordNoticeIfDue()`), sans verrou pendant l'envoi. Les conditions sont les mêmes requêtes que celles qui choisissent la liste, plus « pas de passage depuis le choix » (`last_seen_at` inchangé), pour les comptes non confirmés comme pour les autres : un rappel écarté ainsi repart au passage suivant. Un compte qui change pendant l'envoi a reçu l'e-mail, mais aucun avis n'est écrit : aucune suppression ne s'appuie dessus. Le résumé compte les comptes conservés.
- ⚠️ `last_seen_at` **nul** → jamais prévenable ni supprimable. Ne jamais `COALESCE`.
- Mandat en cours → non supprimé (signalé sur `/dashboard`).
- 🔴 **Config absente → la purge ne fait rien** (`assertConfigured()`). `accounts.enforce` = `false` impose simulation.
- Suppression via `AccountDeletion::deleteUser()` (efface traces sans FK : OAuth, `password_reset_tokens`).

## Journal d'audit des suppressions

Canal `audit` (`config/logging.php`, `storage/logs/audit-AAAA-MM-JJ.log`), hors de la pile, niveau **écrit en dur** : `LOG_LEVEL` ne le fait pas taire. `AccountDeletion::deleteUser($user, DeletionPath)` y écrit **une ligne par suppression**, après la transaction : `compte n° <id> supprimé` et la voie (`api`, `panneau`, `profil`, `purge`), jamais d'adresse ni de nom. Conservé 180 jours (`/legal/privacy` §5), effacé par `logs:prune`, qui traite les journaux techniques **et** celui-ci d'après la date du nom de fichier. ⚠️ Prod : `config:cache` après tout changement du canal.

## Export des données

`App\Services\AccountExport` (une méthode par section) : le JSON les porte toutes. Le PDF (`App\Services\AccountExportPdf`, vue `exports/account-export`) est un **résumé** construit depuis cette même structure, sans liste de champs propre : le compte en entier, puis pour chaque personnage sa résidence et des compteurs (postes, demandes de douanier, activité de douane, inventaire enregistré ou non) ; textes dans `lang/{fr,en}/export.php`, une page en français puis une en anglais. La copie complète est le JSON (second bouton du profil). Chaque section du JSON est imprimée, comptée (`COUNTED`, `INVENTORY`) ou déclarée hors PDF avec sa raison (`EXCLUDED`), et chaque élément d'une section comptée nomme son personnage (`character`, le pseudo, unique) : une section ou un champ ajouté à `AccountExport` qui n'est rien de cela fait échouer `AccountExportPdfParityTest`. ⚠️ Limite : le PDF ne compte que les sections qu'on lui a déclarées. **Un nouveau module rattaché à un personnage demande de compléter `completeExportAccount()` (le compte d'essai du test de parité) et de choisir : compté (`COUNTED`) ou hors PDF avec sa raison (`EXCLUDED`)** — sinon le test échoue, ce qui est voulu ; le garde-fou de couverture (`AccountExportCoverageTest`) ne sait pas dire si le nouveau module est compté. Un mandat de conseil donne **toutes ses périodes de poste** (`office_periods`) et la demande de poste en attente (`office_request`, `title` nul = demande de ne plus avoir de poste). Ajouter un champ ne change pas `version`. Jamais la `note` interne, le mot de passe ni les jetons. Garde-fous : `AccountExportCoverageTest` et `UserDataLifecycleTest` voient toute table rattachée à un compte par `accountLinkedTables()` (`tests/Pest.php`) : colonnes `user_id`, `character_id`, `email` avec ou sans préfixe, `model_id`, et clés étrangères vers `users` ou `characters`. ⚠️ Limite : une colonne **sans contrainte et au nom libre** (un `owner` entier simple) échappe à la détection ; un nouveau lien vers un compte porte `user_id`/`character_id` ou une clé étrangère.

## Gabarit des emails

Fond `slate-800`, logo PNG du **site des joueurs**, carte claire liseré orange, pied bilingue. 🔴 **Aucun lien vers le domaine d'administration** (hameçonnage). Liens de confirmation via `App\Support\EmailVerificationLink` → `/verify-email` du site. ⚠️ Les tâches planifiées n'ont pas de requête pour déduire `APP_URL`. Version texte : `vendor/mail/text/message.blade.php`. Tests : `EmailLayoutTest`.

## Notifications d'administration (17/11/2026)

`App\Services\AdminNotifier` : un email aux `admin` quand un joueur confirme son compte, crée un personnage, ou demande un poste/renouvellement. 🔴 **Garde `web` en clair** (`role('admin', 'web')`, sinon `RoleDoesNotExist` en silence). 🔴 **Jamais l'email d'un joueur dans le corps**. 🔴 **L'envoi ne bloque jamais le geste du joueur** (exception attrapée, journalisée sans message). Tests : `AdminNotificationsTest`.

## Gestion des utilisateurs (admin)

`DashboardController` + `users.blade.php`. Liste paginée (14), recherche email OU pseudo. Hard delete (pas de soft delete). Pas d'édition, pas de reset password admin, pas de gestion de rôles. Tests : `DashboardTest`.

## Journal du tableau de bord (14/12/2026)

Bloc « Activité récente » de `/dashboard`. **Aucune table de journal** : `App\Services\DashboardJournal` relit les tables existantes à chaque affichage, source par source, sur les **30 derniers jours** (`DAYS`, constante). Un changement n'y figure que si une colonne en garde la date : la **réouverture** d'une activité d'Animation (elle efface `closed_at`, donc aussi la ligne « clôturée » d'avant) et la **cause** d'une clôture (organisateur, administrateur ou 30 jours d'inactivité) n'y sont pas ; les ajouter demanderait une colonne.

- 🔴 **Qui, où, quand, jamais le contenu** (politique de confidentialité, §6 « Journal d'administration ») : le journal montre toute action faite avec un compte qu'une colonne date, Salle des gardes comprise, pour mesurer l'utilisation du site. Dans chaque table sensible, il ne lit que les colonnes de `DashboardJournal::COLUMNS` (identifiant, lieu, auteur, dates, statut), par la méthode `source()` ; les tables liées (personnages, villes, provinces, postes) y sont aussi, réduites au pseudo ou au nom, et lues **une seule fois pour tout le journal** (`loadRelated()`, jamais par relation) ; il n'ouvre aucune table de `FORBIDDEN_TABLES` (inventaires personnels, réglages de province, réserves, coffres, propositions, lots). `tests/Feature/Enforcement/DashboardJournalColumnsTest` écoute chaque requête du journal et échoue sur toute autre colonne : **ajouter une colonne à `COLUMNS` se décide avec le texte de la politique**. Les tests `InventoryNotConsultableTest` et `SecurityNotConsultableTest` ne regardent pas `App\Services`.
- **Domaines** (`?domain=accounts|mandates|economy|animation|security`, absent ou inconnu = tout) : seules les sources du domaine demandé sont interrogées.
- **Comptes** : compte créé, adresse confirmée (`email_verified_at`), personnage créé.
- **Mandats** : demande (la ligne reste une fois la demande traitée), approbation, refus (`processed_at`), révocation (`revoked_at`), expiration ; poste du conseil déclaré (tant que la déclaration attend : `office_requested_at` est effacé ensuite), pris (`started_at`) et quitté (`ended_at`, sauf le poste gardé en attendant un successeur). Ni motif, ni message.
- **Sécurité** (lignes à la couleur du module ; règle du 14/12/2026 : l'auteur d'un bilan ou d'une entrée de liste n'est **jamais montré aux joueurs**, il est montré à l'administrateur dans ce journal) : bilan de défense saisi, ou « complété ou corrigé » quand il en remplace un autre ; entrée ajoutée à une liste (**la ligne ne dit pas laquelle**) ; demande de douanier, douanier validé, refusé, révoqué ; réglage des douaniers modifié. `revocation_reason` est un code : il ne sert qu'à dire « pour inactivité » ou « par l'administration ». Une entrée retirée d'une liste et une demande retirée, que rien ne date, n'y sont pas.
- **Sources d'Économie** : relevés de mines (« remplacé » quand le relevé en remplace un autre) ; **inventaire d'une ville enregistré**, seulement si son auteur est sûr (`updated_at` entre `inventory_saved_at` et `inventory_saved_at` + 2 s : un changement de réglage réécrit l'auteur de la ligne, et le journal se tait alors), jamais l'inventaire d'un personnage ; prix des mines créés, et **corrigés** (`updated_at` strictement postérieur à la création) ; inscriptions au Registre des stocks, province et ville (une ligne par inscription, datée de sa création et non du jour visé ; celle qui en remplace une autre dit « remplacés ») ; naissances déclarées, et retirées (`withdrawn_at`, `withdrawn_by_character_id`) ; prix du bétail enregistrés, et modifiés (même règle que les mines) ; bilans financiers inscrits (« remplacé » quand le bilan en remplace un autre). `updated_at` étant écrasé, seule la **dernière** correction d'un prix est datable.
- **Peu de requêtes** (14/12/2026) : une table qui porte plusieurs événements (`mayor_mandates`, `council_mandates`, `council_office_periods`, `customs_officers`) est lue **une fois**, et ses événements sont tirés de chaque ligne en PHP ; chaque source note les personnages, lieux et postes qu'elle cite (`later()`), et les lignes du journal ne sont écrites qu'après la lecture commune de ces quatre tables. Une nouvelle source suit ce modèle : aucun `with()`.
- **Animation** : création, lancement, tirage et clôture seulement, avec le nom de l'activité et son **organisateur** sur chaque ligne (pseudo du personnage, ou nom saisi quand l'activité est sans compte) ; **rien de ce qui se passe à l'intérieur** (coffre percé, lot attribué : retirés le 14/12/2026). Chaque ligne porte un badge « Avec compte » / « Sans compte » ; une grille close avec `drawn_at` nul dit « clôturée sans tirage ». Le Carrousel : création et clôture d'une compétition, toujours « Avec compte » ; une réouverture efface `closed_at`, donc la ligne « clôturée » d'avant.
- **Limite de sécurité** : 300 lignes par table lue (`SOURCE_LIMIT`), les plus récentes (les mandats et les stocks lisent deux tables ; une ligne de mandat ou de douanier peut donner plusieurs lignes au journal) ; une source qui l'atteint est nommée dans un bandeau « Journal incomplet ».
- **Affichage** : un bloc `<details>` par jour civil de Paris, le jour en cours toujours présent et ouvert (même vide), les autres fermés ; l'heure de chaque ligne en heure de Paris. Page en français seulement.

Aucune route, migration ni configuration. Tests : `DashboardSpecificTest`, `DashboardJournalTest`, `DashboardJournalMinePricesTest`, `Enforcement/DashboardJournalColumnsTest`.

## Mot de passe oublié (24/11/2026)

Fil `admin/echanges/mot-de-passe-oublie/` (état des lieux 01, questions 02, **réponses de Greg 03 : toutes les recommandations**) ; texte légal `Legal.Privacy` §4 (ligne du jeton) et §5 (`PasswordReset`), **non substantiel**, en ligne avant le code. `PasswordResetController` : `forgot` répond **toujours pareil** (Q7) et fait tout **après la réponse** (`defer()` : sa durée ne dit pas si le compte existe), l'envoi qui échoue est journalisé par sa classe, jamais l'adresse ; `reset` (broker de Laravel, jeton **haché** en base `password_reset_tokens`, **60 min**, à usage unique) : mot de passe changé, **email confirmé** si ce n'était pas fait (Q4), **tous les jetons Passport révoqués** (Q6, voir ci-dessous), email d'avis `PasswordChanged` (Q5, aussi depuis le profil), jeton faux / adresse inconnue / expiré = **la même réponse**. `User::sendPasswordResetNotification` envoie `PasswordResetLink` (gabarit de l'Office, FR puis EN) avec `App\Support\PasswordResetLink` : lien vers le **site des joueurs** (`/reset-password?token&email`), **jamais** le domaine d'administration — y compris pour le formulaire Blade de l'administration. 🔴 **`auth:clear-resets` est planifié chaque jour** (promesse « nettoyage quotidien » du §5). ⚠️ **Prod** : `route:cache` (2 routes) ; aucune migration, `config/*.php`, `.env` ni paquet. Tests : `Api/PasswordResetTest`.

🔴 **`App\Services\AccountSessions` (11/12/2026) : porte unique des révocations après un changement d'identifiants.** `passwordChanged()` (réinitialisation et profil, API **et** panneau) annule `pending_email` et le lien de réinitialisation en attente puis coupe les sessions ; `revokeSessions()` (aussi à la confirmation d'une nouvelle adresse) révoque accès **et** rafraîchissement, **y compris** ceux dont le jeton d'accès est déjà révoqué (la connexion les laisse vivre, pour plusieurs appareils). Un nouveau chemin qui écrit un mot de passe l'appelle. Les sessions du **panneau** (garde `web`) ne passent pas par cette porte : `$middleware->authenticateSessions()` (`bootstrap/app.php`) compare à chaque requête l'empreinte du mot de passe gardée en session ; la session qui fait le changement reste ouverte, les autres sont fermées. La même empreinte, dans le cookie « se souvenir de moi », le périme. Les limiteurs `login` et `password-reset` lisent l'adresse par `limiterEmail()` (une adresse en tableau : 422, pas 500). Tests : `Api/AccountCredentialsTest`.

## Inscription / vérification d'email

1. `POST register` → crée User, envoie `VerifyApiEmail` (FR, lien signé). Pas de token.
2. Clic lien → vérifie hash, `markEmailAsVerified()`, token Passport (personal_access, sans refresh), **redirige 302** vers `FRONTEND_URL/verify-email?token=…`. Connexion auto (décision Greg).
3. Joueur crée personnage(s) via `POST characters`.

`login()` bloque sur email non vérifié (403), puis émet access+refresh (grant `password`). Validation **par personnage** indépendante (ne bloque pas la connexion).

## Chiffrement des données de module

Mécanisme en place et utilisé par les tables de module (relevés des mines, inventaires, activités d'Animation…). `MODULE_DATA_KEY` ≠ `APP_KEY` (rotation de `APP_KEY` = reconnexion, rotation sur données = illisibles). `EncryptedModuleData` cast (`:string` ou `:array`). `php artisan module-data:check` : lecture seule, vérifie chaque donnée chiffrée. ⚠️ **Chiffrer le contenu, jamais les axes** (indexation impossible avec IV aléatoire). 🔴 **`php artisan key:generate` est refusée en production, `--force` compris** (`AppServiceProvider::protectKeyGenerateInProduction`, un `extend` de la CLASSE `KeyGenerateCommand` : Laravel 13 ne passe plus par l'alias `command.key.generate`, et son fournisseur d'Artisan est différé, ce qui écraserait un `bind`). Tenu par `Enforcement/KeyGenerateProtectionTest` (faux `.env` jetable : le vrai n'est jamais écrit).

🔴 **Une valeur chiffrée pèse ≈ 1,78 × son clair + 175 octets** : un `TEXT` (65 535 octets) ne tient que ≈ 36 000 octets de clair, et MariaDB refuse l'écriture au-delà (erreur 500 ; SQLite, celui des tests, ne borne rien). Toute colonne chiffrée qui reçoit du texte collé est donc un **`MEDIUMTEXT`** (≈ 9 Mo de clair) : six colonnes depuis le 12/12/2026 (relevés de mines, bilans de défense, inventaires du personnage, de la ville et de la province, registre des stocks de la ville), plus les cinq des réserves (16/12/2026). Une **nouvelle colonne chiffrée** déclare sa taille maximale dans `Enforcement/EncryptedColumnCapacityTest` : le test échoue si elle peut dépasser un `TEXT` sans être élargie.

## Mandats (lot 1)

Spéc. `admin/content/archives/brief-mandats.md` ; **arbitrages** : `admin/echanges/_clos/mandats-lot1/` (Q1-Q29).

| Pièce | Rôle |
|---|---|
| `MandateAuthority` | **seul point d'entrée des modules** : `activeMayorMandate`, `activeCouncilMandate`, `holdsCouncilOffice`, `canManageMines` / `canReadMines` (province du **poste**), `canManagePrices` / `canReadPrices`, `inventoryCity` / `INVENTORY_PROVINCE_OFFICES` |
| `MandateWorkflow` | tous les gestes, seul écrivain de `holds_until` |
| `MandateCalendar` | **jour du jeu : 04:00 Paris** (constante `GAME_DAY_STARTS_AT_HOUR`, jamais en config), `addDays` jamais `addMonth`, stockés UTC ; `today()` = jour du jeu en cours ; suivi aussi par les prix, `MineRegistry` et `ProvinceInventoryRegistry` |
| `MandateLabels` | libellés FR/EN ; motif sans libellé → **code**, jamais clé brute |
| `MandateDecision` | email bilingue, synchrone, jamais la note |

Règles clés :
- **Une seule fin effective** : `holds_until`, écrite par `setHoldsUntil()` (avec `holds_until_set_by` + fin de période en un seul appel).
- **Poste = période en vigueur** de `council_office_periods`. Période naît **fermée**. **Exclusivité** gardée par test `officeOverlaps()`.
- **Début de période** (Greg, 16/10) : titre inscrit AVEC mandat en fonction → tenu depuis **entrée en fonction du mandat** (`OfficeStart`), sauf si un autre mandat l'a tenu dans l'intervalle. `mandates:realign-office-starts` (simulation par défaut).
- Poste uniquement sur mandat **en fonction**. Gagner un poste le retire au détenteur. **Tous vidés** à l'élection d'un dirigeant.
- Réponse négative de `MandateAuthority` = « l'Office ne connaît pas », pas « siège vacant ».
- 🔴 **Attente du successeur** (Greg, 27/11/2026, politique §6) : **souplesse de lecture, jamais écrite**. La fin enregistrée d'un conseiller reste `valid_until` + `council_grace_days` (2) ; `App\Support\CouncilWaiting` lui garde ses droits jusqu'à `valid_until` + `council_waiting_days` (30) tant qu'aucun successeur n'est connu (entrant en fonction depuis le terme, nouveau dirigeant, autre titulaire du poste ; jamais après passation ou révocation). Branchée sur `CouncilMandate::scopeInOfficeNow` et `CouncilOfficePeriod::scopeInForce` : **lire un poste en cours passe par ces deux portes**, jamais par `ended_at > now`. **Sauf écrire un prix** (arrêt au terme). Statut effectif et profil disent la fin enregistrée, plus `kept_until`. `mandates:restore-council-end` (simulation par défaut) répare les fins écrites à +30 j.
- `character_id` en `cascadeOnDelete` (catégorie A).
- ⚠️ Prod : déploiement ne lance pas les migrations ; 10 titres anglais **relevés en jeu** (Connétable = Sergeant, etc.).

**Lot 2 — API joueur** (fil `mandats-lot2/`) : erreurs complètes (`MandateApiErrors` : `errors`, `codes`, `messages[champ] = {fr, en}`). `GET /mandates` renvoie `characters[].requestable`, libellés FR/EN sur chaque mandat. **Pas de `status_label`** : c'est une présentation frontend.

**Lot 3 — tâches planifiées** (09:00 Paris) :
- `mandates:send-reminders` — 2j après fin effective, si renouvelable, jamais deux fois.
- `mandates:verification-digest` — email/jour aux admin tant que file en retard (4j maire, 7j conseiller).
- `mandates:purge-rejected` — `rejected` > 3 mois.
- `mandates:status` — lecture seule.
- `MandateHeartbeat` : dernier passage réussi en cache, alerte après 36h sur `/dashboard`.

**Historique des postes** (fil `mandats-historique`) : `OfficeHistory` fusionne tables vivantes + `office_history_archive`. `AccountDeletion` = **porte unique** de suppression (archive, efface traces sans FK, supprime). ⚠️ `$user->delete()` ailleurs effacerait l'historique en silence (`AccountDeletionTest` le garde). `GameCalendar` : 2026→1474, **jumeau** de `gameCalendar.js` frontend.

**Registre des mines — PR 1a** (brief `brief-registre-mines.md`, fil `registre-mines`) : table `mine_reports`. Axes en clair, payload chiffré. 🔴 **Ajout seul** : un relevé ne se supprime jamais, se remplace (`active` 1/NULL, index unique `(province_id, reported_at, active)` ignore NULL). `character_id` en **nullOnDelete, catégorie C**.

**Registre des mines — PR 1b** : `MineRegistry` seul écrivain. Province du **poste**. Date = dernier jour des données du relevé. 409 si même province/jour sans `confirm_replace`. 🔴 **R3 bis** : refus si analysé identique ou strictement moins (comparaison par `facts()`). `mines:redate` pour les relevés pré-10/10.

**Registre — PR 4a, lecture** : `MineRegistryReader` sert les **faits** (sans texte brut). Mi-mandat/fin = `in_office_from` du lecteur + 30/60j. **Prédécesseur** = relevés d'**autres** dans les 30j avant le début.

**Registre — bilans de mandat passés** (fil `admin/echanges/bilans-passes-mines/`, décisions de Greg et Cowork du 22/11/2026) : un ancien titulaire relit, **en lecture seule**, les relevés de **son** mandat. `MandateAuthority::pastMineReaderMandates()` (règle d'**historique**, à part des méthodes « maintenant » — Q10 intact) : mandats `approved` (🔴 **jamais `revoked`**), entrés en fonction, **terminés** (`holds_until` échu), avec au moins une période de `MINE_READER_OFFICES` ; `lastMineReaderOffice()` = le dernier poste éligible tenu. `MineRegistryReader::readForMandate()` ; `readFor()` l'appelle avec le mandat en cours. 🔴 **Fenêtrage d'un mandat PASSÉ** : relevés de `in_office_from` − 30 j à `holds_until` **exclu** (le jour où le successeur entre n'est plus le sien) ; **aucun relevé postérieur** (sans cette borne, un ancien titulaire lirait pour toujours le travail de ses successeurs). Un mandat **en cours** garde l'ancien comportement (aucune borne haute). La réponse garde le format de `reports` et ajoute `read_only`, `window`, `mandate.id` et `mandate.ended_at`. `access` ajoute `past_mandates` (une entrée par mandat). **Hors scope** : le poste vidé pendant un mandat qui continue (élection d'un dirigeant) — le successeur nommé fera le bilan. Texte légal : front #153. ⚠️ **Prod** : `route:cache` ; aucune migration, `config/*.php`, `.env` ni paquet. Tests : `Mines/MinePastBalancesTest`.

**Prix des mines** (lot 2, brief `brief-prix-registre.md`) : `MinePrices` seul écrivain. `PRICE_OFFICES` (commerce, mines, bailli — tous égaux, dirigeant lit seul). Autorisation : mandat **approuvé** dont la fenêtre (entrée en fonction → **terme**) recouvre le jour de Paris, terme non passé (verrou au terme, attente du successeur comprise). Prix futur ou hors période refusé. `mines:prices-digest` 15:00 Paris (un email par occupant, pas ses propres changements). **Forme d'un jeu** (`MinePrices::present`, la même pour la liste, `current`, le `POST` et le `PUT`) : `id`, `province_id`, **`province` (`id`, `name`)**, `effective_from`, `prices`, `hourly_rate`, `created_by`, `updated_by`, dates, `editable`. **Un mandat passé reste figé** sur les prix du jour de ses relevés (`docs/DECISIONS.md`, 11/12/2026). ⚠️ Prod : `route:cache`, `config:cache`.

## Livre des naissances (27/11/2026)

Texte de la politique d'abord (« historique des naissances »). Tout passe par un **personnage** : `GET characters/{id}/livestock` (droits, espèces, naissances, prix, `past_mandates`), `…/livestock/mandates/{mandate}` (mandat passé, lecture seule), `POST …/births`, `POST …/births/{birth}/withdraw`, `PUT …/species`, `POST|PUT …/prices`.

| Pièce | Rôle |
|---|---|
| `MandateAuthority` | `birthWriterMandate` (bailli, attente du successeur comprise), `livestockReaderMandate` (bailli, dirigeant : lecture et réglage des espèces), `canManageFeedPrices` / `canEditFeedPriceOn` (bailli, **jusqu'au terme** — même règle que les prix des mines), `pastLivestockReaderMandates` (approuvés, jamais révoqués) |
| `LivestockRegister` | **seul écrivain** des naissances et des espèces. Naissance : un jour du mandat jusqu'à aujourd'hui, espèce réglée, nourriture compatible ; `quantity` (1 à 4), `taken`, `wasted` valent pour **une opération** du jeu, `times` (1 à 10, absent = 1, 19/12/2026) pour le nombre de fois ; une ligne d'avant le multiplicateur est servie à `times: 1`, sans migration ; retrait **le jour du jeu même** par son auteur, jamais d'effacement ; au plus 500 servies |
| `FeedPrices` | **seul écrivain** des prix : au moins une nourriture, ni futur ni hors mandat, un jeu par date, correction sans suppression |
| `App\Support\Livestock` | espèces et nourritures acceptées. Le serveur ne valide que la **forme** : quantité prise et perdue sont calculées par le site (seule table des coûts) |

🔴 Aucun lecteur n'apprend qui a inscrit une naissance ou un prix (`can_withdraw` seulement). Mandat passé : de l'entrée en fonction à la fin enregistrée, étendu aux naissances que le personnage a inscrites en attendant son successeur ; rien de postérieur. Refus bilingues `livestock.api.*`. Hors export art. 20. Le cheptel et les ventes n'en font pas partie. ⚠️ **Prod** : `migrate` (3 tables), `route:cache`, aucun `config/*.php`, `.env` ni paquet ; `policy:notify 2026-11-28-historique-des-naissances` une fois le texte en ligne. Tests : `Livestock/LivestockTest`.

## Registre financier (17/12/2026, lot 1 : inscription ; 18/12/2026, lot 2 : lecture)

Texte de la politique d'abord (« registre financier »). Le **Bilan financier** se lit dans le navigateur (sans compte : rien n'arrive ici). Avec un compte, le **bailli** inscrit le bilan d'un jour : `GET characters/{id}/finance` (droits, `today`, `first_day`, et pour la lecture `read`, `past_mandates`), `GET …/finance/days/{date}` (contexte d'un jour pour le bailli : inscription en place, veille inscrite, naissances et prix de la nourriture du jour), `POST …/finance/reports` (`throttle:30,1`). **Lecture** (lot 2) : `GET …/finance/registry` (mandat en cours), `GET …/finance/registry/days/{date}` (un jour d'avant le mandat du lecteur, en entier), `GET …/finance/mandates/{mandate}` (mandat passé, lecture seule, 403 jamais 404).

| Pièce | Rôle |
|---|---|
| `MandateAuthority` | `financeWriterMandate` (bailli, province du poste, attente du successeur comprise) ; `financeReaderMandate` (bailli ou dirigeant), `pastFinanceReaderMandates` et `lastFinanceReaderOffice` (règle des mines : approuvés, jamais révoqués, terminés) |
| `FinanceRegistryReader` | **lecture seule**. En fonction : tous les jours inscrits de la province, depuis toujours, en **résumé** (`days` : trésorerie, totaux) ; le **détail** (`reports`, sans la version du lecteur) et les naissances à partir de `detail_from` = veille de l'entrée en fonction ; un jour plus ancien par `day()`. Mandat passé : de l'entrée en fonction au jour où il a pris fin, exclu. Mi-mandat et fin de mandat : `in_office_from` + 30 / + 60 jours (constantes des mines). Jamais un auteur ni un bilan remplacé |
| `FinanceRegister` | **seul écrivain**. Un jour du mandat jusqu'à aujourd'hui ; même contenu → `unchanged`, rien n'est créé ; autre contenu → 409 `finance_needs_confirmation` (date et heure de l'inscription en place, `by_me`, **jamais l'auteur**) puis `confirm_replace` : l'ancien passe `active` NULL, gardé, plus montré |
| `FinanceReportDocument` | forme du contenu : langue, trois sections (comptes `number`/`label`/`cents`, `total`), `treasury`, `livestock`, version du lecteur. Montants en **centimes entiers**. Refus si la somme d'une section ne tombe pas sur son total (1 centime toléré) ; « produits − charges = variation » n'est qu'une alerte de l'écran. Bornes calculées pour tenir dans un `TEXT` (`maxPlainBytes`) |

🔴 Jamais le texte collé ni les « Derniers événements » (noms de personnages tiers) : le serveur ne reçoit que l'analyse. Contenu chiffré (`EncryptedModuleData`), catégorie C, hors export art. 20. Refus bilingues `finance.api.*`. ⚠️ **Prod** : `migrate` (1 table), `route:cache`, aucun `config/*.php`, `.env` ni paquet ; `policy:notify 2026-12-17-registre-financier` une fois le texte en ligne. Tests : `Finance/FinanceReportTest`, `Finance/FinanceRulesTest` (règles du serveur), `Finance/FinanceTextesTest` (textes validés), `Finance/FinanceRegistryTest` (lecture, lot 2 : `route:cache` seul en prod).

## Animation — Décode le code (27/10/2026, refondue 28/10)

Brief `brief-coffres-scelles.md` ; **spéc. à jour : `admin/echanges/_clos/animation-coffres-scelles/12-synthese-cc.md`** (D1-D40). Organisateur scelle un coffre (5 chiffres), saisit les propositions, scoring Bulls-and-Cows.

**Deux modes** (`is_anonymous`) : **Privé** (character_id, catégorie A, cascadeOnDelete, réouvrable) et **Sans compte** (slug + mot de passe, clôture définitive).

🔴 **Autorisation PAR PROPRIÉTÉ** (premier module sans Spatie ni mandat). `DecodeActor` = personnage ou auteur sans compte. Refus **403** (`not_owner`).

| Pièce | Rôle |
|---|---|
| `DecodeWorkflow` | seul écrivain (création, coffres, réouverture, clôture, suppression) |
| `DecodeAccess` | preuve sans compte ; refus ne distingue pas slug inconnu/privé/close/mauvais mot de passe |
| `DecodeClosing` | **la** clôture. Sans compte : photo figée + effacement (coffre non percé, propositions, description, mdp, IP, email, jeton) |
| `DecodeScoring` | Bulls-and-Cows, trouvé (10) → **20** |
| `DecodeSlug` | slug : lettres+tirets, **aucun chiffre**, 3-20 car., aucun mot réservé, jamais de suffixe auto (D27) |
| `DecodePasswordReset` | lien à usage unique 24h, stocké haché, sans compte avec email confirmé → auto-demande, sinon admin émet et remet au pseudo en jeu |
| `DecodeProposals` | saisie, propriétaire seul |
| `DecodeActivityReader` | lecture publique et organisateur, deux sources (tables ou photo figée) |
| `DecodeExporter` | BBCode français fixe, lien par slug |
| `AnimMailer` + `Anim*` / `DecodeFinalReport` | **commun à toutes les activités sans compte** (`AnimKinds`). 4 emails bilingues : confirmation email, réinitialisation, avis mdp modifié, et (Décode seul) compte rendu de fin |
| `DecodeIp` | HMAC-SHA256 (clé = `MODULE_DATA_KEY`), **nulle** pour IP privée/bouclage |
| `DecodePassword` | 10 car., ≠ slug et pseudo |
| `DecodeLinks` | liens vers le **site des joueurs**, jamais admin. Page publique : `/public/activite/decode/{slug}` |
| `AnimApiErrors` | contrat d'erreur au patron de `MandateApiErrors`, périmètre propre |

🔴 **Le code du coffre en cours** n'est renvoyé à **personne** (le serveur tire la combinaison). Apparaît seulement une fois percé et dans le compte rendu de fin.
- Suppression : privée close par organisateur ; sans compte par admin seulement.
- Réouverture : privée seulement (refusée si autre activité active).
- **Une seule activité non close par type et par personnage** (privé) ; **une seule par empreinte d'IP** (sans compte).
- Page de résumé sans compte : 5 ans après clôture → suppression + libération slug.

⚠️ **Prod** : `route:cache`, `migrate` (sème le type `decode`), `anim:*` via `schedule:run` cPanel, **aucun** nouveau `config/*.php`/`.env`, **mesurer `$request->ip()` derrière O2Switch**, **rien avant le texte légal**.

## Animation — Grille des lots (10/11/2026, back #82, mergée le 11/11/2026)

Brief `brief-grille-des-lots.md`. Même modèle que Décode : **deux modes**, autorisation **par propriété** (catégorie A, cascadeOnDelete). `RewardsGridWorkflow` seul écrivain. Machine à états : `new → incomplete → filled → confirmed → closed` (🔴 **`drawed` jamais produit** : tirage → `confirmed` directement). Page publique qu'à partir du tirage.

Ajout de lots : `name` (un lot) ou `names` (liste, ≤ 500). Dimensions : 3-20 par côté. Emails par `AnimMailer` (option A, « faire comme Décode »), **aucun compte rendu de fin**. `RewardsGridPasswordReset` jumelle de `DecodePasswordReset`.

**Clôture, réouverture, case attribuée (décisions de Greg, 11/12/2026, lot 2 des corrections du contrôleur).** 🔴 « Close **sans tirage** » = `closed` avec `drawn_at` nul (`AnimRewardsGrid::wasDrawn()`). Une telle grille n'est **jamais publique** (`isPublic()` : 404 sur `GET anim/rewards-grids/{slug}`) et ne révèle aucun lot (`RewardsGridReader::formatLots`) ; l'organisateur d'une grille **avec compte** relit ses lots, tandis que **sans compte** (photo figée) ils ne sont plus relisibles (décision de Greg, 12/12/2026). Close **après** le tirage : publique ; **sans compte** (clôture définitive) la page publique reçoit le nom de **tous** les lots, **avec compte** (rouvrable) elle ne reçoit que ceux qu'un joueur a choisis — le serveur n'envoie pas le nom des autres, qu'une réouverture ne pourrait pas « recacher » (`RewardsGridReader::formatLots`, décision de Greg du 12/12/2026) ; l'organisateur d'une grille avec compte voit toujours tous ses lots. **Horloge des 30 jours** (`RewardsGridWorkflow::lastActionAt`) : la dernière écriture d'un **lot** (`updated_at` : ajout, tirage, **attribution**, **remis / non remis**), le tirage ou la dernière modification de la grille ; un « remis » qui ne change rien n'écrit rien. **Réouverture** : une seule règle, `RewardsGridReopening::refusal()`, partagée par le geste (`RewardsGridWorkflow::reopen`) et par `can_reopen` (ce que l'écran lit) — jamais sans compte (`reopen_anonymous`), jamais close sans tirage (`reopen_not_drawn`), jamais dès que l'organisateur a créé une grille plus récente, même close (`reopen_superseded` ; test sur l'`id` et le `character_id`, rien n'est mémorisé : la plus récente supprimée, l'ancienne se rouvre). Une grille rouverte revient à `confirmed` (le tirage a eu lieu) et ses lots non réclamés sont de nouveau cachés. La clôture libère la place « une grille ouverte par personnage » (`hasActiveOfType` ignore les closes). **Case attribuée** : `assign()` refuse de la modifier ou de la vider (`lot_already_assigned`) ; le même nom renvoyé ne change rien ; la case est relue sous verrou. **Course sur le nombre de lots (G07)** : `insertLots()` verrouille la ligne de la grille (`lockForUpdate`), lit statut et capacité après le verrou et relit le compte après l'écriture (au-delà de `width × height`, tout est annulé) ; `removeLot()` et `draw()` prennent le même verrou et **relisent le statut après lui** (un tirage et un retrait simultanés ne se défont pas). **Messages propres à la grille** (`lang/{fr,en}/anim.php`, jamais ceux de « activité ») : `grid_not_found`, `grid_not_owner`, `grid_full`, `grid_not_filled`, `grid_already_open`, plus `lot_already_assigned`, `reopen_not_drawn`, `reopen_superseded`. ⚠️ Des grilles `confirmed` **sans** `drawn_at` peuvent exister en production (l'ancienne réouverture) : elles ne se réparent pas seules, Greg les compte à la fusion.

Tâches planifiées communes (`AnimKinds`) : `anim:close-inactive` (30j), `anim:purge-closed` (5 ans sans compte). `anim:close-inactive` **relit chaque activité à son tour** : close, supprimée ou relancée depuis le chargement de la liste, elle n'est pas touchée. Durées = **constantes** du modèle. 🔴 **Type `rewards` naît inactif** : activer depuis `/anim` après texte légal.

## Animation — Le Carrousel (lot L1, 21/12/2026)

Premier lot : **la compétition seule**, aucune épreuve. Un personnage (l'organisateur, « le Tenant » à l'écran) crée une compétition, la retrouve, la modifie, la clôt, la rouvre, la supprime ; sa page se lit sans compte par son adresse, dès la création. **Toujours avec un compte** : aucun mode sans compte, donc ni mot de passe, ni e-mail, ni lien, ni recours de l'administrateur.

- **`CarrouselCompetitions`** seul écrivain de `anim_carrousel_competitions` ; `CarrouselCompetitionController` ne valide que la forme ; `CarrouselCompetitionReader` rend la même forme à la page partagée et à l'organisateur (tout ce que porte la table est public). Autorisation **par propriété** (403 `competition_not_owner`).
- **Règles** : compte + personnage + interrupteur `carrousel` allumé pour **créer** (`type_inactive` sinon ; une compétition déjà créée reste lisible et gérable interrupteur éteint) ; **plusieurs compétitions ouvertes** par personnage (la règle « une seule ouverte » de Décode et de la Grille ne s'applique pas) ; adresse aux règles d'`AnimSlug`, **figée** après la création (`slug` reçu en modification = 422) ; nom, lieu et décor modifiables **compétition ouverte seulement** (`competition_closed`) ; clore, rouvrir (efface `closed_at`), **supprimer à tout moment**, ouverte ou close.
- **Lieu** : un royaume au moins, et au choix une province puis une ville. Le serveur complète les niveaux du dessus depuis le plus fin qui est donné et refuse un lieu qui ne se tient pas (`competition_place_mismatch`, `competition_place_required`). **Décor** : texte brut, 2 000 caractères au plus, facultatif.
- **Interrupteur à deux niveaux** : `anim_activity_types.parent_id`. `GET anim/activity-types` ne rend que les lignes **sans parent** (les entrées du menu) ; à `/anim`, une ligne dépendante est montrée en retrait sous son entrée, avec le même bouton. Les quatre types d'épreuve (`course`, `duel`, `prouesse`, `melee` ; `AnimActivityTypeSeeder::EVENT_TYPES`) sont des lignes dépendantes de `carrousel`, nées inactives (lot C1, 24/12/2026) ; `GET anim/carrousel-event-types` (compte) rend les actives, aucune si `carrousel` est éteint ; aucune épreuve n'est encore enregistrée. 🔴 **Type `carrousel` né inactif.**
- **Catégorie C** : la compétition survit à son organisateur. `AccountDeletion` (compte **et** personnage seul) clôt d'abord les compétitions ouvertes, dans sa transaction (`closeForCharacters`), puis la base vide `character_id` (`nullOnDelete`). La page partagée reçoit alors `organizer: null`.
- **Tâches communes (`AnimKinds`)** : 30 jours sans action (`lastActionAt` = la plus récente de la création et de la dernière écriture) → close. **Purge** : `AnimKinds::purgeable()` dit ce que chaque genre laisse prendre — pour le Carrousel, **seulement** une compétition close depuis 10 ans (`RETENTION_YEARS`) **et sans personnage rattaché** ; jamais celle d'un organisateur qui a son compte. Décode et la Grille restent à 5 ans.
- **Administration** : `/anim` montre une ligne par compétition (nom, organisateur, date de création, état), **sans adresse, sans lieu, sans geste** ; clore, retirer et lien répondent 404 pour le Carrousel (`AnimKinds::anonymous()`). Journal : deux sources (création, clôture), colonnes `id`, `name`, `character_id`, `created_at`, `closed_at`.
- **Export** : section `carrousel_competitions` du JSON (nom, adresse, lieu en noms, décor, dates, état) ; au PDF, **une ligne par compétition** (nom, adresse, lieu, dates ; jamais le décor), seule section détaillée du résumé, imprimée seulement pour un personnage qui en a (`AccountExportPdf::DETAILED_WHEN_PRESENT`).

⚠️ **Prod** : `migrate` (table, `parent_id`, type `carrousel` inactif), `route:cache`, aucun `config/*.php` ni `.env`.

## Inventaires (11/11/2026, back #83 et #84 mergées le 11/11/2026 ; registre des stocks back #100 à #103, 20-21/11/2026)

Fils `inventaire-scopes/` et `inventaire-bilans/`. **Une table par niveau avec sa vraie FK** (pas de polymorphe). Niveau et propriétaire résolus **côté serveur** depuis le poste tenu maintenant (`InventorySettings::owner()`).

Autorisation (`MandateAuthority`) : personnel = le personnage ; ville = **maire** ; province = **commissaire au commerce** seul écrit, dirigeant lit aussi. Commissaire aux mines/bailli : **aucun accès**.

| Pièce | Rôle |
|---|---|
| `InventorySettingsDocument` | garde de forme : clés connues, slugs, tailles bornées (30 catégories, 3000 objets, 256 Ko) |
| `InventorySettings` | seul écrivain, **écriture à version** (409 `version_conflict`) |
| `InventoryText` | dernier inventaire collé, chiffré, remplacé à chaque collage |
| `InventoryRegistry` | **socle** des registres de territoire (fil `registre-stocks`, 20/11) : `record()` (texte identique du jour = rien créé ; autre texte = 409 `InventoryReplacementNeedsConfirmation` sauf `confirm_replace`, l'ancien passe `active` NULL + `replaced_by_id`) et `history()` (≤ 100 exemplaires en vigueur ; renvoie aussi `today` — le jour du jeu en cours, bascule 04:00 —, `mandate: { in_office_from, mid_at, end_at, predecessor_from }` — les repères du mandat **du lecteur**, au format des mines : entrée en fonction, mi-mandat et fin = la moitié et la totalité du mandat (`MID_DAYS`/`END_DAYS` des sous-classes), début de la fenêtre « prédécesseurs » (`PREDECESSOR_DAYS` = 30) — et `backdate_min`, pour qui écrit) |
| `ProvinceInventoryRegistry` / `CityInventoryRegistry` | sous-classes : modèle, clé du lieu, poste qui écrit/lit, repères du mandat. Province = commissaire au commerce (le **bailli n'écrit pas**, Q2), lit aussi le dirigeant, **30/60 jours du jeu** ; ville = **maire seul**, `office_key` = `MayorMandate::LEVEL`, **15/30 jours du jeu** |

🔴 **Date d'inscription** (brief `10-brief-date-inventaire`) : `POST` accepte `date` (Y-m-d) ; absente = jour du jeu en cours. Plage : de `BACKDATE_BEFORE_MANDATE_DAYS` = 14 jours du jeu **avant** `in_office_from` du titulaire (`MandateCalendar::gameDayOf` / `shiftGameDay`) à aujourd'hui, jamais le futur (422 `date`, `registry_date_out_of_range`). Le conflit se cherche **à cette date** : pendant le mandat → 409 `registry_needs_confirmation` puis `confirm_replace` ; **avant le mandat → 409 `registry_before_mandate_locked`, aucun « Remplacer », aucun rédacteur nommé** (l'inscription d'un prédécesseur est définitive) ; un texte **identique** déjà en place reste `unchanged` même avant le mandat. Le jour d'entrée en fonction lui-même est *pendant* le mandat.

🔴 **Réserves** (16/12/2026) : un nom et des quantités par objet, `InventoryReserves` seul écrivain, forme et bornes dans `InventoryReserveDocument`. Droits = ceux des réglages (`InventorySettings::owner`). Une réserve se désactive, **jamais** ne se supprime ; **aucun auteur enregistré** (politique §3) : ne pas ajouter de colonne d'auteur sans changer ce texte. **Le serveur ne connaît pas le stock** (décision de Greg) : « pas plus que l'inventaire affiché » se contrôle à l'écran ; deux appareils peuvent donc dépasser ensemble, chaque réponse porte la liste entière et l'écran le montre. **Au registre** : `reserves` chiffrée, `null` = l'inscription n'en dit rien, `[]` = aucune. Jour même : copie des réserves actives **lues en base** (un `reserves` dans la requête est refusé) ; date passée : celles de la requête, et une requête qui n'en dit rien ne change pas celles en place. Même texte et autres réserves = 409 `registry_reserves_need_confirmation`. Avant la prise de fonction : verrouillée, réserves comprises.

🔴 **Auteurs** (Q5, politique §3) : l'auteur d'un exemplaire en vigueur n'est **jamais** nommé (`by_me` seulement) ; le pseudo n'apparaît que pour le rédacteur **remplacé par un autre personnage** (`replaced` dans la liste ; `null` si l'on corrige sa propre inscription) et pour l'exemplaire à remplacer (`existing` du 409) ; `pseudo` NULL si le personnage a disparu. **Pas de registre personnel** (Q4, reporté). Mi-mandat/fin pour la lecture analytique (PR 3b) : moitié et totalité du mandat — province 30/60 j, ville 15/30 j, en jours du jeu.

Copie : réglages **personnels** entre personnages **du même compte**. Ne copie jamais le texte collé. Routes : `GET/PUT characters/{id}/inventory-settings/{personal|city|province}` (PUT à version, `throttle:30,1`). ⚠️ Prod : `migrate`, `route:cache`, aucun nouveau config/`.env` ; **registre de la ville : `migrate` (table `city_inventory_snapshots`) et `route:cache` (routes `inventory/city/registry`), et l'écriture ne s'ouvrait qu'une fois la politique §3 en ligne (PR 0, front #143 et back #99, en ligne le 20/11/2026)**.

## Sécurité — douaniers (21/11/2026, back #104, mergée le 21/11/2026)

Brief `admin/content/brief-module-securite.md` ; fil `admin/echanges/module-securite/` (réponses de Greg `02`). **PR 2 sur 5** : les douaniers seulement, aucun bilan ni liste (PR 3).

Le douanier **n'existe pas en jeu** : rôle de l'Office, que le joueur **demande** (opt-in) et que le trio valide — jamais une nomination d'office. Une ligne de `customs_officers` porte la demande ET l'accès (`status` pending/approved/rejected/revoked, `active` 1/NULL, un seul en cours par personnage). `CustomsOfficers` est le **seul écrivain**.

| Pièce | Rôle |
|---|---|
| `MandateAuthority::customsDeciderLevel` | **Niveau 1** = prévôt des maréchaux ou connétable en fonction dans la province ; **niveau 2** = capitaine, dirigeant ou maire d'une ville de la province, **seulement si ni prévôt ni connétable n'est connu** ; niveau 3 = administrateur (page Blade `/customs`, hors de cette classe). `customsDeciderScope` donne province + niveau. `provinceHasSecurityTrio` = prévôt, connétable ou capitaine connu |
| `CustomsOfficers` | `request`, `decide`, `decideAsAdmin`, `withdraw` (retrait par soi : une demande en attente disparaît, un accès laisse sa trace), `revoke`, `recordReport` (**appelée par la saisie d'un bilan, PR 3** : seule action qui remet le compteur à zéro), `setInactivityDays`, `lapsesAt`, `present` |
| `customs:inactivity` | 09:00 Paris, heartbeat `customs`. **Avec trio connu : rien n'est révoqué**, l'API signale `inactive` au trio ; **sans trio** : avis email à 7 jours (une fois), révocation automatique à l'échéance, nouvelle demande possible. Le douanier est **relu** avant l'avis, relu et verrouillé avant son enregistrement et avant la révocation : un bilan saisi entre-temps l'en protège |

🔴 Le repli (niveau 2) est **le mode courant** d'une province (limite 2 de `MandateAuthority` : l'Office ne connaît que les mandats déclarés) ; le frontend le dit (`decider.has_security_trio`). Inactivité : **90 jours par défaut, réglable 30 à 365** par le niveau 1 (ou 2) — **constantes de `CustomsOfficer`, pas de nouveau `config/*.php`** (piège du `config:cache`). Compteur : de `in_office_from`, puis `last_report_at`. Le pseudo d'un demandeur n'est servi qu'au décideur et à lui-même. Erreurs : `security.api.*`, mêmes garanties bilingues que les mandats (`MandateApiErrors::covers`). Export art. 20 : section `customs` (le décideur n'y est pas nommé). Tests : `Security/CustomsOfficersTest`, `Security/CustomsAdminTest`.

⚠️ **Prod** : `migrate` (deux tables), **`route:cache`** (routes API `customs` et web `/customs`), aucun nouveau `config/*.php` ni `.env`, aucun paquet ; la tâche passe par le cron `schedule:run` existant. **Rien n'est écrit en base avant le texte légal du module** (PR 3 : listes et bilans, pseudos de tiers) — cette PR ne touche aucun tiers sans compte.

## Registre de douane — bilans et listes (22/11/2026, PR 3-1)

Briefs `brief-module-securite.md` ; fil `admin/echanges/module-securite/` (décisions de Greg `02`, `05`, `08`, `11`, `12`). **Parseur au FRONTEND seulement, comme les mines** : le serveur reçoit le JSON analysé **et le brut**, valide la **forme**, ne re-parse jamais.

| Pièce | Rôle |
|---|---|
| `CustomsAccess` | **la** matrice d'accès (brief §3, corrigée) : prévôt/connétable = tout + correction, le jour du jeu même ou **la veille, pas plus** (`BACKDATE_DAYS` = 1 depuis le 14/12/2026, 7 auparavant ; `customs-access` annonce `earliest_day`, refus `report_date_out_of_range`) ; capitaine = lecture/écriture sans correction ; maire = sa ville (province s'il est aussi douanier) ; douanier = toute la province ; **maire et douanier écrivent les listes SEULEMENT sans trio connu** ; juge = ajout au rouge ; procureur = listes en lecture ; dirigeant = lecture. Le repli « sans trio » est le mode **courant** d'une province |
| `MandateAuthority::securityScope` | rôle du personnage MAINTENANT dans UNE province (poste, mairie, douanier) |
| `CustomsReports` | **seul écrivain des bilans** : un par ville et par jour, tenu par la base (`active`) ; le **même auteur complète ET corrige le sien** le jour du jeu même (24/11/2026, fil `module-securite` 22 et 23 : ses groupes avaient changé après sa première saisie ; `can_correct` de `present()` le dit), le **prévôt et le connétable corrigent** le bilan d'un autre, et saisissent ou corrigent celui de la veille, jamais plus loin (ajout seul : l'ancien passe `active` NULL ; texte légal §6 d'abord) ; **retrait d'une section** (`remove_sections`, `back #111`, 24/11/2026) : les visions ou les armées/groupes du bilan en vigueur, **jamais le guet**, par qui peut corriger ce bilan (prévôt et connétable, ou l'auteur le jour du jeu même) ; l'ancienne version reste en archive ; une section à la fois envoyée et à retirer est gardée ; rien à changer : refus `report_nothing_to_change` ; refus d'un parseur trop ancien (`MIN_PARSER_VERSION`) ; saisie d'un douanier → `CustomsOfficers::recordReport` |
| `CustomsWatchlist` | **seul écrivain des listes** : l'auteur retire la sienne même avec un trio actif ; un retrait **supprime** la ligne ; changer de couleur repart d'une nouvelle date ; « ajouté par » visible du **trio** seulement |
| `CustomsPseudo` | comparaison **en minuscules**, affichage d'origine |
| `customs:remove-pseudo` | outil **interne, hors politique** (simulation par défaut ; `--force` applique) : supprime les entrées et **remplace** le pseudo dans l'analyse ET le brut de tous les bilans, comme MOT ENTIER (les points font partie des pseudos). Aussi sur `/customs` : nombres seulement, pseudo **jamais journalisé** |

🔴 **Payload chiffré** (`MODULE_DATA_KEY`) : par section `guet` / `visions` / `armies_groups`, `{raw, parser_version, report}` ; brut = liste des villageois **sans préambule**, collage armées/groupes/contrôle de la zone, lignes des visions **du jour D** (C1/C2 : l'en-tête J = la nuit J-1 → J). Axes en clair : ville, jour, auteur, couleur. **La lecture ne sert jamais le brut ni l'auteur** (`by_me` seulement) ; la **coloration** est calculée à la lecture, en minuscules, à partir de la date d'ajout ; le **différentiel du guet** compare au dernier bilan antérieur de la ville et dit lequel.
⚠️ Le jour D est décidé par le **serveur** (jour du jeu, bascule 04:00) ; `GET customs-access` le dit au client avant la saisie. Export art. 20 : section `customs_activity`, **trace sans contenu** (jour, ville, couleur, sections). **`SecurityNotConsultableTest`** garde la promesse de la politique : aucune surface d'administration ne référence ces tables ni ces classes.
⚠️ **Prod** : `migrate` (2 tables), `route:cache` (routes `customs-access`, `customs-reports`, `customs-lists` et web `customs/remove-pseudo`), aucun `config/*.php`/`.env`. **L'écriture ne s'ouvre qu'une fois le texte légal vérifié en ligne et `policy:notify` lancé.**

**Relevé unique — `customs-preview`** (PR 3-2, fil `module-securite` 12 à 14, 22/11/2026) : le Relevé du guet (page publique) colle les cinq types ; avec un compte, il demande au serveur, **avant tout enregistrement**, la couleur des pseudos collés et le guet du dernier bilan de la ville (`CustomsReports::preview`). 🔴 **Rien n'est écrit ni journalisé** (test `CustomsPreviewTest`) : seuls les pseudos arrivent (≤ 2000, sans espace), seuls ceux **envoyés** reviennent colorés (jamais la liste), à la date d'ajout du jour du jeu, en minuscules. Droits : couleurs = droit de **lire les listes** (Q4), guet précédent = droit de **lire les bilans de la ville** (Q3) ; un simple joueur avec compte reçoit 422 `no_security_role`. Route couverte par `MandateApiErrors::covers`. ⚠️ **Prod : `route:cache`** (route ajoutée) ; aucun `migrate`, `config/*.php`, `.env` ni paquet.

**Vue d'ensemble de la province — `customs-province`** (PR 5, fil `module-securite` 18 et 19, maquette validée par Greg le 23/11/2026) : `CustomsProvinceOverview`, **lecture seule et aucun droit nouveau** — seules les villes que le rôle lit déjà (`CustomsAccess::readableCities`), et la vue n'a de sens qu'à partir de **deux** villes lisibles (trio, douanier, dirigeant ; un maire simple, un juge, un procureur ou un joueur sans rôle : 403 bilingue `province_not_readable`). 🔴 **Fusion des dernières inscriptions, chaque ligne datée de son jour de bilan, jamais de différentiel entre villes** : par ville, le bilan le **plus récent qui contient la section** (guet, visions, armées/groupes — une ville peut avoir envoyé le guet hier et les armées il y a quatre jours), sans limite d'âge ; les listes d'habitants **ne sont pas fusionnées** d'une ville à l'autre ; le sont les **marques des listes** (un pseudo rouge ou vert, où et comment vu : habitant, vision, commandant, membre d'un groupe), **tous les groupes** (type, membres, indicateur « à surveiller » que seul « Groupe de … » porte) et les **armées**. Par ville : la couverture (dernier bilan, nombres d'habitants et de groupes), la **liste des habitants** (pseudo, noblesse, couleur ; Greg, 24/11/2026 : « la liste des habitants aussi ») et les **PSEUDOS** des arrivées et des départs (Greg, 24/11/2026 : « pas juste les comptes »), comparés au bilan antérieur de la MÊME ville. **Naviguer dans les jours** (Greg, 24/11/2026) : `?date=AAAA-MM-JJ` donne la situation **AU jour D** (pour chaque ville, ses bilans jusqu'à ce jour ; jamais le futur, ramené à aujourd'hui ; mal formée : 422) ; la réponse dit `as_of` (le jour demandé), `today` (le jour du jeu) et `days` (les 90 jours les plus récents qui ont un bilan dans une ville lisible, de quoi naviguer comme dans le Registre). Agrégé côté serveur : jamais le brut, la réputation, l'auteur ni le détail d'un groupe (« Fermé »…) ; la liste des habitants n'est servie que pour les villes que le rôle lit déjà ; couleurs à la date de chaque bilan (`CustomsReports::present`) ; au plus 60 bilans lus par ville. ⚠️ **Prod : `route:cache`** (route ajoutée) ; aucun `migrate`, `config/*.php`, `.env` ni paquet. Tests : `Security/CustomsProvinceTest`.

## Icônes des items (05/11/2026)

Brief `brief-icones-items.md`. Table `item_icons` : noms d'un item → référence de son image chez Celsius Online. L'Office ne stocke **aucune image**. Lecture publique : `GET item-icons?names[]=…` (200 max), clé = **nom tel que demandé** (rapprochement PHP `normalizeName` : casse et espaces ignorés, **accents significatifs**). `Cache-Control: public, max-age=86400`. ⚠️ Collation `utf8mb4_unicode_ci` refuse deux noms ne différant que par casse/accent. Admin : page Blade `/item-icons` (en français, comme tout le panneau). 🔴 **Aucun aperçu** côté frontend (IP joueur → CDN Celsius exclu par `/legal/privacy` §6). Tests : `ItemIconsTest`.

**Référentiel enrichi (13/12/2026, décisions de Greg).** `icon_ref` (texte, 40 caractères, **non unique** : plusieurs items partagent une icône) remplace `game_item_id` : c'est ce qui reste de l'adresse de l'image une fois la partie commune retirée (base du CDN, `item`, `.png`) — un numéro (`1089`), un numéro et sa variante (`1089_2`), ou un code qui commence par une lettre (`PainDEpice`). Forme : `ItemIcon::ICON_REF_REGEX`. `ItemIcon::parseIconRef()` est **la seule fonction qui lit une adresse ou une référence** (import, page, API admin) ; `iconUrl()` la seule qui en construit une ; l'adresse complète n'est jamais stockée. « Même icône » se compare **en PHP, à l'identique** (la collation ignore la casse). **Quatre colonnes de noms** (`ItemIcon::NAME_COLUMNS`) : `item_name` (singulier français), `item_name_plural`, `name_en`, `name_en_plural`, chacune unique ; **un nom n'appartient qu'à une ligne, toutes langues confondues** (`ItemIcon::nameRules`), le pluriel diffère du singulier dans chaque langue, et un nom anglais identique à un nom français de la même ligne est refusé. **« Nom déjà pris »** se juge en PHP sous `ItemIcon::foldName` (`normalizeName`, accents repliés : ce que l'index unique de MariaDB confond), jamais par un `where colonne = valeur` : même verdict sur les deux moteurs. **Page et API admin** : `ItemIcon::scopeSearch` cherche dans les quatre noms et dans `icon_ref` (`%` et `_` pris à la lettre) ; la page modifie sur place les quatre noms et la référence. **Recherche à l'export** : dans l'ordre de `NAME_COLUMNS`, la première colonne qui trouve gagne (là, les accents comptent). 🔴 **Réponse de `GET item-icons`** : `icons` ne porte que des **entiers** (références faites de chiffres seuls : c'est tout ce que lisait le site avant le 13/12/2026) ; toute autre référence arrive en texte dans `icon_refs` ; un nom n'est jamais dans les deux. **Import** : `php artisan item-icons:import` (`ItemIconImport`, fichier `database/data/item_icons_reference.json`, extrait du jeu) — **simulation sans `--force`**, relançable, lancée à la main ; 🔴 **la base gagne toujours** : l'import ne sait que créer une ligne ou remplir un nom **vide et libre** (pluriel français ; nom anglais et pluriel anglais quand l'entrée porte `name_en` / `name_en_plural`), tout le reste est compté (identiques, conflits, rejetés, noms anglais écartés) et listé ; les cinq compteurs principaux gardent pour somme le nombre d'entrées lues. Une ligne en conflit reçoit quand même ses noms anglais vides et libres (le conflit reste compté), sauf quand les deux noms français mènent à deux lignes différentes. Migration `2026_12_13_000001` : conversion en place (chaque ligne reçoit son numéro en texte ; arrêt en erreur avant tout retrait si une ligne reste sans référence) ; son `down()` **refuse** s'il existe une variante, un code ou une référence partagée. ⚠️ **Prod** : `migrate` **aussitôt après le déploiement** (tant qu'il n'est pas lancé, `GET item-icons` répond en erreur et l'export part sans illustration), puis `item-icons:import` (simulation), puis `--force` ; aucune route, `config/*.php`, `.env` ni paquet. Tests : `ItemIcons/` (`ItemIconsTest`, `ItemIconRefMigrationTest`, tests de l'import et de la correspondance).

## Mode maintenance (18/11/2026, back #89, mergée le 18/11/2026)

Brief `brief-mode-maintenance.md`. **Pas de SSH** : `scripts/maintenance.sh` dépose/retire `storage/framework/down` directement sur le serveur, **clé du serveur épinglée** (`FTP_PINNED_PUBKEY`, relevée par l'action d'envoi juste avant) ; un échec de lecture de l'état est « état inconnu » (arrêt), jamais « open » (`Unit/Enforcement/MaintenanceScriptTest`, faux `curl`). `deploy.yml` : ferme avant envoi, rouvre après (sauf si déjà fermé → mode `held`). `maintenance.yml` : ferme/rouvre à la main.

🔴 **Secret** : `MAINTENANCE_SECRET` (GitHub Secret, 16+ car. `[A-Za-z0-9_-]`). Absent → déploiement sans maintenance.
- API : 503 JSON `{message: "maintenance", retry_after: 300}` + `Retry-After`. `HandleCors` **avant** maintenance (sinon erreur réseau). Bypass : cookie natif (Blade, et site des joueurs depuis le lot B ci-dessous). 🔴 **L'en-tête `X-Maintenance-Bypass` n'existe plus** (retiré le 06/12/2026, front #197 déployé) : un secret envoyé ainsi ne donne plus aucun accès (`MaintenanceModeTest`).
- Page 503 Blade avec accès administrateur (champ masqué → `/{secret}`).
- Tests : `MaintenanceModeTest`.
- ⚠️ Prod : créer `MAINTENANCE_SECRET` dans GitHub Secrets.
- **Laissez-passer par cookie (lot B des alertes CodeQL du frontend, 06/12/2026)** : `POST /api/v1/maintenance/bypass` (`MaintenanceBypassController`), corps `{secret}`, **joignable pendant la maintenance** (`$except` du middleware). Le site des joueurs y échange le secret **tapé** par l'administrateur contre le cookie natif `laravel_maintenance` (**HttpOnly**, 12 h, `Secure` selon `session.secure`), et ne garde plus le secret ni en stockage du navigateur ni en en-tête. 🔴 Le cookie **ne contient pas le secret** (échéance + signature HMAC). 🔴 **Une seule réponse de refus** (422 `bypass_refused`) : secret faux, absent, mal formé, ou Office ouvert (la route ne dit pas s'il est fermé) ; `hash_equals` ; limiteur `maintenance-bypass` (5/min, 30/h par IP) ; rien n'est journalisé. `config/cors.php` : `supports_credentials` **vrai** (le site envoie le cookie, `withCredentials`) — **exige une origine explicite en production** (`CORS_ALLOWED_ORIGINS`, jamais `*`), gardé par `CorsTest`. Exception **revue** dans `CookieUsageTest` : seule la classe `MaintenanceModeBypassCookie`, dans ce contrôleur. Un cookie reste valable 12 h après la réouverture ; un nouveau secret l'invalide. Tests : `Maintenance/MaintenanceBypassCookieTest`. 🔴 **Connexion Office fermé** (06/12/2026) : `login()` et `refresh()` demandent leurs jetons à `/oauth/token` par une requête **interne** (`AuthController::requestOauthToken`, `app()->handle()`) qui traverse le contrôle de maintenance ; elle reprend donc **le cookie `laravel_maintenance` de la requête d'origine** (lu AVANT `handle()`), sans quoi l'administrateur au cookie recevait « Émission du jeton d'accès impossible. ». Un cookie faux ou absent reste refusé (503). ⚠️ **Prod** : `route:cache` (route ajoutée) **et** `config:cache` (`config/cors.php` modifié), après le « Deploy » vert ; aucune migration, `.env` ni paquet.

## Envoi du site

`deploy.yml` appelle l'**action d'envoi du dépôt du frontend** (`.github/actions/deploy-site`) par son **commit complet** (commentaire `# front #NNN`), pour l'envoi et pour la commande `pin` : certificat du serveur vérifié **pendant la négociation TLS** (Node, chaîne et nom, sur le port 443 de l'hébergement : aucune connexion non vérifiée ; adresse de connexion d'abord, puis le secret `FTP_CERT_NAME`) ; `curl` vérifie lui-même chaîne et nom sur le port 21 (`connect-to`, intermédiaires vérifiés) et contrôle la clé publique épinglée avant tout identifiant. Aucun `::add-mask::` : les entrées viennent de `secrets.*` ; un secret avec un blanc en tête ou en fin est **refusé**, jamais rogné ; les refus ne donnent que le code de l'erreur (journaux publics). `scripts/maintenance.sh` (script shell, hors de l'action) **vérifie lui-même chaîne et nom** avec `curl`, comme l'envoi, **sans `--insecure`** (06/12/2026) : l'URL porte le nom du certificat et `--connect-to` renvoie la connexion vers l'adresse réelle ; `--cacert` donne les intermédiaires que la commande `pin` a vérifiés sur le port 443 et dépose dans le dossier temporaire du runner (`cert-name-file`, `cert-chain-file`, front #199) ; la clé épinglée reste contrôlée à chaque connexion. Le nom ne passe jamais par une sortie ni par le journal. Garde : `WorkflowSecurityTest`, `MaintenanceScriptTest`. **Le secret `MAINTENANCE_SECRET` exige 32 caractères au moins** (`[A-Za-z0-9_-]`, une seule règle dans le script, appelée par `deploy.yml` avant toute connexion). Elle n'envoie que ce qui change, sur 4 connexions ; fichier d'état au format de l'ancienne action (à ne pas supprimer) ; un **état d'intention** est écrit avant le premier transfert, de sorte qu'un envoi interrompu puis un commit annulé ramènent le serveur à l'état voulu. Supprimé seulement ce qui est suivi, non exclu et absent du dépôt (un dossier retiré n'est supprimé que vide) ; un fichier **exclu** ou ajouté à la main n'est jamais touché. Voir `DECISIONS.md` (dont le réépinglage et ses risques : renommage du dépôt du frontend).

**Ordre dans le job `deploy`** : contrôle du secret, `Vérifier le certificat du serveur` (clé relevée), puis fermeture de l'Office (`maintenance.sh`, qui exige cette clé), envoi, réouverture, sondes. Un certificat refusé arrête tout **avant** la fermeture. Le job `retard` (sans accès aux identifiants d'envoi, `continue-on-error`) compare le dossier de l'action entre le commit épinglé et la tête de `main` du frontend et avertit sur Discord, sans bloquer. `concurrency` (`deploy-production`, `queue: max`, jamais d'annulation) commune au déploiement et au workflow « Maintenance ». Tous les workflows désignent leurs actions **par commit** avec un jeton `contents: read` — gardé par `Unit/Enforcement/WorkflowSecurityTest` (le même commit de l'action d'envoi aux trois endroits, certificat vérifié avant la fermeture, file d'attente, délais).

**Construction et envoi séparés** : le job `build` (`npm ci`, Vite) ne reçoit **aucun secret** et transmet `public/build` en archive ; le job `deploy`, qui détient les secrets, n'installe aucun paquet, n'extrait que ce dossier et le contrôle **avant** de fermer l'Office (un fichier manquant serait supprimé du serveur). Cela protège les secrets, pas le contenu : un paquet compromis pourrait encore altérer les ressources construites.

**Redirections** (étape « Vérifier la redirection… ») : nouvel essai (5 fois, 5 s) pour les seules erreurs **réseau** ; une réponse du serveur n'est jamais rejouée (`Unit/Enforcement/RedirectProbeTest`, faux `curl`).

## Commandes destructrices en production

`DB::prohibitDestructiveCommands` (`AppServiceProvider`) : `migrate:fresh`, `migrate:refresh`, `migrate:reset`, **`migrate:rollback`** et `db:wipe` sont refusées en production, `--force` compris. Une migration se défait donc par une nouvelle migration. Garde-fou `Feature/Enforcement/DestructiveCommandsTest`. Client OAuth : `db:seed --class=PassportClientSeeder --force` (README, « Production »).

## Sondes de routes après déploiement (25/11/2026)

Piste 4 de `admin/echanges/ameliorations-cc/` (arbitrée par Cowork). Une route **ajoutée** reste en **404** en production tant que `php artisan route:cache` n'est pas lancé en SSH **après** le déploiement (back #57, #110, #113) ; le workflow n'a pas de SSH. `scripts/probe-routes.txt` (une ligne par route : `MÉTHODE chemin code-attendu`) est lu par `scripts/probe-routes.sh`, appelé par l'étape « Sonder les routes de l'API » de `deploy.yml` : elle **ne bloque pas** (une route neuve en 404 est attendue), écrit un avertissement et **alerte le salon admin/mod** avec la liste. 🔴 **Toute PR qui ajoute une route ajoute sa ligne** (le seul geste à ne pas oublier) ; vérifier le code réel avec le script avant de commiter. Jamais `auth/login` dans la liste (limiteur anti-force-brute, et O2Switch laisse les 429 pendre) ; jamais une route qui écrit ou envoie un email avec un corps vide. ⚠️ `route:cache` **une fois le « Deploy » vert** : lancé pendant l'envoi des fichiers, il ne voit pas les nouvelles routes (vécu le 25/11/2026). Après lui : `bash scripts/probe-routes.sh --tout`.

🔴 **Les `POST` ne sont pas joués par GitHub** (12/12/2026, décision de Greg) : la protection de l'hébergeur les bloque depuis ses machines, et on ne touche pas à cette protection. `bash scripts/probe-routes.sh` joue les `GET` seuls (les deux workflows) ; **`--tout` joue la liste entière, depuis un poste de développement, après chaque déploiement du backend**. Une route `POST` neuve sans `route:cache` n'est donc signalée que par ce passage.

**Sondes à la réouverture** (12/12/2026, Q16) : un déploiement qui laisse l'Office **fermé** (workflow « Maintenance », action `down`, puis déploiement) saute les sondes de l'origine canonique, du CORS et des routes. L'action **`up`** du workflow « Maintenance » les lance maintenant. Elles vivent dans `scripts/probe-origin.sh`, `scripts/probe-cors.sh` et `scripts/probe-routes.sh`, **appelés par `deploy.yml` ET `maintenance.yml`** (une seule définition). Origine et CORS font échouer le travail (l'Office est déjà rouvert : l'échec dit qu'il l'est mal), les routes n'avertissent que et alertent le salon admin/mod (secret `DISCORD_ADMIN_WEBHOOK_URL`, déclaré dans les deux workflows).

**Sonde des routes : ce que dit l'alerte** (12/12/2026). Une page HTML placée devant l'application (pas l'application : réponse en `text/html`) répond 503 aux `POST` de la sonde lancée depuis GitHub ; le blocage n'est pas passager, et le détail des observations reste dans le suivi, pas dans ce dépôt public. `probe-routes.sh` : (1) chaque route a trois essais à 5 s d'écart sur un 429, 502, 503 ou sans réponse ; il n'y a plus de passes différées, qui ne levaient pas ce blocage ; (2) il écrit l'avertissement, le titre de l'alerte (`headline`) et la sortie `advice` : un 503 en page HTML dit « **pare-feu de l'hébergeur, routes non vérifiées** », pas « route cassée » ; le conseil `route:cache` n'accompagne qu'un 404 ; un 429, un 502, un 503 de l'application ou une absence de réponse disent « non vérifiées » ; tout autre code renvoie au journal ; l'alerte Discord part dans tous ces cas ; (3) le journal du travail garde le type, la taille, `Retry-After` et le début du corps JSON ou le `<title>`, **aucun nom d'en-tête** (certains nomment les outils de l'hébergeur). Ce que la sortie `failed` porte reste des codes seulement. Tests : `ProbeRoutesScriptTest` (faux `curl`, jamais le vrai serveur).

**Diagnostic d'une réponse inattendue** (06/12/2026, après trois `POST auth/*` en 503 passagers dont la cause n'a pas pu être établie) : chaque essai raté (429, 502, 503, connexion tombée) laisse une ligne au **journal du travail** — code, type de contenu, `Retry-After`, taille du corps — et un écart final y ajoute le début du corps **s'il est en JSON** (la réponse de l'application, chemins `/home/…` masqués) ou, d'une page HTML (l'hébergeur), son seul `<title>`. 🔴 **Jamais** le nom du serveur ni d'autres en-têtes, et **rien de tout cela dans `failed`**, qui part sur Discord. Tests : `Unit/Enforcement/ProbeRoutesScriptTest` (faux `curl` et faux `sleep`).

## Annonces du site (18/11/2026, back #91, mergée le 18/11/2026)

Annonce de maintenance défilante. Table `site_announcements` : message FR/EN (500 car.), échéance `exact`/`period`/null, visibilité `visible_from`/`visible_until`, `is_active`. Dates en UTC, saisies à Paris.

Marqueur `{quand}`/`{when}` remplacé par l'API (dates formatées, « cette semaine »/« la semaine prochaine »). **Une seule annonce à la fois** (maintenance la plus proche d'abord). API publique `GET announcements/current`, cache 60s. Admin Blade `/announcements`. Tests : `AnnouncementsTest`. ⚠️ Prod : `migrate` + `route:cache`.

### Relais sur Discord (05/12/2026)

Le début et la fin d'une maintenance annoncée sont signalés sur le salon des annonces techniques, **en français seulement**. `announcements:notify` (chaque minute, `evenInMaintenanceMode()`, verrou de 5 min) → `MaintenanceNotifier` ; envoi par `DiscordTech`.

| Règle | Détail |
|---|---|
| Quelles annonces | actives, `exact`. La **visibilité du bandeau ne compte pas** : une annonce visible très loin dans le futur sert d'essai complet sans rien montrer aux joueurs |
| Déclencheur | les heures **prévues** ; un déploiement n'envoie rien |
| Retard | au-delà de **30 min** après l'heure prévue, jamais envoyé (anciennes annonces, annonce créée ou réactivée trop tard, cron arrêté) ; la fermeture n'est plus annoncée après l'heure de fin si l'Office est ouvert |
| Fin | seulement si « début » est parti et s'il y a une heure de fin ; Office encore en maintenance : **attend la réouverture, 6 h au plus**, puis 30 min de nouvelles tentatives |
| Une seule fois | `start_notified_at` / `end_notified_at`, réservés avant l'envoi. Déplacer une heure **vers le futur** réarme le message (hook `saving` du modèle). **Annonce réutilisée** : si le cycle précédent est achevé (`end_notified_at` posé) et que l'on déplace le début ET la fin vers une fin future, les **deux** messages repartent, même avec un début « maintenant » (qui n'est pas strictement futur) ; une simple prolongation ne renvoie pas la fermeture |
| Échec | nouvel essai à chaque passage ; journal au niveau `error` au premier échec et à l'abandon, **sans l'adresse** (ni message d'exception) |

`DISCORD_TECH_WEBHOOK_URL` (`config/services.php`) : absente, rien n'est envoyé, une ligne de journal par message dû. Essai du webhook : `announcements:discord-test`. Avant `migrate`, la commande se tait. Aucune donnée personnelle : le texte est celui de l'administrateur. Tests : `DiscordAnnouncementsTest`. ⚠️ **Prod** : `migrate`, variable, `config:cache` ; aucune route ni paquet.

## Tests

`docker exec odc-backend php artisan test` — le décompte s'affiche à la fin de la suite et dans la CI : **plus recopié** dans le `README.md` (25/11/2026, `scripts/docs-sync-check.sh` le refuse). `CharacterFactory` utilise `RAND()` MySQL → passer `city_id: null` en test (incompatible SQLite). Factories Kingdom/Province/City disponibles. Lien signé : `URL::temporarySignedRoute(…)` plutôt que parser l'email. **Aucun `.env.testing`** : les réglages dont les tests dépendent sont dans `phpunit.xml`, la paire de clés Passport est fabriquée par `tests/TestCase.php` (détail et pièges : `docs/TESTS.md`).

## Contraintes projet

- **Aucun texte en dur** — `__()` partout, `lang/fr` complet, `lang/en` seulement pour l'anglais réel. Blade en français, sans bascule de langue.
- Ne jamais committer `.env`/credentials.
- **Pint** — Lancer Pint uniquement sur les fichiers **créés** dans la PR. Ne jamais lancer Pint sur un fichier existant dont on ne modifie que quelques lignes — le réalignement noie le diff. (`pint.json` n'impose plus l'alignement des `=>`, mais la règle reste : fichiers créés seulement.)
