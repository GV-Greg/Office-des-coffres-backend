# Changelog — Office des Coffres (backend)

Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/). Une entrée par PR vers
`main` (`master` avant le 09/08/2026, voir `admin/strategies/git.md` §10 — ou merge direct pour les
deux entrées antérieures aux PR GitHub), datée du jour du **commit** et sans numéro de PR (inconnu à
ce moment ; le squash l'ajoute au commit de `main`). Une PR fusionnée plus tard garde cette date. Les
entrées plus anciennes portent la date de merge et le numéro. Pas de versionnage sémantique — chaque
merge sur `main` déclenche un déploiement. L'historique détaillé (raisonnement, incidents,
décisions) vit dans `admin/suivi/*.md` et `admin/archives/` à la racine du workspace ; ce fichier
n'en retient que le résumé daté.

## [2027-01-02] — Mise à jour de sécurité : douze paquets Composer

### Security
- Seul `composer.lock` change. Deux paquets portaient des avis de gravité haute, qui bloquaient l'audit des paquets depuis le 30/12/2026 : `egulias/email-validator` 4.0.4 → 4.0.7 (validation des adresses e-mail) et `masterminds/html5` 2.12.0 → 2.15.1.
- Sept autres paquets portaient des avis de gravité moyenne ou basse : `league/commonmark` 2.10.7 → 2.13.3, `nesbot/carbon` 3.15.2 → 3.17.0, `vlucas/phpdotenv` 5.8.0 → 5.8.1, `lcobucci/jwt` 5.6.1 → 5.7.2, `nette/utils` 4.1.6 → 4.1.7, `symfony/error-handler` 8.1.10 → 8.2.3, `laravel/pint` 1.29.3 → 1.33.0 (outil de développement). Trois paquets Symfony suivent (`clock` 8.2.3, `translation` 8.1.16, `var-dumper` 8.1.16).
- Après la mise à jour, l'audit Composer ne relève plus aucun avis.

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `composer install --no-dev` (`vendor/` ne part jamais par FTP), puis `bash scripts/probe-routes.sh --tout`. Ni route, ni migration, ni configuration.

## [2026-12-24] — Le Carrousel : les quatre types d'épreuve (éteints)

### Added
- **Types d'épreuve** course, duel, prouesse et mêlée dans `anim_activity_types`, rattachés à `carrousel`, semés **inactifs** ; chacun s'active à `/anim`, qui écrit « sans effet tant que le Carrousel est inactif » à côté tant qu'il l'est.
- ⚠️ **Après le déploiement, en SSH** : `php artisan migrate --force`, puis `php artisan route:cache` (route neuve).
- **API** : `GET anim/carrousel-event-types` (avec compte) : les types actifs, aucun si le Carrousel est éteint. Aucune épreuve n'est encore enregistrée.

### Changed
- `GET anim/activity-types` : garde de déploiement sur `parent_id` retirée (la migration est passée partout).

## [2026-12-21] — Le Carrousel : la compétition (interrupteur éteint)

### Added
- **Compétition du Carrousel** (`anim_carrousel_competitions`, `CarrouselCompetitions`) : un personnage crée une compétition (nom, adresse, lieu, décor), la retrouve, la modifie, la clôt, la rouvre et la supprime. Toujours avec un compte ; plusieurs compétitions ouvertes à la fois. Aucune épreuve à ce lot.
- **API** : `GET anim/carrousel-competitions/{slug}` (page partagée, sans compte, dès la création) ; avec un compte, `GET anim/carrousel-slug`, `GET` et `POST characters/{id}/carrousel-competitions`, `PATCH` et `DELETE carrousel-competitions/{id}`, `POST …/close`, `POST …/reopen`. Messages de refus en français et en anglais.
- **Interrupteur à deux niveaux** : `anim_activity_types.parent_id` ; le type `carrousel` est semé **inactif**. À `/anim`, une ligne dépendante se lit en retrait sous son entrée de menu.
- **Vie des données** : à la suppression d'un compte ou d'un personnage, ses compétitions ouvertes sont closes, puis le lien est vidé (elles restent en ligne, sans nom d'organisateur). `anim:close-inactive` les clôt après 30 jours sans action ; `anim:purge-closed` retire celles qui n'ont plus de personnage rattaché, 10 ans après leur clôture.
- **Administration** : une ligne par compétition à `/anim` (nom, organisateur, date, état), sans geste ; création et clôture dans l'« Activité récente ».
- **Export du compte** : section `carrousel_competitions` du JSON (nom, adresse, lieu, décor, dates, état) ; au PDF, une ligne par compétition (nom, adresse, lieu, dates, jamais le décor) pour le personnage qui en a : seule section détaillée du résumé (`AccountExportPdf::DETAILED_WHEN_PRESENT`).

### Changed
- `GET anim/activity-types` ne rend que les entrées de menu (lignes sans `parent_id`). Garde de déploiement : tant que la colonne n'existe pas (code arrivé avant `migrate`), la liste se lit sans ce filtre et le menu d'Animation ne tombe pas ; à retirer au lot suivant.
- `AnimKinds` dit pour chaque genre s'il a un mode sans compte et ce que la purge peut y prendre (`purgeable()`) ; rien ne change pour Décode le code ni pour la Grille des lots (5 ans, activités sans compte seulement).

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `php artisan migrate --force`, puis `php artisan route:cache`, puis `bash scripts/probe-routes.sh --tout`. Ni configuration, ni paquet. Le Carrousel reste éteint : ne pas l'activer à `/anim`.

## [2026-12-21] — Mise à jour de sécurité : phpseclib 4.0.5

### Security
- `phpseclib/phpseclib` passe de 4.0.4 à 4.0.5 (dépendance de Passport ; seul `composer.lock` change) : la version corrige les avis de gravité haute que l'audit des paquets relevait. Aucun code du projet n'appelle ses fonctions SSH ou SFTP.

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `composer install --no-dev` (`vendor/` ne part jamais par FTP). Ni route, ni migration, ni configuration.

## [2026-12-19] — Livre des naissances : le multiplicateur

### Added
- **Multiplicateur** : une naissance s'inscrit avec `times` (entier de 1 à 10, `Livestock::MAX_TIMES`), le nombre de fois que la même opération a été faite ce jour-là ; `quantity`, `taken` et `wasted` restent ceux d'une opération, bornes inchangées. `times` absent vaut 1 (un site encore en cache pendant le déploiement reste servi). Il est gardé dans le `payload` chiffré.
- Une naissance inscrite avant le multiplicateur est servie avec `times: 1`, sans migration.

### Changed
- `scripts/test-fast.sh` vise par défaut le conteneur `atelier-odc-backend` (l'ancien `odc-backend` n'existe plus) ; `README.md` et `docs/TESTS.md` citent les mêmes conteneurs (`atelier-odc-backend`, `atelier-odc-db`).

### Déploiement
- Rien à lancer en SSH : ni route, ni migration, ni configuration, ni paquet.

## [2026-12-19] — Sonde des routes : les trois routes de lecture du Registre financier

### Changed
- `scripts/probe-routes.txt` : `finance/registry`, `finance/registry/days/{date}` et `finance/mandates/{mandate}` sont sondées après chaque déploiement (401 sans jeton). Codes vérifiés en production avant le commit (18 routes sur 18).

## [2026-12-19] — Registre financier : la lecture, par le bailli, le dirigeant et les anciens titulaires

### Added
- **Lecture du Registre financier** (`FinanceRegistryReader`) : le bailli et le dirigeant en fonction lisent tous les jours inscrits de leur province, depuis toujours ; un ancien bailli ou dirigeant relit la période de son mandat (de son entrée en fonction au jour où il a pris fin, exclu), jamais un mandat révoqué. Jamais un auteur, jamais un bilan remplacé.
- **API** `GET characters/{id}/finance/registry` (chaque jour en résumé : trésorerie et totaux ; le détail des comptes à partir de la veille de l'entrée en fonction du lecteur, avec les naissances et les prix de la nourriture), `GET …/finance/registry/days/{date}` (un jour plus ancien, en entier, avec sa veille), `GET …/finance/mandates/{mandate}` (un mandat passé, lecture seule ; 403, jamais 404). `GET characters/{id}/finance` dit aussi `read` et `past_mandates`.
- Message de refus `finance_not_reader` (français et anglais).

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `php artisan route:cache` (trois routes), puis `bash scripts/probe-routes.sh --tout`. Ni migration, ni configuration, ni paquet.

## [2026-12-18] — Registre financier : le bailli inscrit le bilan d'un jour

### Added
- **Table `finance_reports`** (catégorie C, contenu chiffré, ajout seul) : les comptes d'un jour d'une province, leurs totaux, la trésorerie et le cheptel. Jamais le texte collé ni les « Derniers événements ».
- **API** `GET characters/{id}/finance`, `GET …/finance/days/{date}` (inscription en place sans auteur, veille inscrite, naissances et prix du jour), `POST …/finance/reports` : un jour du mandat jusqu'à aujourd'hui ; même contenu, rien n'est créé ; autre contenu, 409 puis remplacement confirmé. Refus si une section ne tombe pas sur son total.
- **Journal d'administration** : « Bilan financier inscrit » et « Bilan financier remplacé ».
- **Journal de la politique** : entrée substantielle `2026-12-17-registre-financier` (« le bailli pourra inscrire » : au lancement, le site grise encore « Inscrire au registre »).

### Changed
- **Export du compte** (JSON et PDF) : la phrase des données rattachées au poste cite aussi les bilans du Registre financier (texte validé par Greg).

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `php artisan migrate --force` (1 table), puis `php artisan route:cache`, puis `bash scripts/probe-routes.sh --tout`. Ni configuration, ni paquet. `php artisan policy:notify 2026-12-17-registre-financier` une fois le texte de la politique en ligne (PR frontend).

## [2026-12-18] — Paquets : correctif de sécurité de Guzzle

### Security
- **`guzzlehttp/guzzle` 7.19.1** (avec `guzzlehttp/promises` 2.6.2 et `guzzlehttp/psr7` 2.13.8) : avis « high » du 17/12/2026 (en-tête `Proxy` d'une requête pris pour le mandataire HTTP), et trois avis plus légers du même paquet. Correctifs seulement, dans la même série ; `composer.json` inchangé.

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `composer install --no-dev`. Le dossier `vendor/` n'est jamais envoyé : sans cette commande, la production garde l'ancien Guzzle. Ni migration, ni route, ni configuration.

## [2026-12-17] — Paquets : correctifs de Symfony et de Vite

### Security
- **Symfony 8.1.15** : `http-foundation`, `http-kernel`, `mailer`, `mime`, `psr-http-message-bridge` et `routing`. Correctifs seulement, dans la même série ; `composer.json` inchangé.
- **Vite 6.4.6** (construction des ressources, jamais en production) ; `package.json` inchangé.

### Déploiement
- 🔴 En SSH, une fois le déploiement terminé : `composer install --no-dev`. Le dossier `vendor/` n'est jamais envoyé : sans cette commande, la production garde les anciens paquets. Ni migration, ni route, ni configuration.

## [2026-12-16] — Bilan des stocks : les Réserves

### Added
- **Réserves** (un nom, des quantités par objet) aux trois niveaux d'inventaire : `character_inventory_reserves` (supprimées avec le personnage), `city_inventory_reserves` et `province_inventory_reserves` (rattachées au poste, sans aucune colonne d'auteur). Contenu chiffré, une ligne par réserve. `InventoryReserves` en est le seul écrivain : mêmes droits que les réglages (le dirigeant lit), écriture à version par réserve (409 `reserve_version_conflict` avec la liste à jour), 20 actives et 200 en tout par niveau.
- **Routes** `GET`/`POST characters/{id}/inventory-reserves/{niveau}` et `PUT …/{niveau}/{réserve}`. Aucune route de suppression : une réserve se désactive. `inventory-scopes` annonce `reserves: true` : le frontend n'affiche le bloc qu'à cette annonce.
- **Registre des stocks** : colonne chiffrée `reserves` sur les deux tables d'inscriptions. Une inscription du jour copie les réserves actives, lues en base ; une inscription à une date passée garde celles que le titulaire a notées pour ce jour-là (`reserves` du `POST`). Le même inventaire avec d'autres réserves demande confirmation (409 `registry_reserves_need_confirmation`). `null` = l'inscription n'en dit rien.
- **Export du compte** : section `inventory_reserves` du JSON, hors du PDF résumé.
- **Journal de la politique** : entrée `2026-12-16-reserves-bilan-des-stocks`, **substantielle**.

### Fixed
- **Registre des stocks** : `replaced` ne nomme plus le rédacteur qui a corrigé sa propre inscription, seulement un autre personnage, comme le dit la politique. Le rédacteur précédent reste nommé même si son successeur s'est corrigé ensuite.

### Changed
- `module-data:check` : `ENCRYPTED_COLUMNS` accepte plusieurs colonnes chiffrées par table.
- **Export du compte** : la phrase sur les données d'une ville ou d'une province (`not_included.shared_data`) cite les réserves et dit que ces données sont rattachées au poste.

### Tests
- `Inventory/InventoryReservesTest` ; garde-fous complétés (cycle de vie, export, parité du PDF, taille des colonnes chiffrées, non-consultation, journal d'administration : les trois tables lui sont interdites).

### Déploiement
- **À fusionner après la PR du frontend qui porte le texte de la politique.** Une fois le déploiement terminé, aussitôt en SSH : `php artisan migrate --force` (d'ici là, une inscription au registre échoue), puis `php artisan route:cache`. Ensuite `bash scripts/probe-routes.sh --tout`, `php artisan module-data:check`, et `php artisan policy:notify 2026-12-16-reserves-bilan-des-stocks`. Aucun `config/*.php`, `.env` ni paquet.

## [2026-12-14] — Salle des gardes : prévôt et connétable, le jour même ou la veille

### Changed
- **Registre de douane** : le prévôt et le connétable saisissent ou corrigent un bilan pour le jour du jeu même ou la veille, pas plus loin (`CustomsAccess::BACKDATE_DAYS` passe de 7 à 1), pour corriger un relevé existant comme pour inscrire un jour manquant. `customs-access` annonce donc `earliest_day` = la veille. Le refus `report_date_out_of_range` le dit, en français et en anglais.
- **Journal de la politique** : entrée `2026-12-14-prevot-connetable-la-veille`, non substantielle (aucun e-mail).
- **Documentation du module Sécurité** (`docs/ARCHITECTURE.md`, commentaires de `CustomsProvinceOverview` et de `CustomsReportController::province`, titre d'un test) : la liste des habitants est servie par ville, aux seules villes que le rôle lit déjà ; tous les groupes sont fusionnés ; le retrait des visions ou des armées et groupes d'un bilan (`remove_sections`) est décrit. Aucun changement de comportement sur ces points.

## [2026-12-14] — Tableau de bord : toute action faite avec un compte, sans son contenu

### Added
- **Journal du tableau de bord** : domaine **Sécurité** (bilan de défense saisi, complété ou corrigé ; entrée ajoutée à une liste, sans dire laquelle ; demande de douanier, douanier validé, refusé, révoqué ; réglage des douaniers), adresse confirmée, mandat refusé et révoqué, poste du conseil déclaré, pris et quitté, relevé de mines remplacé, inventaire d'une ville enregistré (seulement quand son auteur est sûr). Chaque ligne dit qui, où et quand, jamais le contenu.
- **Colonnes permises** : `DashboardJournal::COLUMNS` liste, par table sensible, les seules colonnes que le journal lit ; `FORBIDDEN_TABLES`, les tables qu'il n'ouvre jamais. Les tables liées (auteur, lieu, poste) sont réduites au pseudo ou au nom. `DashboardJournalColumnsTest` écoute chaque requête du journal et échoue sur toute autre colonne.
- **Journal de la politique** : entrée `2026-12-14-journal-d-administration`, non substantielle (aucun e-mail).

### Changed
- Une demande de mandat garde sa ligne une fois traitée.
- **Animation** : les lignes « lancée », « tirée », « clôturée » et « clôturée sans tirage » nomment l'organisateur, comme la ligne de création.
- **Moins de requêtes** : les mandats, les périodes de poste et les douaniers sont lus une fois par table ; les personnages, les villes, les provinces et les postes cités sont lus une fois pour tout le journal, sans relation chargée. Mesuré sur la base d'essai : 102 requêtes avant, 66 après, pour la page entière.
- `docs/DECISIONS.md` : « Journal d'administration : qui, où, quand, jamais le contenu ».

### Removed
- **Animation** : les lignes « Coffre percé » et « Lot attribué » sortent du journal, qui ne montre plus que la création, le lancement, le tirage et la clôture d'une activité.

### Tests
- `Enforcement/DashboardJournalColumnsTest` ; `DashboardJournalTest` et `DashboardSpecificTest` adaptés ; en-têtes d'`InventoryNotConsultableTest` et de `SecurityNotConsultableTest` : ils ne regardent pas `App\Services`.

### Déploiement
- Ni migration, ni route, ni configuration, ni paquet : rien à lancer en SSH. **À fusionner après la PR du frontend qui porte le texte de la politique.**

## [2026-12-14] — Tableau de bord : journal complété, filtre par domaine, un bloc par jour

### Added
- **Journal du tableau de bord d'administration** : inscriptions au Registre des stocks (province et ville, « remplacés » quand l'inscription en remplace une autre), naissances déclarées et retirées, prix du bétail enregistrés et modifiés, prix des mines corrigés. Chaque ligne dit le lieu et l'auteur ; le contenu chiffré d'un inventaire ou d'une naissance n'est jamais lu.
- **Filtre par domaine** (Tout, Comptes, Mandats, Économie, Animation) par le paramètre d'adresse `domain`.
- **Animation** : badge « Avec compte » / « Sans compte » sur chaque ligne ; « Grille clôturée sans tirage » quand la grille est close sans avoir été tirée.

### Changed
- Le journal montre les **30 derniers jours** au lieu des 20 derniers événements, regroupés en **un bloc par jour** : le jour en cours ouvert (présent même vide), les autres fermés ; l'heure de chaque ligne remplace « il y a… ». Chaque source est limitée à 300 lignes ; un bandeau le dit si une source les dépasse.
- Les sources du journal quittent `DashboardController` pour `App\Services\DashboardJournal`.

### Tests
- `DashboardJournalTest`, `DashboardJournalMinePricesTest` ; `DashboardSpecificTest` adapté à la fenêtre de 30 jours.

### Déploiement
- Ni migration, ni route, ni configuration, ni paquet : rien à lancer en SSH.

## [2026-12-14] — Référentiel d'icônes : noms anglais dans le fichier de référence

### Changed
- **`database/data/item_icons_reference.json`** : 734 entrées reçoivent `name_en` et 264 `name_en_plural`, relevés sur le serveur anglais du jeu et validés un à un quand ils étaient déduits. Aucun pluriel anglais n'est déduit : la place reste vide tant que le jeu n'en montre pas. Aucune entrée ajoutée ni retirée, aucun nom français ni adresse changés.

### Déploiement
- Ni migration, ni route, ni configuration, ni paquet. Pour enregistrer ces noms : `php artisan item-icons:import` (simulation, lire les comptes), puis `--force`. Un nom anglais n'entre que dans une place vide : rien de saisi à la main n'est remplacé.

## [2026-12-14] — Référentiel d'icônes : recherche, noms anglais sur la page, unicité des noms, import des noms anglais

### Added
- **Page d'administration `/item-icons`** : champs « Nom anglais » et « Pluriel anglais », à l'ajout et à la modification ; le tableau range le singulier et le pluriel dans une même colonne par langue, et les cinq champs d'une ligne se modifient sur place.
- **Import** : une entrée du fichier peut porter `name_en` et `name_en_plural` ; `item-icons:import` n'écrit un nom anglais que si sa place est vide et que le nom est libre, jamais à la place d'un autre. Une ligne en conflit (référence différente, nom français sans place libre ou trop proche) reçoit quand même ses noms anglais, et le conflit reste compté ; rien n'est ajouté quand les deux noms français mènent à deux lignes différentes. Le rapport compte les pluriels français ajoutés, les noms anglais écrits et les noms anglais écartés ; au-delà de 20 lignes enrichies, leur liste ne s'affiche qu'avec `-v`. Le fichier du dépôt ne porte pas encore de nom anglais.

### Changed
- **Recherche** (page et API admin) : dans les quatre noms et dans la référence de l'icône ; `%` et `_` sont pris à la lettre.
- **Unicité des noms** : « nom déjà pris » se juge en PHP sous la forme que la base confond (casse, espaces doubles, accents), et plus par la collation du moteur : même verdict sur MariaDB et SQLite, et un message à la place d'une erreur de base.

### Tests
- Table de cas jumelle de la forme d'une référence, jouée à l'identique dans le site (`ItemIconRefTwinTest`).

### Déploiement
- Rien à lancer : ni migration, ni route, ni configuration, ni paquet.

## [2026-12-13] — Référentiel d'icônes enrichi : variantes, images sans numéro, noms anglais, import

### Added
- **Import du référentiel du jeu** : `php artisan item-icons:import` lit `database/data/item_icons_reference.json` (750 items). Simulation sans `--force` ; relançable ; les données déjà en base gagnent toujours (créés, identiques, enrichis, conflits et rejetés sont comptés et listés).
- **Noms anglais** : `name_en` et `name_en_plural`, uniques ; un nom n'appartient qu'à une ligne, toutes langues confondues.
- **`GET item-icons`** : nouvelle clé `icon_refs` (nom → référence en texte) pour les icônes à variante ou sans numéro.

### Changed
- **`icon_ref` remplace `game_item_id`** : un numéro (`1089`), un numéro et sa variante (`1089_2`) ou un code (`PainDEpice`) ; plusieurs items peuvent partager une icône. Les lignes existantes sont converties par la migration.
- **Recherche d'une icône** : singulier français, pluriel français, singulier anglais, pluriel anglais ; `icons` garde ses entiers.
- **Page d'administration et API admin** : le champ de l'image reçoit une adresse complète ou une référence ; seule la référence est rangée.

### Déploiement
- `php artisan migrate` **aussitôt après le déploiement**, puis `php artisan item-icons:import` (simulation), puis `--force`.

## [2026-12-12] — La sonde des routes ne joue plus les POST depuis GitHub

### Changed
- **Sonde des routes** : `probe-routes.sh` joue les `GET` seuls (déploiement et réouverture) ; la protection de l'hébergeur bloque les `POST` depuis GitHub, et elle n'est pas modifiée. `--tout` joue la liste entière depuis un poste de développement.
- **Alerte** : une page HTML en 503 dit « pare-feu de l'hébergeur, routes non vérifiées » ; le titre du message suit le cas.
- **Passes à 90 s** retirées : elles ne levaient pas le blocage.

### Removed
- Les noms d'en-têtes au journal du travail (certains nomment les outils de l'hébergeur, et le journal est public).

## [2026-12-12] — Les tâches planifiées relisent avant d'agir

### Fixed
- **Purge des comptes** (`accounts:purge`) : préavis et rappels sont vérifiés sur le compte relu, avant l'envoi puis avant l'enregistrement. Le résumé compte les comptes conservés.
- **Clôture automatique des activités** (`anim:close-inactive`) : chaque activité est relue à son tour ; close ou relancée entre-temps, elle n'est pas touchée.
- **Douaniers inactifs** (`customs:inactivity`) : le douanier est relu avant l'avis, avant son enregistrement et avant la révocation.
- **Saisie d'un bilan de douane** : le compteur et l'avis d'inactivité sont toujours remis à zéro en base.

### Added
- **Tests** : un relevé de mine plus court qui corrige une valeur est accepté ; seul l'auteur d'une naissance peut la retirer.

## [2026-12-12] — La purge relit chaque compte avant de le supprimer

### Fixed
- **Purge des comptes** (`accounts:purge`) : les conditions de suppression sont vérifiées sur le compte relu et verrouillé au moment de le supprimer. Un compte qui ne les remplit plus est gardé (« conservé : a changé ») et le passage continue.

## [2026-12-12] — Renvoi de l'e-mail de confirmation après la réponse, middlewares inutilisés retirés

### Security
- **Renvoi de l'e-mail de confirmation** (`auth/resend-verification`) : la recherche du compte et l'envoi passent **après la réponse**, comme pour « mot de passe oublié ». L'envoi ne précède plus la réponse, pour que sa durée ne dise pas si un compte attend sa confirmation, et un envoi qui échoue ne rend plus d'erreur 500 (le journal garde la classe de l'erreur, jamais l'adresse). Le test prouve l'ordre (réponse avant envoi), pas la durée vue par le visiteur.

- **Panneau** : une session ne vaut que pour le mot de passe avec lequel elle a été ouverte. Après un changement ou une réinitialisation, la session qui fait le changement reste ouverte, les autres sont fermées.

### Removed
- `app/Http/Middleware/TrustProxies.php` et `TrustHosts.php` : branchés nulle part, leur présence laissait croire que les en-têtes transmis étaient configurés. Aucun changement de comportement.
- Une ligne sans effet du changement de mot de passe depuis le profil, et son commentaire. Aucun changement de comportement.

### Added
- **Tests** : après un changement de mot de passe, par les quatre voies, l'ancien cookie « se souvenir de moi » et les autres sessions du panneau sont refusés.

## [2026-12-12] — Tableau de bord du panneau, réponse des prix des mines, `phpunit` déclaré

### Fixed
- **Tableau de bord, alerte d'inactivité** : la ligne affichait le texte brut « :days j restant » ; elle dit maintenant le nombre de jours (« 6 j restant »). Le contrôleur fournissait `days_left` alors que le texte attend `:days`.
- **Tableau de bord, encadré des mandats expirants** : le lien affichait la clé de traduction `mandates.admin.nav_running` ; il porte le libellé « En cours » (`tab_running`) et mène toujours à la page des mandats en cours.
- **Tableau de bord, fil d'activité** : l'événement « mandat expiré » menait à la page des refus et révocations, où ce mandat ne figure pas ; il mène à la page « Historique » de la province du mandat (la ville pour un maire).

### Changed
- **Réponse des prix des mines** : le `POST`, le `PUT`, la liste et le jeu en vigueur rendent la même forme, qui ajoute `province` (`id`, `name`) à `province_id`. Le frontend n'est pas touché : une clé de plus ne change rien pour lui.
- `phpunit/phpunit` `^12` déclaré en `require-dev` (il était déjà installé comme dépendance de Pest, en 12.5.33) : le verrou ne change que son empreinte.

### Added
- **Décision** : un mandat passé reste figé sur les prix du jour de ses relevés ; le mandat en cours applique la table par date (`docs/DECISIONS.md`, `corrections-controleur/04` Q11). Aucun code.

### Tests
- Tableau de bord : le texte des jours restants, le classement des activités inactives, le libellé et le lien de l'encadré, **chacune des sources du fil d'activité** (mandat approuvé, mandat expiré, relevé de mine, prix des mines, Décode créée / lancée / coffre percé / clôturée), le tri du plus récent au plus ancien et le plafond de 20 événements. Réponse des prix : la province dans les quatre réponses.

### Production
- Aucune route, migration, `config/*.php`, clé de `.env.example` ni paquet de production (`phpunit` est en `require-dev`, absent de `composer install --no-dev`) : rien à lancer en SSH après le déploiement.

## [2026-12-12] — Corrections du contrôleur, lot 4 : collage trop long, `policy:notify`, annonces réutilisées, `key:generate`, sondes à la réouverture

### Fixed
- **Collage trop long : plus d'erreur 500.** Une valeur chiffrée pèse ≈ 1,78 × son clair + 175 octets : un `TEXT` MariaDB (65 535 octets) ne tient que ≈ 36 000 octets de clair, alors que la validation laisse passer 200 000 caractères. **Six colonnes chiffrées passent en `MEDIUMTEXT`** (relevés de mines, bilans de défense, inventaires du personnage, de la ville et de la province, registre des stocks de la ville) ; les cinq autres (code de coffre, e-mails d'organisateur, liste de surveillance, naissances) sont bornées par leur validation et restent en `TEXT`. Les valeurs chiffrées ne sont pas touchées. Limite de validation inchangée. **Garde-fou** `EncryptedColumnCapacityTest` : toute nouvelle colonne chiffrée déclare sa taille maximale, et le test échoue si elle peut dépasser un `TEXT` sans être élargie (SQLite, celui des tests, ne borne rien : le calcul se fait sur la taille chiffrée réelle).
- **`policy:notify` : plus de doublon, relance possible.** La trace d'envoi est écrite **par destinataire** (`policy_notification_recipients`, catégorie A, FK `cascadeOnDelete`, déclarée aux deux garde-fous `UserDataLifecycleTest` et `AccountExportCoverageTest`), **réservée avant l'envoi**, confirmée après, rendue si l'envoi échoue. Aucun compte ne reçoit deux fois, même après une interruption ; un échec partiel ou **total** n'écrit plus la trace par entrée (`policy_notifications`, qui n'est posée qu'une fois **tous** les comptes servis) : la même commande relancée ne sert que les comptes non servis. Un processus tué net entre la réservation et l'envoi laisse un compte « réservé sans confirmation » : la reprise le signale, ne le renvoie pas et la trace de l'entrée le compte dans `failures`. Un groupe d'entrées qui n'ont pas été servies aux mêmes comptes (une entrée relancée seule, puis regroupée) est **refusé** avec le moyen d'en sortir (nommer chaque entrée) : ni oubli, ni doublon (constat du gardien-données).
- **Annonce de maintenance réutilisée : les deux messages repartent.** Une annonce dont le cycle est achevé, réutilisée avec un début « maintenant » (pas strictement futur), n'envoyait pas la fermeture et envoyait seule la réouverture (constat G01). Le hook `saving` réarme les deux messages quand le début ET la fin sont déplacés sur un cycle achevé ; une prolongation en cours de maintenance ne renvoie pas la fermeture.
- **`php artisan key:generate` est de nouveau refusée en production, `--force` compris.** Laravel 13 résout la commande par sa classe, plus par l'alias `command.key.generate` : l'ancien blocage ne s'exécutait plus. Il passe par un `extend` de la classe (et non un `bind`, que le fournisseur différé d'Artisan écraserait). Test `KeyGenerateProtectionTest` (faux fichier d'environnement jetable : le vrai n'est jamais écrit). **Conséquence, vue par la CI de la PR** : `.env.example` déclare `APP_ENV=production`, donc la commande était aussi refusée dans les deux étapes « Generate app key » du workflow de tests (les jobs « Backend (Pest) » et « Migrations » échouaient avant leurs tests), dans `docker-entrypoint.sh` (première installation) et dans la procédure du README. Chacun lance maintenant la commande avec `APP_ENV=local` **pour cette seule commande**, jamais dans un fichier ; deux garde-fous de `KeyGenerateProtectionTest` les tiennent.

### Added
- **`policy:prune-recipients`, la trace par destinataire des e-mails de politique s'efface 30 jours après la clôture de l'entrée** (décision de Greg : ces lignes ne servent qu'à éviter un doublon pendant un envoi et sa reprise). Planifiée chaque jour à 09:00 (Paris), avec son horodatage de passage (`policy_recipients`, visible dans `mandates:status` et l'alerte du tableau de bord). La durée est une constante de la commande, pas une clé de configuration. Elle ne touche que les entrées closes : la ligne par entrée (`policy_notifications`, sans compte ni adresse) n'est jamais purgée et suffit à refuser un second envoi ; une entrée jamais terminée garde ses lignes (la reprise en dépend). Tests : bornes de 29 et 31 jours, entrée non terminée, aucun renvoi possible après la purge, planification.

### Changed
- **Sondes à la réouverture.** Un déploiement qui laisse l'Office fermé saute les sondes de l'origine canonique, du CORS et des routes ; l'action `up` du workflow « Maintenance » les lance maintenant. Les deux contrôles en ligne de `deploy.yml` deviennent `scripts/probe-origin.sh` et `scripts/probe-cors.sh` (même logique, une seule définition pour les deux workflows).
- **Sonde des routes : une page de contrôle de l'hébergeur n'alerte plus à tort** (alerte du 12/12/2026 après le déploiement de la back #151 : les `POST` de la liste ont reçu un 503 en **page HTML**, qui ne vient pas de l'application, puis tout est redevenu conforme). Trois changements, décidés par Greg : (1) **le message est juste** : le conseil `php artisan route:cache` ne s'écrit plus que pour un 404 ; pour un 503, un 429, un 502, une absence de réponse ou une page HTML il dit que les routes ne sont pas vérifiées et qu'il faut relancer la sonde plus tard ; le script écrit lui-même l'avertissement et la phrase (`advice`), que les deux workflows reprennent dans l'alerte Discord ; (2) **seconde passe avant d'alerter** : une route restée en 429, 502, 503 ou sans réponse est resondée jusqu'à trois passes, 90 secondes d'écart (jamais un 404 ni un autre code), et la sonde ne signale que ce qui reste en écart à la dernière ; (3) **le journal garde les noms des en-têtes** d'une page HTML inattendue (jamais leurs valeurs, ni `Server`, ni les cookies) pour identifier d'où elle vient. Le workflow « Maintenance » déclare aussi le secret `DISCORD_ADMIN_WEBHOOK_URL` (déjà présent côté GitHub, déjà utilisé par `deploy.yml`) et alerte le salon d'administration quand des routes sont en écart à la réouverture. Coût : jusqu'à ~3 minutes de plus à la fin d'un déploiement ou d'une réouverture, Office déjà ouvert.
- README : le bypass de maintenance du site des joueurs se **tape** dans le champ de la page de maintenance (plus d'adresse `/maintenance/{secret}` depuis le 06/12/2026).

### Production
- 🔴 **`php artisan migrate`** en SSH après le déploiement (deux migrations : six colonnes en `MEDIUMTEXT` — MariaDB recopie les tables, petites, quelques secondes — et la table `policy_notification_recipients`). Tant qu'elle n'est pas lancée, un très long collage donne encore l'erreur ; `policy:notify` ne doit pas être lancé avant. Puis `php artisan module-data:check` : « Tout est en ordre. ».
- Aucune route, `config/*.php`, clé de `.env.example` ni paquet Composer : pas de `route:cache`, `config:cache` ni `composer install`.
- La nouvelle tâche planifiée n'a pas encore d'horodatage de passage : l'alerte du tableau de bord la nommera (« aucun passage enregistré ») jusqu'à son premier passage à 09:00, au plus 24 h après le déploiement. Fausse alarme attendue, comme après tout `cache:clear`.
- Premier vrai passage des scripts de sonde au prochain déploiement ou à la prochaine réouverture à la main.
- Rien à déclarer côté GitHub : `DISCORD_ADMIN_WEBHOOK_URL` existe déjà (si le secret manquait, l'alerte écrit « non configuré » et n'échoue pas). L'étape d'alerte de `maintenance.yml` n'a jamais tourné sur GitHub : les tests lisent son YAML, rien de plus.

## [2026-12-11] — Grille des lots : clôture, réouverture, case attribuée, course sur les lots

### Changed
- **Grille close SANS tirage : définitive.** Elle n'est plus jamais publique (la page publique répond 404) et ne dévoile aucun lot ; elle ne se rouvre plus, ni par l'API ni par l'interface (`reopen_not_drawn`). Avant, une grille close avant son tirage était publique d'office, et rouverte elle passait à `confirmed` sans tirage ni places.
- **Les lots non attribués ne sont révélés au public que si la clôture est définitive** (décision de Greg, 12/12/2026) : une grille **sans compte** close après tirage révèle tous ses lots ; une grille **avec compte** (rouvrable) ne montre au public que les lots attribués, **le serveur n'envoie plus le nom des autres** ; l'organisateur d'une grille avec compte voit toujours tout (sans compte, une grille close sans tirage n'a plus de lots relisibles : écart accepté par Greg).
- **Les 30 jours « sans action » comptent désormais l'attribution d'une case et « remis / non remis »** (avant, seuls l'ajout d'un lot et le tirage relançaient l'horloge : un organisateur qui attribuait activement pouvait voir sa grille close la nuit suivante, définitivement sans compte). Un test par geste, dans les deux modes.
- **Grille close APRÈS le tirage** : publique ; elle se rouvre (retour à `confirmed`, l'attribution continue, les lots non réclamés sont de nouveau cachés) **tant que l'organisateur n'a pas créé de grille plus récente**, même close (`reopen_superseded`). Rien n'est mémorisé : si la plus récente est supprimée, l'ancienne se rouvre de nouveau. `can_reopen` suit la même règle que le geste.
- La clôture libère la place « une grille ouverte par personnage ».
- **Une case attribuée ne se modifie ni ne se vide** (`lot_already_assigned`) ; renvoyer le même nom ne change rien.
- **Messages propres à la grille**, FR et EN : « grille non trouvée », « vous n'êtes pas le créateur de cette grille », « tous les lots sont déjà placés », « la grille n'est pas prête pour le tirage », « une grille est déjà ouverte » (la grille n'emprunte plus les messages « activité » de Décode, dont les clés restent).

### Fixed
- **Course sur le nombre de lots** : l'ajout de lots lit la capacité sous le verrou de la grille et relit le compte après l'écriture ; deux ajouts simultanés ne peuvent plus dépasser `largeur × hauteur` (une grille à 10 lots pour 9 cases faisait échouer le tirage). Le retrait d'un lot et le tirage prennent le même verrou et relisent le statut après lui : un retrait simultané ne défait plus un tirage (la grille repassait à `incomplete`), et deux tirages simultanés ne tirent plus les places deux fois.

- Journal des modifications de la politique : entrée `2026-12-11-reouverture-grille-des-lots` (avec un compte : réouverture et page publique limitée aux lots attribués ; sans compte : clôture définitive), **non substantielle** (décisions de Greg, 11/12 et 12/12/2026) — aucun e-mail aux comptes. Les textes disent « avec un compte » et « sans compte », jamais « mode privé » ni « mode public » (règle du 12/12/2026, `docs/ARCHITECTURE.md`). **Texte de l'export des données (JSON et PDF)** : la ligne « ce qui n'est pas dans l'export » dit « les modules accessibles sans compte » (EN : « the modules available without an account ») à la place de « les modules publics » — c'est le seul texte du JSON qui change, `version` inchangée. Le panneau d'administration d'Animation suit : la colonne « Mode » dit « Avec compte » (au lieu de « Privée ») et l'aide parle des « activités créées avec un compte ». **Test garde-fou** `AccountVocabularyTest` : il lit les valeurs de `lang/{fr,en}/*.php` et du journal de la politique et refuse « mode privé / public », « outils publics », « activité privée »… (une exception s'y écrit avec sa raison).

### Production
- Aucune route, migration, `config/*.php`, clé de `.env.example` ni paquet Composer : rien à lancer en SSH après le déploiement.
- Des grilles `confirmed` **sans** `drawn_at` peuvent exister en production (l'ancienne réouverture) : à compter après la fusion, avec `php artisan tinker --execute="echo App\Models\AnimRewardsGrid::where('status', 'confirmed')->whereNull('drawn_at')->count();"` (n'affiche qu'un nombre).
- ⚠️ Le texte légal (« avec un compte, vous pouvez la rouvrir ») est ajusté par une PR du dépôt frontend, à fusionner **avant** celle-ci.

## [2026-12-11] — Export « mes données » : le PDF devient un résumé, le JSON reste la copie complète

### Changed
- **Le PDF de l'export est un résumé** : le compte en entier, puis pour chaque personnage sa résidence et des compteurs (postes déclarés et demandes de poste, demandes de douanier, activité de douane, inventaire enregistré ou non, avec sa date). Plus de détail de poste, de douane ni d'inventaire dans le PDF, qui le dit en une phrase, en français et en anglais, et renvoie au Profil pour la copie complète. Même un inventaire de taille maximale donne un PDF en moins d'une seconde (671 s et 238 Mo en l'imprimant en entier).
- **JSON** : chaque élément de `mandates[]` porte `character` (le pseudo), comme les autres sections rattachées à un personnage. `version` inchangée.
- `AccountExportPdfParityTest` : une section du JSON doit être imprimée, comptée ou déclarée hors PDF ; les compteurs imprimés sont comparés au nombre d'éléments du JSON par personnage.

### Production
- Aucune route, migration, `config/*.php`, clé de `.env.example` ni paquet Composer : rien à lancer en SSH après le déploiement.
- ⚠️ **À fusionner APRÈS la PR frontend « second bouton JSON » (front #201)** : le PDF renvoie au Profil pour la copie complète.

## [2026-12-11] — Export « mes données » : le PDF et le JSON ne font plus qu'un

### Changed
- **Le PDF de l'export dit tout ce que dit le JSON** : il est construit depuis la même structure (`AccountExportPdf`), sans liste de champs propre. Il montre désormais les périodes de poste et la demande de poste d'un conseiller, les décisions, l'activité et l'accès de douane, le dernier passage et le préavis de suppression, et les **trois** explications de fin. L'inventaire n'y figure qu'en résumé (nombres, taille du texte), comme avant pour le texte. PDF toujours bilingue (français puis anglais).
- Les libellés et les explications de l'export vivent dans `lang/{fr,en}/export.php` ; le JSON garde ses trois explications à l'identique.
- `logs:prune` dit, pour chaque canal, **sa** durée et ses fichiers effacés (le message affichait la durée des journaux techniques pour les deux).

### Added
- `AccountExportPdfParityTest` : une clé ou une section ajoutée au JSON sans libellé français et anglais fait échouer les tests ; chaque valeur d'un compte complet doit figurer dans le PDF rendu.

### Production
- Aucune route, migration, `config/*.php`, clé de `.env.example` ni paquet Composer : rien à lancer en SSH après le déploiement.

## [2026-12-11] — Données et RGPD : trace des suppressions, export complété

### Added
- **Journal d'audit des suppressions de compte** (canal `audit`, `storage/logs/audit-AAAA-MM-JJ.log`) : une ligne par suppression, par toutes les voies (API, panneau, profil web, purge), sans adresse ni nom, écrite quel que soit `LOG_LEVEL`, gardée 180 jours (`logs:prune` l'efface comme les journaux techniques). Remplace la ligne `Account deleted` du journal technique, écrite par la seule API.
- **Export « mes données »** : date du dernier passage et du préavis de suppression, date de début déclarée et motif d'une décision sur un mandat, avis d'inactivité d'un douanier, **toutes les périodes de poste** d'un conseiller et sa demande de poste en attente. `version` inchangée.

### Changed
- L'export JSON déclare son jeu de caractères (`application/json; charset=utf-8`).
- **Garde-fous** « table rattachée à un compte » : ils voient aussi les colonnes préfixées (`reviewed_by_character_id`) et les clés étrangères vers `users` ou `characters`.
- `docs/ARCHITECTURE.md` : verbes et chemins des routes du compte et des personnages corrigés.

### Production
- 🔴 À lancer en SSH **après** le déploiement : `php artisan config:cache` (canal de journal nouveau).
- Le texte de la politique de confidentialité (§5) est mis en ligne **avant** ce code (PR du frontend).
- Aucune route, migration, clé de `.env.example` ni paquet Composer.

## [2026-12-11] — Sécurité : `laravel/framework` 13.46.0

### Security
- **`laravel/framework` 13.45.0 → 13.46.0**, pour les avis de gravité moyenne publiés contre 13.45.0. Aucun autre paquet ne change.
- La mise à jour précédente de **`nesbot/carbon` 3.15.1 → 3.15.2** (Dependabot, avec trois paquets `symfony`) corrige deux avis de gravité moyenne.

### Production
- 🔴 À lancer en SSH **après** le déploiement : `composer install --no-dev`, puis `php artisan config:cache` et `php artisan route:cache`.
- Aucune route, migration, `config/*.php` ni clé de `.env.example`.

## [2026-12-11] — Sécurité du compte : un changement d'identifiants ferme ce qui était ouvert

### Security
- **Réinitialisation et changement de mot de passe** : tous les jetons d'accès **et de rafraîchissement** sont révoqués, y compris ceux dont le jeton d'accès l'était déjà (un autre appareil pouvait revenir). Le changement depuis le profil garde l'appareil courant. Même règle pour les deux écrans du panneau qui écrivent un mot de passe, et pour la confirmation d'une nouvelle adresse (`App\Services\AccountSessions`).
- **Un changement de mot de passe annule** le changement d'adresse en attente (le lien déjà envoyé ne fonctionne plus) et le lien de réinitialisation en attente.
- **Adresse envoyée en tableau** à la connexion ou à la demande de lien : 422 au lieu de 500.
- **Demande de lien « mot de passe oublié »** : le jeton et l'email sont traités après la réponse, pour que sa durée ne dise pas si le compte existe (effet non mesuré sur l'hébergement).

### Production
- Aucune route, migration, `config/*.php`, clé de `.env.example` ni paquet Composer.

## [2026-12-11] — Sécurité : `phpseclib` 4.0.4

### Security
- **`phpseclib/phpseclib` 4.0.3 → 4.0.4** (demandé par Laravel Passport), pour trois avis publiés contre 4.0.3, dont deux de gravité haute (GHSA-q4pw-cp3q-jxmp, GHSA-f6hj-qcr5-v472). Aucun autre paquet ne change.

### Production
- 🔴 À lancer en SSH **après** le déploiement : `composer install --no-dev` (`vendor/` n'est pas déployé par FTP).
- Aucune route, migration, `config/*.php` ni clé de `.env.example`.

## [2026-12-10] — Boost : configuration restreinte du serveur MCP (`config/boost.php`)

### Added
- **`config/boost.php`** : le serveur MCP de Laravel Boost (outil de développement, `laravel/boost` en `require-dev`) n'expose plus que `search-docs` (documentation Laravel), `database-schema` (tables, colonnes, index, clés étrangères : aucune donnée) et la ressource `application-info`. Sont exclus : exécution de code (Tinker), requêtes et connexions en base, lecture des journaux et dernière erreur, journaux du navigateur, écriture de règles dans `.ai/rules`, génération d'URL, et les cinq prompts de montée de version. L'espion des journaux du navigateur est coupé par défaut (il ajoutait la route `POST /_boost/browser-logs` et un script dans le groupe `web`).

### Production
- 🔴 **Nouveau `config/*.php`** : à lancer en SSH **après** le déploiement : `php artisan config:cache` (un fichier de configuration nouveau est absent du cache : `config('boost.*')` y vaut `null`). Sans effet visible aujourd'hui : Boost est en `require-dev`, donc absent de la production (`composer install --no-dev`), et rien dans l'application ne lit ce fichier.
- Aucune route, migration, clé de `.env.example` ni paquet Composer (`laravel/boost` figure déjà dans `composer.json`) : ni `route:cache`, ni `composer install --no-dev`.

## [2026-12-06] — Maintenance : plus d'en-tête de laissez-passer, plus de `--insecure`, secret de 32 caractères

### Removed
- **L'en-tête `X-Maintenance-Bypass`** : le site des joueurs ne garde plus le secret depuis le cookie HttpOnly (front #197, en production), l'en-tête n'avait plus d'utilité. Un secret envoyé ainsi ne donne plus aucun accès.

### Changed
- **`scripts/maintenance.sh` ne désactive plus la vérification du certificat** (`--insecure` retiré). `curl` vérifie chaîne et nom comme l'envoi : l'URL porte le nom du certificat, `--connect-to` renvoie la connexion vers l'adresse réelle, `--cacert` donne les intermédiaires relevés par la commande `pin` de l'action d'envoi (front #199, qui dépose aussi le nom). La clé épinglée reste contrôlée. Sans le nom du certificat, le script refuse avant toute connexion.
- **Le secret de maintenance exige 32 caractères au moins** (16 avant). `deploy.yml` le contrôle avant de fermer l'Office (une seule règle, dans le script) : un secret trop court arrête le déploiement avant toute connexion.
- Action d'envoi épinglée sur le commit de front #199, aux trois endroits.
- Le workflow « Maintenance » gagne l'action **`status`** (lecture seule : dit `open` ou `closed`, ne change rien) : de quoi éprouver la connexion vérifiée sur le vrai serveur sans fermer l'Office.

### Tests
- `MaintenanceScriptTest` (jamais `--insecure`, nom dans l'URL, `--connect-to`, `--cacert`, refus sans nom ou fichier illisible), `WorkflowSecurityTest` (aucune désactivation de la vérification, chemins du `pin` donnés aux deux workflows), `MaintenanceModeTest` (l'ancien en-tête ne passe plus ; 32 caractères exactement).

### Production
- **Aucune route, `config/*.php`, `.env`, migration ni paquet** : ni `route:cache` ni `config:cache`. 🔴 L'essai réel (fermer puis rouvrir l'Office) n'est possible que sur le vrai serveur : à faire avec Greg après la fusion.

## [2026-12-06] — Maintenance : la connexion et le renouvellement de session marchent avec le cookie d'accès

### Fixed
- Office fermé, un administrateur muni du cookie de maintenance ne pouvait pas se connecter : `login()` répondait « Émission du jeton d'accès impossible. » (500). Cause : `login()` et `refresh()` demandent leurs jetons à `/oauth/token` par une requête **interne** (`app()->handle()`), qui traverse le même contrôle de maintenance sans le cookie et recevait la page 503. Défaut présent depuis la migration vers Passport (août) ; l'ancien laissez-passer par en-tête ne le contournait pas non plus. La requête interne reprend maintenant **le cookie `laravel_maintenance` de la requête d'origine**, tel quel : un cookie absent ou faux est refusé comme avant (503), rien de plus n'est ouvert.
- ⚠️ **Prod** : aucune migration, route, `config/*.php`, `.env` ni paquet — ni `route:cache` ni `config:cache`.

## [2026-12-06] — Maintenance : laissez-passer par cookie HttpOnly (lot B des alertes CodeQL du frontend, côté backend)

### Added
- `POST /api/v1/maintenance/bypass` : le site des joueurs y échange le secret **tapé** par l'administrateur contre le cookie natif de maintenance (HttpOnly, 12 h, sans le secret dedans). Joignable pendant la maintenance ; une seule réponse de refus (422) ; limiteur par IP ; rien n'est journalisé.
- Ligne de la sonde de routes (`POST maintenance/bypass 422`).

### Changed
- `config/cors.php` : `supports_credentials` passe à `true` (origine explicite exigée en production, gardé par test).
- `CookieUsageTest` : une exception revue, la seule classe `MaintenanceModeBypassCookie` dans le contrôleur du laissez-passer.
- L'en-tête `X-Maintenance-Bypass` reste accepté, **provisoirement** : retiré une fois le site des joueurs passé au cookie (PR suivante).

### À savoir (prod)
- ⚠️ **Route ajoutée** : `php artisan route:cache` en SSH après le « Deploy » vert, puis `bash scripts/probe-routes.sh`.
- ⚠️ **`config/cors.php` modifié** : `php artisan config:cache` en SSH après le « Deploy » vert (sans lui, le site ne peut pas envoyer le cookie).

## [2026-12-06] — Action d'envoi remontée : certificat vérifié à la négociation, plus de `::add-mask::`

### Security
- L'action d'envoi du frontend est désignée par son nouveau commit (`front #195`), aux trois endroits (`deploy.yml` ×2, `maintenance.yml`) : certificat vérifié pendant la négociation TLS, `curl` sans `insecure`, plus de `::add-mask::`, un secret avec blanc refusé au lieu d'être rogné.

## [2026-12-06] — Tests des droits des mandats et de la purge des comptes ; sonde de routes plus bavarde

### Added
- `Mandates/MandateAuthorityOfficesTest` : chaque poste (commissaire aux mines, bailli, commissaire au commerce, dirigeant, juge, sans poste)
  ouvre exactement les droits que la politique lui donne ; les six postes du Registre de douane et le trio de sécurité sont tenus un par un ; le
  niveau 2 de la validation des douaniers (capitaine, dirigeant, maire, extinction par un prévôt ou un connétable, passage au candidat suivant) ;
  `securityScope` d'un maire, d'un douanier et d'un conseiller ; relations des mandats passés.
- `Policy/AccountPurgeTest` : date de suppression annoncée (compte vérifié ou non confirmé), enregistrement d'un avis, et chaque borne de la
  validation de la configuration (durée absente, à 0, négative, écrite en texte, ordre des durées) avec le nom de la durée dans le message.
- `Unit/Enforcement/ProbeRoutesScriptTest` : la sonde de routes exécutée pour de vrai avec un faux `curl` et un faux `sleep`.
- Mesure de mutation : 69,31 % → **80,69 %** ; `AccountPurge` 58,14 % → 100 %, `MandateAuthority` 57,26 % → 69,35 %. Le reste de
  `MandateAuthority` ne se corrige pas par un test : 29 listes de constantes (aucune instruction pour le pilote de couverture) et 9 modifications
  équivalentes (`?->` retiré sur une valeur jamais nulle). Voir `docs/CONTROLES.md`.

### Changed
- `scripts/probe-routes.sh` : chaque essai raté laisse au journal du travail son code, son type de contenu, `Retry-After` et la taille du corps ;
  un écart final y ajoute le début du corps s'il est en JSON (chemins `/home/…` masqués) ou le `<title>` d'une page HTML. Jamais le nom du serveur
  ni d'autres en-têtes, et rien de tout cela dans `failed` (envoyé sur Discord). Le dépôt étant public, le journal l'est aussi.
- Aucun fichier de l'application modifié (`app/`, `routes/`, `config/`, `database/`, `resources/`, `lang/`, `public/`, `bootstrap/`).

## [2026-12-06] — Tests de mutation des classes critiques (rapport seulement)

### Added
- Travail `mutation` dans le workflow « Controles » (chaque lundi et à la demande) : `scripts/mutation.sh` fait tourner
  les tests de mutation de Pest sur six classes (droits des mandats, calendrier du jeu, attente du successeur, droits du
  module Sécurité, chiffrement des données de module, purge des comptes), publie le score et garde le détail en
  artefact. **Ne bloque rien.**
- Pilote de couverture `pcov` dans `Dockerfile.dev` (image à reconstruire).

## [2026-12-05] — Contrôles automatiques à la proposition de fusion

### Added
- Workflow `controles.yml`, non appelé par le déploiement : secrets dans les commits de la PR, motifs dangereux nouveaux, workflows, scripts modifiés, PHPStan, parité des langues, style des fichiers PHP ajoutés, audits des dépendances (aussi chaque lundi). Détail : `docs/CONTROLES.md`.
- Lignes de base : erreurs PHPStan anciennes, clés de langue sans anglais, valeurs d'essai déjà dans l'historique.
- Les images de Docker Hub sont demandées d'abord à un miroir public, à empreinte identique, puis à Docker Hub. Un téléchargement refusé est redemandé jusqu'à cinq fois avant l'échec.

### Fixed
- `SiteAnnouncement` déclare le type de ses colonnes de date (commentaire seul, aucun comportement changé) : PHPStan les prenait pour des chaînes. Les 5 erreurs apparues avec les annonces Discord et 6 plus anciennes de même cause quittent la ligne de base.

## [2026-12-05] — Annonces de maintenance relayées sur Discord

### Added
- Le début et la fin d'une maintenance annoncée (annonce active, date et heure précises) sont signalés en français sur un salon Discord, aux heures prévues. La commande `announcements:notify` passe chaque minute, y compris pendant la maintenance ; `announcements:discord-test` envoie un message d'essai.
- Un message en retard de plus de 30 minutes n'est jamais envoyé ; le message de fin ne part qu'après celui de début et attend la réouverture de l'Office, 6 heures au plus. Reprogrammer une heure dans le futur réarme le message.
- Clé `DISCORD_TECH_WEBHOOK_URL` (vide : rien n'est envoyé) et migration de suivi sur `site_announcements`.

### Changed
- L'aide du formulaire d'annonce dit qu'il n'y a pas de message de fin sans heure de fin.

## [2026-12-05] — PR #130 (Suppression de `.env.testing`)

### Security
- `.env.testing`, qui versionnait une paire de clés Passport d'essai, est supprimé. La clé publiée n'était pas utilisée en production ; elle reste dans l'historique.

### Changed
- La paire de clés des tests est fabriquée par `tests/TestCase.php` ; `phpunit.xml` fixe l'adresse d'expéditeur et les identifiants du client Passport dont la suite dépendait. `.env.testing` est ignoré par git.
- Sans ce fichier, `php artisan … --env=testing` lit le `.env` de la machine, donc sa base.

## [2026-12-04] — PR #129 (Correctifs de sécurité de Laravel et de Symfony)

### Security
- `composer audit` signalait six avis sur des paquets de production : `laravel/framework` 13.43.0 → 13.45.0 (dont un de gravité haute), `symfony/mailer` 8.1.10 → 8.1.12, `symfony/routing` 8.1.11 → 8.1.12, `symfony/http-kernel` et `symfony/http-foundation` 8.1.11 → 8.1.13. Seul `composer.lock` change.
- La correction n'est effective qu'après `composer install --no-dev` sur le serveur : `vendor/` n'est pas déployé.

## [2026-12-02] — PR #128 (Démarrage et installation du développement local)

### Fixed
- `docker-entrypoint.sh` : plus de repli sur `composer update` si `composer install` échoue (une panne réseau réécrivait `composer.lock`) ; le conteneur s'arrête avec un message clair, rien n'est modifié.
- `docker-entrypoint.sh` enregistré exécutable dans git (`100755`) : il démarre aussi sur un disque Linux, sans contournement.
- README « Développement local » : `.env.example` n'est copié que si `.env` n'existe pas ; avertissement sur `MODULE_DATA_KEY` (un `.env` écrasé rend les données chiffrées illisibles).

## [2026-12-02] — PR #127 (Envoi par l'action du frontend, maintenance corrigée)

### Changed
- Le déploiement et la maintenance passent par l'action d'envoi du dépôt du frontend, appelée par son commit complet : certificat du serveur vérifié et clé épinglée **avant** de fermer l'Office, `maintenance.sh` refuse de se connecter sans cette clé. Même fichier d'état que l'ancienne action.
- Même file d'attente (`queue: max`, jamais d'annulation) pour le déploiement et la maintenance, délais sur les travaux, nouvel essai des redirections pour les seules erreurs réseau.
- Dependabot ignore cette action (mise à jour à la main) ; le job `retard` avertit sur Discord, sans bloquer, quand elle a évolué.

### Fixed
- `maintenance.sh` lisait un échec de `curl` comme « open », y compris dans `up` : l'Office pouvait rester fermé sans signal. L'état inconnu arrête le script.
- Le README et `DECISIONS.md` ne portent plus l'identifiant du compte d'hébergement.

### Added
- Secret GitHub `FTP_CERT_NAME` (nom de la machine d'hébergement), à créer dans chaque dépôt.

## [2026-11-29] — PR #126 (Base protégée en production, procédure Passport corrigée)

### Security
- En production, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` et `db:wipe` sont refusées, `--force` compris.

### Fixed
- README : la mise en place de Passport en production ne vide plus la base ; les clés sont remplacées dans `.env`, et seul le seeder du client OAuth est rejoué.

⚠️ **Production** : aucune commande serveur. Un retour en arrière de schéma se fait par une nouvelle migration. Aucun `config/*.php`, `.env`, paquet ni secret.

## [2026-11-29] — PR #124 (Construire sans secret, envoyer sans paquet)

### Security
- Le déploiement est scindé : la construction ne reçoit plus aucun secret, et le job d'envoi n'installe aucun paquet ; il reçoit le seul dossier construit et le contrôle avant la mise en maintenance.
- Dependabot propose chaque mois les mises à jour des actions des workflows (sauf l'action d'envoi).

⚠️ **Production** : aucune commande serveur, aucun `config/*.php`, `.env`, paquet ni secret.

## [2026-11-29] — PR #123 (Déploiement et maintenance chiffrés)

### Security
- Le déploiement et `scripts/maintenance.sh` envoyaient le mot de passe FTP en clair : FTPS explicite (chiffré ; le certificat n'est pas encore vérifié).
- Toutes les actions des workflows sont désignées par leur commit, et le jeton GitHub est limité à la lecture.

⚠️ **Production** : aucune commande serveur, aucun `config/*.php`, `.env`, paquet ni secret.

## [2026-11-28] — PR #122 (Livre des naissances : naissances, prix de la nourriture, espèces)

### Added
- API `characters/{id}/livestock` : le bailli inscrit les naissances de sa province (retrait le jour même, sans effacement) et tient le prix de la nourriture du cheptel (jusqu'au terme) ; le dirigeant lit ; les deux règlent les espèces élevées ; un ancien titulaire relit sa période. Naissances chiffrées, aucun auteur nommé.
- Entrée au journal de la politique `2026-11-28-historique-des-naissances`.

⚠️ **Production** : `migrate` (3 tables), `route:cache` (7 routes), puis `policy:notify 2026-11-28-historique-des-naissances` une fois la politique en ligne. Aucun `config/*.php`, `.env` ni paquet.

## [2026-11-27] — PR #121 (L'attente du successeur devient une souplesse : la fin enregistrée ne change plus)

### Changed
- La fin enregistrée d'un mandat de conseil redevient **terme + 2 jours** (`council_grace_days`). L'attente du successeur (**30 jours après le terme au plus**, `council_waiting_days`) est appliquée **à la lecture des droits** (`App\Support\CouncilWaiting`), sans rien écrire ; elle s'arrête dès qu'un conseiller entre en fonction depuis le terme, qu'un nouveau dirigeant reçoit son poste, qu'un autre mandat reçoit le poste, ou après une passation enregistrée ou une révocation. Les prix restent verrouillés au terme.
- Rappel de renouvellement et tableau de bord : retour à la fin enregistrée.

### Added
- `GET mandates` : `kept_until`, le dernier jour possible de l'attente d'un mandat dont la fin est passée.
- `php artisan mandates:restore-council-end` (simulation par défaut) : remet à la normale les fins écrites à +30 jours.

### Removed
- La commande `mandates:apply-council-prolongation`, le rappel « arrivé à son terme » et `council_reminder_after_days`.

⚠️ **Production** : `config:cache` (config modifiée), puis `mandates:restore-council-end`, d'abord sans puis avec `--force`. Aucune route, migration, `.env` ni paquet.

## [2026-11-27] — PR #120 (Attente du successeur : un conseiller reste en poste 30 jours au plus)

### Changed
- Au terme de son mandat, un conseiller reste en poste tant qu'aucun successeur n'est connu, **30 jours au plus** (`council_grace_days`, au lieu de 2) ; la passation ou un autre titulaire du poste y met fin plus tôt.
- **Les prix ne se modifient plus après le terme**, attente comprise : les 7 jours de grâce des prix des mines (`price_edit_grace_days`) disparaissent.
- Rappel de renouvellement d'un conseiller : 2 jours après la passation, sinon 4 jours après le terme, avec un texte propre à l'attente. Tableau de bord : « se terminent sous 7 jours » suit le terme.

### Removed
- La prolongation manuelle de 2 jours (route `POST mandates/provinces/{province}/extend`, bouton et libellés).

### Added
- `php artisan mandates:apply-council-prolongation` (simulation par défaut, `--force` pour écrire) : aligne les mandats de conseil encore en cours. Entrée de politique `2026-11-27-attente-du-successeur` (substantielle).

⚠️ **Production** : `config:cache` (config modifiée, **avant** la commande), `route:cache`, puis `mandates:apply-council-prolongation`, d'abord sans puis avec `--force`. Aucune migration, `.env` ni paquet. Merger **après** le texte de la politique (frontend).

## [2026-11-25] — PR #119 (Passe rapide de Pest : `scripts/test-fast.sh`)

### Added
- **`scripts/test-fast.sh`**, lancé depuis l'hôte : copie le code (`tar`, ≈ 2 s) dans `/tmp/odc-be` du conteneur `odc-backend`, y copie `vendor/` **une seule fois** (relancé si `composer.lock` change : l'autoloader de Composer résout le code à partir du dossier qui contient `vendor/`, un lien symbolique relirait donc le montage lent), puis lance `php artisan test` ; tout argument lui est passé. Mesuré le 25/11/2026, même commit et même machine : suite complète **294 à 299 s sur le montage `/mnt/d` (9P), 48 s sur la copie interne** (÷ 6).
- Garde-fous : dossier de copie hors de `/tmp` du conteneur refusé, conteneur arrêté refusé, dossier de travail et base de dev jamais touchés (SQLite en mémoire), code de sortie = celui de `php artisan test`.

### Changed
- `docs/TESTS.md` : section « Passe rapide » et avertissement : **`--parallel` n'est pas fiable en l'état** (`Maintenance/MaintenanceModeTest` écrit le vrai `storage/framework/down`, partagé entre processus, et les autres tests reçoivent un 503). **La CI ne change pas** et reste la référence.

### Deploy notes
- Aucun code applicatif, migration, route, `config/*.php`, `.env` ni paquet.

## [2026-11-25] — PR #118 (Plus aucun renvoi à `admin/` dans le code)

### Changed
- **Code** (commentaires, migrations, workflows, messages de test) : les chemins `admin/…` sont **retirés**, le « pourquoi » reste dans le commentaire. Les messages d'erreur de chiffrement et de couverture d'export pointent désormais vers `docs/ARCHITECTURE.md`.
- **Doc** (CHANGELOG, ARCHITECTURE, DECISIONS) : chemins réécrits vers `admin/content/archives/` et `admin/echanges/_clos/`.

### Added
- **`scripts/docs-sync-check.sh`** : refuse toute référence `admin/…` dans le code (`admin/` est hors dépôt et pourrit à l'archivage ; plus de 250 chemins cassés le 24/11).

### Deploy notes
- Changements de commentaires et de documentation ; aucun comportement modifié.

## [2026-11-25] — PR #115 (Le décompte de tests n'est plus recopié dans le README)

### Changed
- **Le décompte de tests n'est plus dans le `README.md`** : il s'affiche à la fin de `php artisan test` et dans la CI (il était la source de presque tous les conflits entre PR ouvertes en même temps). `ARCHITECTURE.md`, `TESTS.md` et `DECISIONS.md` n'y renvoient plus.
- **`scripts/docs-sync-check.sh`** refuse désormais tout nombre recopié (« N tests verts ») dans un `.md`, sauf `CHANGELOG.md` (historique daté).

### Deploy notes
- Aucun code applicatif.

## [2026-11-25] — PR #117 (Sondes de routes après déploiement)

### Added
- **`scripts/probe-routes.txt`** (11 routes, `MÉTHODE chemin code-attendu`) et **`scripts/probe-routes.sh`** : sonde la production, réessaie les 429 et les coupures, écrit les écarts dans `GITHUB_OUTPUT`. Testé contre la production et en contrôle négatif.
- **`deploy.yml`** : étape « Sonder les routes de l'API » et **alerte sur le salon admin/mod** si des routes ne répondent pas comme prévu. **Non bloquante** : une route ajoutée est en 404 jusqu'au `route:cache`, ce qui est attendu.

### Changed
- `docs/ARCHITECTURE.md` : « Sondes de routes après déploiement » — **toute PR qui ajoute une route ajoute sa ligne** à `probe-routes.txt` ; `route:cache` **une fois le « Deploy » vert**.

### Deploy notes
- Aucun `route:cache`, migration, `config/*.php`, `.env` ni paquet. L'étape agit dès le déploiement suivant.

## [2026-11-25] — PR #116 (`pint.json` et règle « Pint sur les fichiers créés seulement »)

### Added
- **`pint.json`** : le préréglage Laravel, sans le réalignement des `=>` (le code existant est aligné à la main). Mesuré sur `AuthController` : 134 lignes réformatées sans la config, 34 avec.

### Changed
- **`docs/ARCHITECTURE.md`**, « Contraintes projet » : lancer Pint **uniquement sur les fichiers créés** dans la PR (d'autres règles du préréglage — `new Foo()`, espaces autour de `.`, `single_quote` — réformatent encore des lignes existantes).

### Deploy notes
- Aucun code applicatif, migration, route, `config/*.php`, `.env` ni paquet.

## [2026-11-25] — PR #114 (Modèle de PR : la case « Promesse légale »)

### Added
- **`.github/pull_request_template.md`** (section « Promesse légale », piste 7 du fil `ameliorations-cc`) : une PR qui tient une promesse d'un texte légal, ou en dépend, le dit avec le n° de la PR du texte. L'ordre dépend du sens (droit élargi → texte d'abord ; garde-fou annoncé → garde-fou d'abord) ; le contrôle automatique est dans `check-roadmap.sh` (section 6).

### Deploy notes
- Aucun code applicatif, migration, route, `config/*.php`, `.env` ni paquet.

## [2026-11-25] — PR #113 (« Mot de passe oublié » pour les joueurs : API, email de l'Office, nettoyage quotidien)

### Added
- **`POST auth/forgot-password`** (`PasswordResetController@forgot`, fil `admin/echanges/mot-de-passe-oublie/` — décisions de Greg `03`) : réponse **toujours identique**, que le compte existe ou non (pas d'oracle) ; l'envoi qui échoue est journalisé par sa classe, jamais l'adresse ; limiteur `password-reset` (**3/min par adresse, 10/h par IP**).
- **`POST auth/reset-password`** : jeton **haché** (`password_reset_tokens`), **60 minutes**, à usage unique ; mot de passe changé, **email confirmé** si ce n'était pas fait, **tous les jetons Passport révoqués** (déconnecte tous les appareils), email d'avis ; jeton faux / adresse inconnue / expiré = **une seule** réponse 422 `invalid_token` ; limiteur `password-reset-confirm` (10/min par IP).
- **`PasswordResetLink`** (email de l'Office, FR puis EN) : lien vers le **site des joueurs** (`/reset-password?token&email`), **jamais** le domaine d'administration — y compris pour le formulaire Blade de l'administration (`User::sendPasswordResetNotification`). **`PasswordChanged`** : avis aussi après un changement depuis le profil.
- **`auth:clear-resets` planifié chaque jour** (promesse « nettoyage quotidien » de la Politique §5, en ligne par `front #164`).
- Entrée **non substantielle** `2026-11-25-reinitialisation-mot-de-passe` du journal de politique (trace de la décision de Greg ; aucun `policy:notify`, aucun email aux comptes). 1064 tests.

### Changed
- Les tests Breeze du formulaire Blade (`Auth/PasswordResetTest`) passent à la nouvelle notification.

### Deploy notes
- 🔴 **`php artisan route:cache` en SSH après le déploiement** (2 routes ajoutées) ; sonde : `auth/forgot-password` sans corps répond **422**, jamais 404. Aucune migration, `config/*.php`, `.env` ni paquet. Frontend associé : `front #165` (pages).

## [2026-11-24] — PR #110 (Sécurité : la Table des douanes, API de la vue d'ensemble de la province)

### Added
- **`GET characters/{id}/customs-province`** (`CustomsReportController@province`, service `CustomsProvinceOverview` ; fils `admin/echanges/module-securite/18` à `21`) : lecture seule d'ensemble de la province, **aucun droit nouveau** — seules les villes que le rôle lit déjà, et à partir de **deux** villes lisibles (403 bilingue `province_not_readable` sinon, 404 pour le personnage d'un autre compte ; `throttle:30,1`).
- **`?date=AAAA-MM-JJ`** : la situation **au jour D** (jamais le futur ; 422 si mal formée) ; la réponse dit `as_of`, `today` et `days` (les 90 jours les plus récents qui ont un bilan, de quoi naviguer).
- **Par ville** : habitants, **nombre de groupes**, **liste des habitants** (pseudo, noblesse, couleur), **arrivées et départs en pseudos** comparés au bilan antérieur de la même ville. **`groups`** : tous les groupes (type, `alert`, membres, ville, jour) ; marques des listes et armées. Jamais le brut, la réputation, l'auteur ni le détail d'un groupe.
- Route couverte par `MandateApiErrors::covers` (erreurs FR/EN). 20 tests `CustomsProvinceTest` (1049 au total).

### Deploy notes
- 🔴 **`php artisan route:cache` en SSH après le déploiement** (route ajoutée) ; sonde : `customs-province` répond **401** sans jeton, jamais 404. Aucune migration, `config/*.php`, `.env` ni paquet. À merger avec `front #161` (Table des douanes), qui consomme cette route.

## [2026-11-24] — PR #111 (Sécurité : l'auteur corrige son relevé du jour et peut en retirer une section)

### Changed
- **`CustomsReports::record`** (fil `admin/echanges/module-securite/22` et `23`, besoin de terrain de Greg : ses groupes avaient changé après sa première saisie) : l'auteur **complète ET remplace** ses propres sections le jour du jeu même ; l'ancienne version reste en archive (ajout seul). Le bilan d'un autre et les jours passés restent au prévôt et au connétable. `can_correct` de `present()` est vrai pour l'auteur le jour même.
- Messages `report_exists` (FR/EN) : « seuls son auteur (le jour du jeu même), le prévôt et le connétable le corrigent ».

### Added
- **`remove_sections`** (visions, armées/groupes ; jamais le guet) : retire une section du relevé en vigueur, par qui peut corriger ; « rien à changer » est refusé (`report_nothing_to_change`). Tests (1029).

### Removed
- Le message `report_section_exists` (l'auteur peut maintenant remplacer ses sections).

### Deploy notes
- Aucune migration, route, `config/*.php`, `.env` ni paquet. **Le texte légal §6 est en ligne (front #162) et `policy:notify` devait passer avant ce merge.**

## [2026-11-24] — PR #112 (Politique : entrée du changelog — l'auteur corrige son bilan le jour du jeu même)

### Added
- **Entrée `2026-11-24-correction-releve-du-jour`** de `resources/policy/changelog.php` (fil `admin/echanges/module-securite/22` et `23`) : le texte de la Politique §6 est en ligne depuis `front #162` (24/11/2026) ; `substantial: true`, `decided_by: Greg` (la modification change qui peut modifier une donnée). Prête pour `php artisan policy:notify 2026-11-24-correction-releve-du-jour`.

### Deploy notes
- Aucune migration, route, `config/*.php`, `.env` ni paquet. **À lancer ensuite en SSH, à la main : `php artisan policy:notify 2026-11-24-correction-releve-du-jour`** (simulation d'abord ; un seul email par jour), **AVANT** de merger la règle serveur (l'auteur corrige son bilan).

## [2026-11-22] — PR (Fix : bilans de mandat passés du Registre des mines, lecture seule et fenêtrée)

### Fixed
- **Un ancien titulaire peut relire ses bilans** (brief `admin/modules/economie/brief-bilans-passes-mines.md`, fil `admin/echanges/bilans-passes-mines/`, décisions de Greg et Cowork du 22/11/2026) : le bilan de la dernière semaine d'un mandat n'était consultable qu'après la fin du mandat, c'est-à-dire sans plus aucun accès au registre.

### Added
- `MandateAuthority::pastMineReaderMandates()` (règle d'**historique**, les méthodes « maintenant » ne changent pas) : mandats `approved` (**jamais `revoked`**), entrés en fonction, terminés, avec au moins un poste de `MINE_READER_OFFICES` ; `lastMineReaderOffice()`.
- `MineRegistryReader::readForMandate()` ; `readFor()` passe par elle. 🔴 **Fenêtrage d'un mandat passé** : relevés de `in_office_from` − 30 j à `holds_until` **exclu**, jamais rien de postérieur (un ancien titulaire ne lit pas le travail de ses successeurs). Mandat en cours : inchangé, sans borne haute. Ajoute `read_only`, `window`, `mandate.id`, `mandate.ended_at`.
- `access` : `past_mandates` (une entrée par mandat, dernier poste éligible). Route `GET characters/{id}/mine-registry/mandates/{mandate}` (403 `mine_not_reader`, bilingue).
- Tests `Mines/MinePastBalancesTest` ; 1024 tests.

### Deploy notes
- **En SSH après le déploiement : `php artisan route:cache`** (route ajoutée ; sonde : `…/mine-registry/mandates/1` sans jeton répond 401, jamais 404). Aucune migration, aucun `config/*.php`, aucune clé `.env`, aucun paquet.
- Le texte légal correspondant est en ligne (front #153). Le frontend (sélecteur de mandat) suit dans `fix/mine-past-balances` côté frontend.

## [2026-11-22] — PR #108 (Module Sécurité, PR 3-2 : `customs-preview`, couleurs et guet précédent sans enregistrement)

### Added
- **`POST characters/{id}/customs-preview`** (`CustomsReportController@preview`, `CustomsReports::preview`) pour le **Relevé unique** (fil `admin/echanges/module-securite/` 12 à 14) : reçoit `{ pseudos[], city_id? }` et rend `{ today, colours, previous }`. **Couleurs** des seuls pseudos envoyés (casse ignorée, à la date d'ajout du jour du jeu) avec le droit de lire les listes ; **guet du dernier bilan antérieur** de la ville avec le droit de lire ses bilans ; sans titre de sécurité, 422 `no_security_role`, dans les deux langues.
- 🔴 **Rien n'est écrit ni journalisé** (test `CustomsPreviewTest`) : seuls des pseudos arrivent (≤ 2000, sans espace), `throttle:30,1`. Route couverte par `MandateApiErrors::covers`.
- `docs/ARCHITECTURE.md` (route et paragraphe) ; 1012 tests.

### Deploy notes
- **En SSH après le déploiement : `php artisan route:cache`** (route ajoutée ; sonde : `customs-preview` sans jeton répond 401, jamais 404). Aucune migration, aucun `config/*.php`, aucune clé `.env`, aucun paquet.
- Sans danger avant le frontend (front #151) : la route n'est appelée que par le Relevé unique.

## [2026-11-22] — PR #107 (Module Sécurité, PR 3-1 : Registre de douane — bilans, listes rouge/verte, droits, API, export, retrait de pseudo)

### Added
- **Tables** `customs_reports` (un bilan par ville et par jour du jeu, `active` 1/NULL, payload chiffré : brut + analyse par section) et `customs_watchlist_entries` (listes rouge/verte d'une province, pseudo et raison chiffrés) — catégorie C, `nullOnDelete`.
- **`CustomsAccess`** (matrice d'accès), **`CustomsReports`** (seul écrivain des bilans : compléter le jour même, correction par prévôt/connétable, refus d'un parseur trop ancien), **`CustomsWatchlist`** (seul écrivain des listes : un retrait supprime la ligne), `CustomsPseudo` (comparaison en minuscules), `MandateAuthority::securityScope`.
- **API** `characters/{id}/customs-access`, `customs-reports`, `customs-lists` : forme validée strictement, erreurs bilingues (`security.api.*`) ; **le parseur reste au frontend** (le serveur ne re-parse jamais). Lecture sans brut ni auteur ; coloration en minuscules depuis la date d'ajout ; différentiel du guet.
- **Export art. 20** : section `customs_activity`, trace sans contenu (jour, ville, couleur, sections). `SecurityNotConsultableTest` garde la promesse de la politique.
- **`customs:remove-pseudo`** (outil interne hors politique, simulation par défaut) et son formulaire sur `/customs` : des nombres seulement, le pseudo n'est jamais journalisé.
- **Menu admin** : la tuile « Douaniers » passe dans la barre de gauche (icônes Font Awesome 6) avec une **bulle des demandes en attente** (`CustomsAdminController::pendingCount()`).

### Deploy notes
- **En SSH après le déploiement** : `php artisan migrate` (**2 tables**) puis **`php artisan route:cache`** (routes ajoutées : API `customs-access` / `customs-reports` / `customs-lists`, web `customs/remove-pseudo`). Sonde : une route protégée répond 401 sans jeton, jamais 404. Aucun nouveau `config/*.php`, aucune clé `.env`, aucun paquet.
- Texte légal vérifié en ligne le 22/11/2026 (front #148) ; `policy:notify` déjà lancé. Écrans côté joueur : front #149.

## [2026-11-22] — PR #106 (Entrée `policy:notify` de La Salle des gardes)

### Added
- Entrée **`2026-11-22-salle-des-gardes`** du journal des modifications de la politique (`resources/policy/changelog.php`, source unique de `policy:notify`) : texte validé par Greg le 22/11/2026, FR et EN, **substantielle**. Le module n'écrit encore rien (PR 3-1) : l'email dit « conservera quand ce module ouvrira ». Liée au texte en ligne par front #148 et back #105.

### Deploy notes
- FTP seul : aucune migration, route, `config/*.php`, clé `.env` ni paquet. **Après le déploiement**, en SSH : `php artisan policy:notify 2026-11-22-salle-des-gardes` (liste les destinataires, demande confirmation ; un seul email par jour).

## [2026-11-22] — PR #105 (Garde-fou d'inconsultabilité de La Salle des gardes — PR 3-0, volet backend)

### Added
- `SecurityNotConsultableTest` : aucune surface d'administration (routes web, contrôleurs `Web`, vues) ne référence les tables ni les classes des listes rouge/verte et des bilans de défense ; `/customs` ne sert que les douaniers ; les routes de listes et de bilans, quand elles existeront, sont derrière `auth:api` et hors `role:admin`. Contrôles positifs. C'est la vérification que promet la politique (« vérifiée automatiquement à chaque livraison », front #148).
- 🔴 **Noms réservés** : `customs_watchlist_entries`, `customs_reports`, classes `CustomsWatchlist*` et `CustomsReport*`. La PR 3-1 les crée sous ces noms, ou met ce test à jour **avant** de merger.

### Deploy notes
- Aucune migration, route, `config/*.php`, clé `.env` ni paquet ; rien à lancer en SSH. **À déployer avec front #148.** `policy:notify` une fois le texte en ligne, une entrée par jour.

## [2026-11-21] — PR #104 (Module Sécurité, PR 2 : douaniers — demande opt-in validée par le trio, inactivité, page admin)

### Added
- **Douaniers** (brief `admin/content/brief-module-securite.md`, fil `admin/echanges/module-securite/`) : rôle de l'Office, **demandé** par le joueur et validé par le trio, jamais nommé d'office. Tables `customs_officers` (catégorie A) et `province_security_settings` (catégorie C) ; un seul accès ou demande en cours par personnage.
- **Cascade de validation** dans `MandateAuthority` : niveau 1 prévôt/connétable ; niveau 2 capitaine, comte ou maire d'une ville de la province, **seulement sans prévôt ni connétable connu** ; niveau 3 administrateur (page `/customs`). `App\Services\CustomsOfficers` est le seul écrivain.
- **API** `characters/{id}/customs`, `characters/{id}/customs/settings`, `customs-officers/{id}/{approve,reject,revoke}`, erreurs bilingues `security.api.*`.
- **Inactivité** : 90 jours par défaut, réglable de 30 à 365 par le niveau 1 (ou 2) ; tâche `customs:inactivity` (09:00 Paris, heartbeat `customs`) — avec un trio connu, signalement seulement ; sans trio, avis email à 7 jours puis révocation automatique, nouvelle demande possible.
- Section `customs` de l'export art. 20, lignes du registre des traitements, tables déclarées aux tests structurels.

### Deploy notes
- 🔴 **`php artisan migrate`** (deux tables) et **`php artisan route:cache`** (routes API `customs` et web `/customs`) en SSH ; sonde : une route protégée répond 401 sans jeton, jamais 404.
- Aucun nouveau `config/*.php` (durée et bornes en constantes de `CustomsOfficer`), aucune clé `.env`, aucun paquet ; la tâche passe par le cron `schedule:run` existant.
- Aucune donnée de tiers : les listes et les bilans (PR 3) attendent le texte légal.

## [2026-11-21] — PR #103 (Registre des stocks : repères du mandat du lecteur — PR 3b-1)

### Added
- La réponse du registre des stocks (ville et province) porte `mandate: { in_office_from, mid_at, end_at, predecessor_from }` : les repères du mandat **du lecteur** (dirigeant compris), au format du Registre des mines, calculés côté serveur en jours du jeu — mi-mandat et fin = la moitié et la totalité du mandat (**province 30/60, ville 15/30**), fenêtre « prédécesseurs » = 30 jours avant l'entrée en fonction. Constantes de classe (`MID_DAYS`, `END_DAYS`, `PREDECESSOR_DAYS`), jamais de configuration.

### Changed
- `office_from` (ajouté par #102, jamais lu par le frontend) est absorbé dans `mandate`.

### Deploy notes
- Aucune migration, route, `config/*.php`, `.env` ni paquet ; rien à lancer en SSH. Changement additif : à déployer avant la PR frontend 3b, qui lit ces champs.

## [2026-11-21] — PR #102 (Registre des stocks : date d'inscription choisie, `office_from` — PR 3b-0)

### Added
- **Date d'inscription** (brief `10-brief-date-inventaire`, demande de Greg) : `POST …/inventory/province` et `…/inventory/city/registry` acceptent `date` (AAAA-MM-JJ, optionnelle ; absente = jour du jeu en cours), de **14 jours du jeu avant l'entrée en fonction** du titulaire (`BACKDATE_BEFORE_MANDATE_DAYS`, constante) jusqu'à aujourd'hui, jamais le futur (422 sur `date`, `registry_date_out_of_range`). Le conflit se cherche **à la date choisie** : pendant le mandat, 409 `registry_needs_confirmation` puis `confirm_replace` ; **avant le mandat, 409 `registry_before_mandate_locked`** — l'inscription d'un prédécesseur ne se remplace jamais, et le refus ne nomme personne. Un texte identique reste « inchangé ».
- La réponse du registre porte **`office_from`** (jour du jeu d'entrée en fonction du mandat du lecteur : base des repères de mi-mandat et de fin de mandat de la PR 3b) et **`backdate_min`** (pour qui écrit).
- `MandateCalendar::gameDayOf` et `shiftGameDay` ; `MandateAuthority::provinceInventoryMandate` et `provinceInventoryReaderMandate`.

### Deploy notes
- Aucune migration, route, `config/*.php`, `.env` ni paquet ; rien à lancer en SSH. Le champ `date` est optionnel : le frontend actuel continue de fonctionner sans changement.

## [2026-11-21] — PR #101 (Registre des stocks : le jour du jeu en cours)

### Added
- `today` dans la réponse du registre des stocks (`GET characters/{id}/inventory/province` et `…/inventory/city/registry`) : le **jour du jeu en cours**, bascule à **04:00 Paris** (`MandateCalendar::today()`), pour que la page dise l'âge de la dernière inscription (« il y a 2 jours, le 24/05. ») au format du Registre des mines sans recalculer la bascule dans le navigateur. Tests : le jour change à 04:00, pas à minuit.

### Deploy notes
- Aucune migration, route, `config/*.php`, `.env` ni paquet ; rien à lancer en SSH. À déployer avant la PR frontend « Registre des stocks » (front #144), qui lit ce champ.

## [2026-11-20] — PR #100 (Registre des stocks : ville, 409 + confirm_replace)

### Added
- **Registre des stocks de la VILLE** : table `city_inventory_snapshots` (une table par niveau, vraie FK, catégorie C, `nullOnDelete`, payload chiffré, `active` 1/NULL, `office_key` = `MayorMandate::LEVEL`), jumelle de `province_inventory_snapshots`. Routes `GET` / `POST characters/{id}/inventory/city/registry` : le **maire en fonction seul** lit et inscrit ; un nouveau maire voit l'historique complet de ses prédécesseurs.
- Socle `InventoryRegistry` (province et ville) ; libellé `mayor` dans `mandates.offices` ; `CheckModuleData` et listes d'enforcement (cycle de vie C, export exclu, non-consultable) couvrent la nouvelle table.

### Changed
- **409 `registry_needs_confirmation` puis `confirm_replace`** (contrat des mines) sur `POST inventory/province` et le registre de la ville : un autre texte le même jour n'est plus remplacé en silence (aucun appelant jusque-là). `replaced` devient l'auteur remplacé (`{id, pseudo, office_key, office_label, taken_on, saved_at}`) ou `null`, au lieu d'un booléen.
- **Auteurs** (politique §3, front #143) : l'auteur d'une inscription en vigueur n'est jamais nommé (`by_me`) ; le pseudo n'apparaît que pour le rédacteur remplacé (`replaced`) et pour l'exemplaire à remplacer (`existing` du 409). Le bailli n'écrit pas ; pas de registre personnel (fil `admin/echanges/_clos/registre-stocks/`, Q1-Q6).

### Deploy notes
- ⚠️ **`php artisan migrate`** (table `city_inventory_snapshots`) **et `php artisan route:cache` en SSH** (route ajoutée : sinon 404 ; sonde : `…/inventory/city/registry` doit répondre **401** sans jeton). Aucun `config/*.php` ni `.env`, aucun paquet.
- Texte légal §3/§5 déjà en ligne (front #143) ; `policy:notify` (back #99) à la main.

## [2026-11-20] — PR #99 (Journal de politique : « Registre des stocks »)

### Added
- Entrée `2026-11-20-registre-des-stocks` dans `resources/policy/changelog.php` (`substantial: true`, `decided_by: Greg`) : l'Office conserve un historique daté des inventaires municipaux et comtaux, enregistrés à l'initiative du titulaire (Registre des stocks) ; le pseudo du rédacteur précédent reste visible dans l'historique ; rien ne change pour l'inventaire personnel ni pour les lecteurs (§6). Résumé FR/EN de Cowork (fil `admin/echanges/_clos/registre-stocks/`), texte légal en ligne par front #143.

### Deploy notes
- Aucune migration, route ni config. **`php artisan policy:notify` se lance à la main (Greg), pas avant que le texte front #143 soit déployé** ; la `date` de l'entrée (20/11/2026) est celle de la mise en ligne.

## [2026-11-20] — PR #98 (Le jour du jeu commence à 04:00 heure de Paris)

### Fixed
- **Les mandats, les prix et les relevés respectent l'heure de bascule du jeu : 04:00 heure de Paris, pas minuit** (constat de Greg, 20/11/2026 ; fil `mandats-heure-bascule`, validé par Cowork). Le mandat de maire de Buldo finissait à 00:00 : sorti de fonction 4 h trop tôt, niveau « Ville » de l'inventaire disparu pendant la nuit. Un mandat « commencé le 21/10 » entre maintenant en fonction le 21/10 à **04:00** et, pour 30 jours (60 pour un conseiller), finit le 20/11 à **04:00**. Les durées annoncées aux joueurs ne changent pas.
- `MandateCalendar::GAME_DAY_STARTS_AT_HOUR = 4` (**constante**, jamais `config/*.php` : cache de configuration de la prod) ; `startOfGameDay` = 04:00, `endOfGameDay`, `today()` = jour du jeu en cours. Même jour du jeu pour les prix (`canEditPriceOn`, `MinePrices`), le registre des mines et le registre des stocks de la province ; tâches planifiées, délais de grâce en jours et affichages `d/m/Y` inchangés.

### Changed
- **Migration** `2026_11_20_000001_shift_mandate_instants_to_game_day_04h` : +4 h sur les instants dont l'heure locale Paris est exactement 00:00:00 (`mayor_mandates`, `council_mandates` : `valid_until`, `in_office_from`, `holds_until` ; `council_office_periods`, `office_history_archive` : `started_at`, `ended_at`). Une valeur posée à la main à une autre heure ne bouge pas ; rejouable ; `down()` sans effet (documenté).
- ADR « Le jour du jeu commence à 04:00 » dans `docs/DECISIONS.md` ; `docs/ARCHITECTURE.md` mis à jour. 7 tests (878).

### Deploy notes
- 🔴 **`php artisan migrate` à lancer à la main en SSH après le déploiement** (le déploiement ne lance pas les migrations). Aucune route ajoutée (pas de `route:cache`), aucun `config/*.php` (pas de `config:cache`), aucun paquet, pas de `cache:clear`. Vérifier ensuite qu'un mandat en fonction affiche sa fin à 04:00 (`/mandates/running`).

## [2026-11-19] — PR #96 (Grille des lots dans le dashboard et bandeau de stats compact)

### Added
- **Fil d'activité du dashboard** : quatre événements de la Grille des lots — grille créée, tirée (`drawn_at` ; le tirage mène directement à `confirmed`), clôturée, et lot attribué (`player` renseigné, daté de `updated_at`). Approximation assumée : marquer un lot « remis » (`is_taken`) peut le faire remonter dans le fil. 4 tests (871).

### Changed
- **Alerte d'inactivité** : elle boucle sur `AnimKinds` et couvre désormais les grilles des lots. `anim:close-inactive` les fermait déjà à 30 jours, mais le dashboard n'avertissait que pour Décode. `organizerName()` factorise le calcul de l'organisateur.
- **Cartes compteurs → bandeau de stats** : 6 cellules par domaine (Comptes, Personnages, Mandats, Économie, Animation, Sécurité réservée au module Douane). `$counts` est regroupé par domaine ; clés `card_*` remplacées par `stat_*`. Les sous-textes « ouverts cette semaine » (coffres) et « lots attribués cette semaine » disparaissent avec les cartes. Filets entre cellules : `divide-x` dès `lg`, `gap-px` en dessous.

### Deploy notes
- Aucune migration, aucune route, aucun `config/*.php`, aucun paquet : déploiement FTP seul, **rien à lancer en SSH**. Les nouvelles classes Tailwind sont compilées par `npm run build` dans `deploy.yml`.

## [2026-11-19] — PR #95 (Accès administrateur sur la page 503 du panneau Blade)

### Added
- **Accès administrateur sur la page 503 du panneau d'administration** (le secret de maintenance avait été perdu pendant la mise en ligne de Laravel 13) : `resources/views/errors/503.blade.php` remplace la page standard de Laravel. **Pendant une maintenance seulement**, un lien « Accès administrateur » déplie un champ masqué ; le navigateur ouvre `/{secret}`, l'adresse que Laravel reconnaît pour poser le cookie de contournement. Le secret n'est jamais écrit dans la page ; un secret faux ramène sur la même page. Un 503 d'une autre origine n'a pas de formulaire ; l'API reste en JSON.
- Pour relire le secret actif en SSH : `grep -o '"secret":"[^"]*"' storage/framework/down` (documenté dans `docs/ARCHITECTURE.md`). 4 tests (867).

### Deploy notes
- Une vue Blade : déploiement FTP seul, **rien à lancer en SSH** (aucune route, aucun `config/*.php`, aucune migration). `php artisan view:clear` seulement si l'ancienne page 503 s'affichait encore lors d'une prochaine maintenance.

## [2026-11-18] — PR #94 (Migration vers Laravel 13, PHP 8.4, Pest 4 et Passport 13.12)

### Changed
- **Laravel 12.71 → 13.43.0**, `laravel/tinker` 2 → 3.2, **Pest 3 → 4.7** (PHPUnit 11 → 12 : `pest-plugin-laravel` 3 ne supportait pas Laravel 13), **Passport 13.7 → 13.12** (`phpseclib` 3 → 4.0.3, seulement tiré par Passport). Migration suivie avec la commande `upgrade-laravel-v13` de Laravel Boost (brief `brief-laravel13.md`, Phase 2).
- **PHP 8.4 partout** : `composer.json` `^8.4`, `Dockerfile.dev`, CI (`tests.yml`, deux tâches) — la même version que la prod (8.4.27 depuis le 18/11/2026).
- `config/session.php` : `serialization` = `json` (défaut de Laravel 13) ; `config/cache.php` : `serializable_classes` = `false` (aucun objet PHP en cache : audit de back #93).
- `ItemIconsTest` : `Js::from` garde les accents en Laravel 13 ; l'apostrophe reste échappée.

### Removed
- `app/Http/Middleware/VerifyCsrfToken.php` : reste inutilisé du squelette Laravel 10 (le middleware s'appelle désormais `PreventRequestForgery`).

### Deploy notes
- ⚠️ **Mise en ligne sous maintenance** : workflow « Maintenance » `down`, merge, puis **en SSH** `composer install --no-dev --optimize-autoloader` (sans `--ignore-platform-req=ext-sodium` : `sodium` est présente en PHP 8.4), `php artisan config:cache` (deux `config/*.php` modifiés) et `php artisan route:cache`, essai par le bypass, puis « Maintenance » `up`. Pas de `migrate`.
- **Les sessions du panneau d'administration Blade sont invalidées une fois** (`session.serialization` = `json`) : l'administrateur se reconnecte. L'API joueurs n'est pas touchée (jetons Passport).
- Vérifier : `composer show | grep -E "^(laravel/framework|laravel/passport|phpseclib/phpseclib) "` → 13.43.0, 13.12.0, 4.0.3.

## [2026-11-18] — PR #91 (Annonces du site : prévenir d'une maintenance à l'avance)

### Added
- **Annonces du site** (demande de Greg du 18/11/2026) : table `site_announcements` (message FR/EN, échéance **précise OU en période** — « cette semaine » —, fenêtre de visibilité, retrait manuel ; dates en UTC, saisies à Paris), `GET /api/v1/announcements/current` (publique, `max-age=60`) qui sert **une seule annonce** (la maintenance la plus proche) et remplace `{quand}` / `{when}` par la date ou la période dans la langue du message (« le 24 novembre à 22 h 00 », « cette semaine », « la semaine prochaine »…), page d'administration `/announcements` (rôle `admin` : créer, modifier, retirer/remettre, supprimer).
- Visibilité : de `visible_from` à `visible_until` ; à défaut jusqu'à la fin de la maintenance, puis jusqu'à son début.
- 29 tests (`Feature/Announcements/AnnouncementsTest`) ; sections « Annonces du site » de `docs/ARCHITECTURE.md` et du README.

### Changed
- `phpunit.xml` : `memory_limit` 512M (la suite, dans un seul processus, dépassait 128 Mo au test d'export PDF).

### Deploy notes
- ⚠️ **`php artisan migrate`** (1 migration) et **`php artisan route:cache`** (6 routes web + 1 route API) en SSH après le déploiement : sans `route:cache`, `GET /api/v1/announcements/current` reste en 404. Sonde : elle doit répondre 200 `{"success":true,"announcement":null}`. Aucun `config/*.php`, aucune clé `.env`, aucun paquet.

## [2026-11-18] — PR #90 (Correctif : deploy.yml invalide depuis le mode maintenance)

### Fixed
- **`deploy.yml` n'était pas du YAML valide** depuis #89 : deux `run: echo "…"` portaient un `: ` non protégé (« mapping values are not allowed here », ligne 123), GitHub rejetait le workflow sans lancer aucun job — aucun déploiement n'est parti au merge de #89. Passés en bloc littéral (`run: |`).
- Un test (`Feature/Maintenance/MaintenanceModeTest`) lit désormais `deploy.yml`, `maintenance.yml` et `tests.yml` comme du YAML et vérifie les étapes de maintenance de `deploy.yml`.

### Deploy notes
- Le merge de cette PR est le **premier déploiement avec le mode maintenance** : l'API répond 503 pendant l'envoi FTP puis rouvre avant les sondes. Aucune route, aucun `config/*.php`, aucune migration.

## [2026-11-18] — PR #89 (Mode maintenance : l'Office se ferme pendant le déploiement)

### Added
- **Mode maintenance** (brief `brief-mode-maintenance.md`, décisions de Greg du 18/11/2026) : `scripts/maintenance.sh` dépose/retire `storage/framework/down` **par FTP** (le déploiement n'a pas de SSH). `deploy.yml` ferme l'Office juste avant l'envoi et le rouvre avant les sondes ; un envoi en échec le **laisse fermé** ; un Office **déjà fermé** le reste (essai d'une mise à jour par le bypass avant d'ouvrir). Nouveau workflow `maintenance.yml` (`workflow_dispatch`, `down` / `up`).
- **API en maintenance** : 503 JSON `{success: false, message: "maintenance", retry_after: 300}` + `Retry-After`, avec en-têtes CORS. Le site des joueurs affiche alors sa page de maintenance (front #126).
- **Bypass du site des joueurs** : `PreventRequestsDuringMaintenance` accepte aussi le secret dans l'en-tête `X-Maintenance-Bypass` (le cookie natif `/{secret}` reste pour le panneau Blade).
- 12 tests (`Feature/Maintenance/MaintenanceModeTest`) ; section « Mode maintenance » de `docs/ARCHITECTURE.md`.

### Deploy notes
- Secret GitHub **`MAINTENANCE_SECRET`** (créé le 18/11/2026). Aucune route ajoutée, aucun `config/*.php`, aucune clé `.env`, aucune migration : rien à lancer en SSH.

## [2026-11-17] — PR #87 (Notifications admin : un email aux comptes admin à chaque geste qui les attend)

### Added
- **Email aux comptes `admin`** (brief `brief-notifications-admin.md`, arbitrages de Greg du 17/11/2026) : **compte confirmé** (à la confirmation de l'adresse, première fois seulement — un faux compte non confirmé n'écrit à personne), **personnage créé**, **demande de poste**, **demande de renouvellement** (sujet distinct). Français seul, gabarit habituel et bouton vers la page d'administration concernée.
- `App\Services\AdminNotifier` (seul émetteur, une méthode par geste), `App\Notifications\AdminEventNotice`, `lang/fr/admin_notices.php`. Un événement de plus (suppression de compte…) = une méthode de plus ; pas de couche d'événements Laravel.
- 13 tests (`Feature/AdminNotifications/AdminNotificationsTest`) ; section « Notifications d'administration » de `docs/ARCHITECTURE.md`.

### Security
- **Jamais l'adresse email d'un joueur** dans le corps (ni mot de passe, ni lien d'annonce) : un compte se désigne par son numéro et le total des comptes confirmés.
- **L'envoi ne bloque jamais le geste du joueur** : toute exception est attrapée et journalisée (`admin.notification_failed` : genre d'événement et classe de l'exception, jamais son message, qui peut contenir l'adresse).

### Fixed
- Destinataires cherchés avec le garde `web` en clair (`User::role('admin', 'web')`) : sous un jeton `auth:api` le garde par défaut est `api`, où `role('admin')` lève `RoleDoesNotExist` — personne n'aurait jamais été prévenu, en silence (test dédié, jeton API simulé).

### Prod
- **Rien à lancer en SSH** : aucune migration, route, `config/*.php`, clé `.env` ni paquet. Les emails partent dès le déploiement ; le compte `admin` de Greg recevra aussi ceux de ses propres gestes.

## [2026-11-16] — PR #86 (Inventaires : réglage personnel `exportShowIcons`, phase 2 des icônes d'items)

### Added
- Clé booléenne **`exportShowIcons`** dans le document de réglages d'inventaire **personnel** (`InventorySettingsDocument`) : inclure les `[img]` des icônes d'items dans l'export BBCode. Booléen strict, personnelle seulement — ville et province la refusent comme toute clé inconnue. Tests dans `InventorySettingsTest`.

### Prod
- Rien à lancer en SSH : aucune migration, route, `config/*.php`, clé `.env` ni paquet. Livrée avec sa jumelle frontend (front #116) ; s'appuie sur back #85 (clés de réponse de `GET item-icons`, singulier et pluriel), déjà en prod.

## [2026-11-16] — PR #85 (Icônes d'items : correction de la phase 1, singulier et pluriel)

### Added
- **Singulier et pluriel associés à une même icône** (décision de Greg, 16/11/2026) : le jeu écrit « 1 Kilo de minerai de fer » mais « 2 Kilos… ». Une ligne du référentiel porte son nom (singulier) et, facultatif, `item_name_plural` (unique) ; la lecture publique rapproche les deux formes. Un nom, singulier ou pluriel, n'appartient qu'à un seul item, et le pluriel diffère du singulier (`ItemIcon::nameRules`). Saisie à l'ajout et à la modification, page admin et API admin ; la recherche couvre les deux formes.
- Le **singulier se corrige** après l'enregistrement, avec les mêmes garde-fous.
- 29 tests (`Feature/ItemIcons/ItemIconsTest`) : lecture publique, API admin, page admin, garde-fous de la vue.

### Fixed
- `GET item-icons` : les **clés de la réponse sont les noms demandés**, jamais ceux enregistrés ; rapprochement en PHP (`ItemIcon::normalizeName` : casse et espaces superflus ignorés, accents comptés), identique sur SQLite et MariaDB.
- Page admin : une apostrophe dans un texte français rompait le JavaScript de la vue (confirmation de suppression, aperçu) ; ces chaînes passent par `@js()`.
- L'URL du CDN Celsius n'existe plus qu'à un endroit : `ItemIcon::CDN_URL_PATTERN`.

### Changed
- `GET item-icons` : cache `public, max-age=86400, stale-while-revalidate=3600` (brief du 13/11/2026).
- Page `/item-icons` à 75 % de la largeur.

### Prod
- **`php artisan migrate` en SSH après le déploiement** : colonne `item_icons.item_name_plural` (nullable, unique). Sans elle, la lecture publique des icônes et la page admin échouent.
- Aucune route ajoutée (pas de `route:cache`), aucun `config/*.php`, aucun paquet, aucune clé `.env`.

## [2026-11-11] — PR #84 (Journal de la politique : entrée « Gestion des stocks »)

### Added
- Entrée `2026-11-11-gestion-des-stocks` dans `resources/policy/changelog.php` (substantielle, décidée par Greg) : nouveau traitement (réglages et texte des inventaires collés, chiffrés, pour un compte ; historique de la province) et nouveaux destinataires. Ne s'envoie (`php artisan policy:notify`) qu'une fois le texte en ligne (front `feat/inventory-legal`).

### Prod
- Aucun `config/*.php`, aucune route, aucun paquet. Le journal est lu à l'exécution : rien à mettre en cache. Après la mise en ligne : `policy:notify` par Greg (un seul email par jour ; `--again` si un envoi a déjà eu lieu aujourd'hui).

## [2026-11-11] — PR #83 (Inventaires : réglages en base aux trois niveaux, texte collé chiffré, historique de la province)

### Added
- **Réglages d'inventaire en base pour un joueur connecté**, aux trois niveaux (une table chacune, vraie clé étrangère) : **personnage** (`character_inventory_settings`, supprimé avec lui, catégorie A), **ville** (`city_inventory_settings`, le maire) et **province** (`province_inventory_settings`, le commissaire au commerce ; le dirigeant lit) en catégorie C. Un document JSON de clés connues (catégories personnalisées et masquées, ordre, couleur, assignations objet → catégorie ; options d'export et visibilité pour le personnel seulement), **écriture à version** (409 sinon).
- **Dernier inventaire collé, chiffré** (`MODULE_DATA_KEY`) : un exemplaire remplacé à chaque collage pour le personnage et la ville.
- **Historique des inventaires de la province** (`province_inventory_snapshots`, calqué sur `mine_reports`) pour les bilans du commissaire au commerce : un exemplaire par jour de Paris, remplacé sans rien effacer, texte chiffré, successeur voit tout, auteur jamais nommé.
- **Copie des réglages personnels** vers un autre personnage du même compte (confirmation si la cible en a), sans le texte collé.
- API `characters/{id}/inventory-scopes`, `inventory-settings/{personal|city|province}`, `inventory-settings/personal/copy`, `inventory/{personal|city}`, `inventory/province` ; autorisation par le poste tenu **maintenant** (`MandateAuthority::inventoryCity`, `canManageProvinceInventory`, `canReadProvinceInventory`).
- Les réglages personnels figurent dans l'**export du compte** (JSON, section `inventory`, et résumé dans le PDF) ; ceux de la ville et de la province, non (communautaires).
- Garde-fous : quatre tables classées au test de cycle de vie et à la couverture de l'export, test de non-consultation par l'administration, quatre lignes au registre des traitements.

### Changed
- `module-data:check` relit aussi `anim_rewards_grids.organizer_email`, qui n'y figurait pas (la Grille des lots chiffre l'adresse comme Décode).
- Commentaire périmé de `AccountExportCoverageTest` corrigé : la grille privée est en catégorie A depuis le 11/11.

### Prod
- ⚠️ `php artisan migrate` (4 migrations) et `php artisan route:cache` (8 routes ajoutées). Aucun `config/*.php`, aucune clé `.env`, aucun paquet. **Rien ne se met en ligne avant le texte légal** (fil `admin/echanges/inventaire-scopes/`, Cowork). Le frontend n'est pas encore branché sur cette API.

## [2026-11-11] — PR #82 (Grille des lots, 2ᵉ activité du module Animation ; emails et écran /anim communs avec Décode)

### Added
- Activité **Grille des lots** (`rewards`) : tables `anim_rewards_grids` / `anim_rewards_lists`, `RewardsGridWorkflow` (création, lots, tirage, attribution, remise, clôture, réouverture, suppression), API **privée** (propriété par personnage) et **sans compte** (slug + mot de passe dans le corps), page publique par slug, réinitialisation du mot de passe et confirmation d'email (comme Décode le code).
- Le **tirage fait passer la grille directement à `confirmed`** (décision de Greg, 10/11/2026) : pas d'étape « confirmer ».
- **Plusieurs lots en une requête** : `POST …/lots` accepte `names` (liste) en plus de `name`, pour les deux modes ; une seule transaction, **tout ou rien** (`grid_full` si la liste dépasse les cases libres). Une quantité n'est que des doublons de nom. Une requête pour 100 lots au lieu de cent (limite de 60 par minute).
- **Dimensions de 3 à 20 cases par côté** (`AnimRewardsGrid::MIN_SIDE`/`MAX_SIDE`, Greg, 11/11/2026) ; le message de refus donne les bornes.

### Changed
- **Emails de la Grille des lots** (option A de Greg, 11/11/2026) : la grille sans compte envoie la confirmation d'adresse, le lien de réinitialisation (adresse confirmée) et l'avis de changement de mot de passe, comme Décode le code. `DecodeMailer` devient **`AnimMailer`** et les notifications communes `Anim*` (`AnimKinds` porte désormais, par type, ses liens, son service de réinitialisation et la présence d'un compte rendu) ; le texte de confirmation nomme le type et ne promet un compte rendu que pour Décode. Un échec d'envoi se journalise `anim.mail_failed` (type, identifiant, genre — jamais l'adresse).
- **`/anim` est un écran commun** : surveillance et recours (clore, supprimer avec confirmation, émettre un lien) pour **tous** les types d'activité ; les routes passent à `anim/activities/{kind}/{id}`.
- **Une grille privée disparaît avec son personnage ou son compte** (catégorie A, `cascadeOnDelete`, comme Décode le code) : la migration `anim_rewards_grids` est modifiée en place — `character_id` en `CASCADE` (base de dev : `ALTER` à la main).
- **Un nouveau type d'activité naît inactif** (`AnimActivityTypeSeeder::TYPES`) : `rewards` est créé `is_active = false`, `decode` reste actif ; le seeder ne touche jamais `is_active` d'un type existant.

### Prod
- ⚠️ `php artisan migrate` (tables et type `rewards`, **créé inactif** : il n'apparaît pas dans le menu et refuse toute création) et `php artisan route:cache` (routes ajoutées). **Rien ne se déploie avant le texte légal** (politique, cookies, « Vos données », registre des traitements : lignes `anim_rewards_grids` / `anim_rewards_lists`). 🔴 **Ne l'activer** (bouton « Activer » de `/anim`, panneau d'administration) **qu'une fois le texte légal en ligne**.
- `anim:close-inactive` (30 jours sans action) et `anim:purge-closed` (sans compte, closes depuis 5 ans) **couvrent aussi les grilles** : factorisées avec Décode le code par `App\Support\AnimKinds` (commandes renommées `CloseInactiveAnimActivities` / `PurgeClosedAnimActivities`, signatures et battements de cœur inchangés). `lastActionAt` d'une grille rend toujours un Carbon.

## [À compléter au merge] — back #73 (export de données art. 20 RGPD — GET auth/account/export)

### Added
- Route `GET /api/v1/auth/account/export` (`auth:api`, `throttle:6,1`) : export JSON daté des données du compte connecté
  (email, rôles, personnages avec résidence en noms, mandats avec statut effectif et lieu en noms).
  `Content-Disposition: attachment`, `Cache-Control: no-store`, `JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE`.
  Exclus volontairement : `password`, `remember_token`, identifiants internes, jetons OAuth, note admin des mandats.
- `App\Services\AccountExport` : service en 4 sections ; modules futurs ajoutent leur section sans toucher au contrôleur.
- `AccountExportCoverageTest` (Enforcement) : garde-fou — toute table liée à un compte doit être déclarée exportée ou exclue.

⚠️ **Prod** : aucune migration ni config. Routes mises en cache → `php artisan route:cache` en SSH après déploiement.

## [2026-10-30] — back #75 (gestion du compte en self-service)

### Added
- Route `PATCH /api/v1/auth/account/email` (`auth:api`, `throttle:6,1`) : demande de changement d'email —
  vérifie le mot de passe actuel, stocke la nouvelle adresse dans `users.pending_email`, envoie un lien signé
  de confirmation (`VerifyEmailChange`) à la nouvelle adresse (pattern verify-before-apply).
- Route `GET /api/v1/auth/account/email/verify/{id}/{hash}` (lien signé `account.email.verify`) : confirme
  le changement, applique `pending_email → email`, notifie l'ancienne adresse (`EmailChanged`), révoque tous
  les tokens OAuth.
- Route `PATCH /api/v1/auth/account/password` (`auth:api`, `throttle:6,1`) : changement de mot de passe —
  vérifie le mot de passe actuel, met à jour le hash, révoque tous les tokens **sauf le courant** (le joueur
  reste connecté).
- Route `PATCH /api/v1/admin/characters/{character}/pseudo` (`auth:api`, `role:admin`) : correction du pseudo
  d'un personnage par l'admin, sur demande du joueur (erreur à l'inscription).
- Notifications `VerifyEmailChange` (nouvelle adresse, lien signé) et `EmailChanged` (ancienne adresse,
  confirmation après changement) — bilingues FR puis EN.
- Migration `users.pending_email` (nullable, colonne 9).

⚠️ **Prod** : migration à lancer (`php artisan migrate`) ; routes ajoutées → `php artisan route:cache` en SSH.

## [À compléter au merge] — PR #74 (export de données art. 15 RGPD — GET auth/account/export/pdf)

### Added
- Route `GET /api/v1/auth/account/export/pdf` (`auth:api`, `throttle:6,1`) : export PDF lisible (art. 15 RGPD)
  généré par DOMPDF (`barryvdh/laravel-dompdf ^3.1`). Deux pages : page 1 en français, page 2 en anglais.
  Logo, royaumes traduits en français, statuts traduits FR/EN, sections Compte / Personnages / Postes déclarés /
  Non inclus, disclaimer « outil non officiel ». `Content-Disposition: attachment`, `Cache-Control: no-store`.
- Logo PNG ajouté dans `public/images/email/` (servi par le backend Docker, même fichier que `frontend/public/`).
- `Dockerfile.dev` : extension PHP GD activée (requise par DOMPDF pour afficher les images PNG).

⚠️ **Prod** : aucune migration. Route ajoutée → `php artisan route:cache` en SSH après déploiement.

## [2026-10-28] — PR #72 (Décode le code : première activité du module Animation)

### Added
- Activité **« Décode le code »** (Mastermind à 5 chiffres) du module Animation, en deux modes : **privé** (lié au personnage, supprimé avec lui ou avec le compte) et **sans compte** (adresse publique + mot de passe haché, pseudo obligatoire, email facultatif confirmé, empreinte HMAC de l'IP). Tables `anim_*`, services `Decode*`, API `anim/*` et `decode-activities/*`, cinq emails bilingues, export BBCode, administration `/anim` (recours pour les activités sans compte uniquement).
- Le code du coffre en cours n'est renvoyé à personne, organisateur compris ; chiffré par `MODULE_DATA_KEY`.
- Tâches planifiées `anim:close-inactive` (30 jours sans action, deux modes) et `anim:purge-closed` (page figée sans compte supprimée 5 ans après la clôture).
- Entrée **substantielle** `2026-10-28-decode-le-code` au journal de la politique (`policy:notify` à lancer à la main une fois le texte en ligne, front #101).

### Prod
- 🔴 `php artisan migrate` (tables `anim_*`, type `decode`), puis `php artisan route:cache` (sinon 404) ; cron `schedule:run` requis ; aucun nouveau `config/*.php` ni clé `.env`.
- ⚠️ Mesurer `$request->ip()` derrière O2Switch avant d'activer le mode sans compte (`DecodeIp` renvoie nul pour une adresse privée).

## [2026-10-17] — PR #71 (objets des emails sans « Office des coffres — »)

### Changed
- Les objets de tous les emails des joueurs et de l'admin (confirmation d'adresse, mandats, rappels, politique, comptes inactifs ou non
  confirmés, vérifications) ne commencent plus par « Office des coffres — » (Greg, 17/10/2026) : l'expéditeur le dit déjà. Seuls les
  fichiers de langue changent, aucun texte de corps.

## [2026-10-16] — PR #70 (policy:notify : un seul email par jour)

### Changed
- `policy:notify` regroupe par défaut les entrées substantielles non envoyées du jour en **un seul email** (`--day`, ids en argument),
  une ligne notée par entrée ; un second envoi le même jour est refusé sans `--again`. Le résumé de `2026-10-16-prix-des-mines`
  retrouve son texte d'origine (les deux entrées du 16/10 partent ensemble). ⚠️ Mode d'emploi du §10 changé : voir `docs/ARCHITECTURE.md`.

## [2026-10-16] — PR #69 (journal de la politique : un seul email pour les deux modifications du jour)

### Changed
- Le résumé de `2026-10-16-prix-des-mines` reprend la phrase du commissaire au commerce (lecture du Registre) : Greg n'envoie qu'un
  email (`policy:notify 2026-10-16-prix-des-mines`) ; `2026-10-16-commerce-lit-registre` reste au journal, **sans envoi propre**.

## [2026-10-16] — PR #68 (journal de la politique : les prix des mines de la province)

### Added
- Entrée `2026-10-16-prix-des-mines` du journal de la politique (`resources/policy/changelog.php`), **substantielle** (décision de
  Greg, 16/10/2026), résumé FR/EN : prix conservés sans limite de durée avec le personnage qui les a saisis ou corrigés, email
  quotidien aux autres titulaires, lien coupé à la suppression du compte. Texte en ligne depuis front #94.
  ⚠️ Le « 7 jours » de la politique (§5) est `mandates.price_edit_grace_days` : le texte change avant lui.
- Après déploiement : `php artisan policy:notify 2026-10-16-prix-des-mines` en SSH (Greg).

## [2026-10-16] — PR #67 (journal de la politique : le commissaire au commerce consulte le Registre des mines)

### Added
- Entrée `2026-10-16-commerce-lit-registre` du journal de la politique (`resources/policy/changelog.php`), **substantielle**
  (décision de Greg, 16/10/2026), résumé FR/EN : le commissaire au commerce rejoint la liste de ceux qui consultent le
  Registre des mines (§6). Le texte est en ligne depuis front #91, la règle depuis back #64.
- ⚠️ **Prod, après le déploiement** : `php artisan policy:notify 2026-10-16-commerce-lit-registre` en SSH (lancée à la main
  par Greg, jamais planifiée ; elle affiche le nombre de destinataires et demande confirmation). Aucune migration, route ni config.

## [2026-10-16] — PR #66 (mandats : un poste inscrit avec le mandat est tenu depuis l'entrée en fonction)

Retour de Greg : en fonction depuis le 29/09 et validé le 08/10, le commissaire aux mines apparaissait « du 08/10 ».
La validation du poste/mandat ne compte pas dans la date à laquelle le personnage occupe le poste.

### Fixed
- Un titre inscrit avec un mandat déjà en fonction commence à l'**entrée en fonction du mandat** (`App\Support\OfficeStart`),
  plus à la date de la validation du mandat. Une nomination faite après coup commence à sa date. Réserve : si un autre mandat a
  tenu ce poste dans l'intervalle (exclusivité), le début reste la date de la validation.

### Added
- `php artisan mandates:realign-office-starts` (simulation par défaut, `--force`, idempotente) : recale les postes déjà
  inscrits. ⚠️ **Prod, après le déploiement** : la lancer en simulation (le tableau ne doit montrer que les postes attendus),
  puis `--force`. Aucune migration, route ni config.

## [2026-10-16] — PR #65 (prix : la fenêtre du mandat, pas la période de poste)

Constaté en prod le 16/10/2026 : le commissaire aux mines en fonction le 29/09, poste validé le 08/10, ne pouvait pas
dater un prix du 29/09.

### Fixed
- `MandateAuthority::canEditPriceOn` regarde la **fenêtre du mandat** (entrée en fonction → fin effective) d'un mandat
  approuvé qui a connu l'un des trois postes, et non la période de poste (qui naît à la validation). Verrou de 7 jours et
  exclusion des mandats révoqués inchangés. Contrepartie assumée : voir `docs/DECISIONS.md`.
- Bornes du jour de Paris ramenées en UTC (la base stocke en UTC) : la comparaison glissait de 1 à 2 heures.

Aucune migration, route ni config.

## [2026-10-16] — PR #63 (Registre des mines : prix par période et résumé quotidien)

Brief `admin/content/archives/brief-prix-registre.md`, décisions de Greg des 14 et 15/10/2026.

### Added
- Table `province_mine_prices` (catégorie C) : prix des cinq ressources et taux horaire d'une province **à partir d'une
  date d'effet** (`effective_from` unique par province, pas de `effective_to`, `decimal(10,2)`) ; l'auteur est un
  **personnage** (`nullOnDelete`). Exclue de l'export art. 20 (donnée communautaire de la province).
- `MinePrices` (seul écrivain) ; `MandateAuthority` : `canManagePrices` (commissaire au commerce, commissaire aux
  mines, bailli — égaux), `canReadPrices` (+ dirigeant), `canEditPrice` (poste tenu à la date d'effet, grâce de 7 jours,
  mandats révoqués exclus).
- API : `GET provinces/{id}/mine-prices` (+ `/current`), `POST` et `PUT` (throttle 10/min), **pas de `DELETE`** ;
  `GET characters/{id}/mine-registry` renvoie aussi `prices: {write, read}`.
- Un relevé inscrit **fige** dans son `payload` les prix en vigueur à sa date.
- `php artisan mines:prices-digest` : résumé quotidien à 15:00 Paris (email bilingue, seulement s'il y a eu des
  changements, jamais pour ses propres changements) ; heartbeat `prices`.

### Prod — à faire dans l'ordre, juste après le déploiement
- ⚠️ `php artisan migrate` : le déploiement ne la lance pas, et l'enregistrement d'un relevé interroge la nouvelle table.
- ⚠️ `php artisan route:cache` (routes ajoutées) et `php artisan config:cache` (`config/mandates.php` modifié).
- Sonde : `GET /api/v1/provinces/1/mine-prices` doit répondre **401** sans jeton, jamais 404 ;
  `php artisan mandates:status` doit lister la tâche `prices`.

## [2026-10-15] — PR #64 (le commissaire au commerce consulte le Registre des mines)

### Changed
- `MandateAuthority::MINE_READER_OFFICES` inclut `commissaire_commerce` : il **consulte** le Registre
  (lecture seule, comme le dirigeant) ; `canManageMines` est inchangé, l'écriture reste au commissaire aux
  mines et au bailli. Messages de refus de lecture mis à jour (FR/EN). Décision de Greg, 15/10/2026.
- ⚠️ Déployé **après** front #92 (le texte de la politique d'abord). Ensuite : entrée de journal
  substantielle (`resources/policy/changelog.php`) puis `php artisan policy:notify <id>` par Greg.
  Aucune route, config ni migration.

## [2026-10-11] — PR #62 (journal de la politique : page « Vos données »)

### Added
- Entrée `2026-10-11-vos-donnees` du journal de la politique (`resources/policy/changelog.php`),
  substantielle, résumé FR/EN validé par Greg (fil pages-donnees-joueur, 10 et 12). À merger **après**
  la mise en ligne de front #90, puis `php artisan policy:notify 2026-10-11-vos-donnees` en SSH.

## [2026-10-11] — PR #61 (Registre : la date d'un relevé vient de ses données)

Retour de Greg (10/10/2026) : plusieurs anciens collages inscrits en prod ont tous pris la date du jour,
se sont remplacés entre eux, et l'historique des niveaux s'est lu à l'envers.

### Fixed
- Date d'un relevé = **dernier jour présent dans ses données** (`MineRegistry::reportDate()`) : un collage
  porte les 7 derniers jours du jeu ; un ancien collage rattrape un jour manquant sans remplacer le relevé
  du jour. Date future refusée (`mine_report_future`) ; aucune date = jour de Paris.

### Added
- `php artisan mines:redate` (simulation par défaut, `--force`) : redate les relevés déjà inscrits d'après
  leurs données et remet en vigueur, par province et date, le plus récemment inscrit. Idempotente.
- ⚠️ **Prod, après le déploiement** : `php artisan mines:redate` (lire), puis `--force`.

## [2026-10-10] — PR #60 (Registre des mines, PR 4a : lecture)

Brief `admin/content/archives/brief-registre-mines.md` §7 ; fil `admin/echanges/_clos/registre-mines` (R4).

### Added
- `GET /api/v1/characters/{character}/mine-registry/reports` → `App\Services\MineRegistryReader` :
  relevés de la province (en vigueur et remplacés), déchiffrés **sans le texte brut**, estampilles,
  dates du mandat **du lecteur** (entrée en fonction, mi-mandat +30 j, fin +60 j, Paris) et
  **prédécesseur** (relevés d'autres personnages dans les 30 jours avant, groupés). 403 bilingue sans
  poste de lecture. Contrôle positif fait.
- `MandateAuthority::mineReaderMandate()`.
- ⚠️ **Route ajoutée** : `php artisan route:cache` en SSH après le déploiement.

## [2026-10-09] — PR #59 (contrôle de la clé des données de module)

Incident du 09/10/2026 : `MODULE_DATA_KEY` collée sans son préfixe `base64:` → « Server Error » muet à la
première inscription au Registre des mines.

### Added
- `ModuleDataEncrypter` refuse une clé mal formée (préfixe, base64 strict, 32 octets) en la **nommant**
  (`MODULE_DATA_KEY`, `MODULE_DATA_PREVIOUS_KEYS #n`), jamais en l'affichant.
- `php artisan module-data:check` (lecture seule) : forme des clés, aller-retour, relecture de chaque
  donnée déjà chiffrée — une clé perdue se voit avant qu'une réécriture ne la rende irrattrapable.
  À lancer après tout changement de clé, après `config:cache`. 5 tests, contrôle positif fait.

## [2026-10-08] — PR #58 (Registre des mines : accès affichable)

### Added
- `GET /api/v1/characters/{character}/mine-registry` → `{write, read}` : province (id, nom) où le
  personnage peut écrire / consulter **maintenant**, ou `null`. L'écran du Bilan l'affiche **avant**
  l'envoi (brief §2) ; la règle reste au backend (`canManageMines` / `canReadMines`).
- Réponses d'écriture : `report.province_name`, et `office_label {fr, en}` sur l'auteur remplacé.
- 🐛 Le relevé analysé garde désormais le **libellé** et la **ressource** de chaque mine : sans règle de
  validation, Laravel les retirait (relevé enregistré en dev par Greg le 08/10). Contrôle positif fait.
- ⚠️ **Route ajoutée** : `php artisan route:cache` en SSH après le déploiement (sinon 404).

## [2026-10-08] — PR #57 (Registre des mines, PR 1b : écriture)

Brief `admin/content/archives/brief-registre-mines.md` §3, §6 ; fil `admin/echanges/_clos/registre-mines` (R3, R3 bis).
Ouverte après `policy:notify 2026-10-08-registre-des-mines` (texte d'abord).

### Added
- `POST /api/v1/characters/{character}/mine-reports` (`auth:api`, `throttle:6,1`) → `App\Services\MineRegistry`,
  seul écrivain : autorisation `canManageMines()`, province du **poste**, date du jour **à Paris côté
  serveur**, poste estampillé, payload chiffré (texte brut, relevé analysé, prix, taux).
- **Ajout seul** : même province et même jour → 409 avec l'auteur à remplacer, puis remplacement sur
  `confirm_replace` (l'ancien reste, `active` NULL, `replaced_by_id`).
- **R3 bis** : refus si le relevé **analysé** est identique ou en dit strictement moins
  (`MineRegistry::facts()`, clavetage sur le nœud, sans libellé de langue). Contrôles positifs faits.
- Messages FR/EN `lang/{fr,en}/mines.php`, au contrat de `MandateApiErrors` (codes `mine_*`).

## [2026-10-08] — PR #56 (journal de la politique : le Registre des mines)

### Added
- `resources/policy/changelog.php` : entrée **substantielle** `2026-10-08-registre-des-mines` (texte en
  ligne par front #84 et #85), résumé FR/EN de l'email. Une entrée propre à cette modification
  (Greg, 07/10). Envoi : `php artisan policy:notify 2026-10-08-registre-des-mines` en SSH, à la main.

## [2026-10-08] — PR #55 (Registre des mines, PR 1a : schéma)

Brief `admin/content/archives/brief-registre-mines.md` §2, §3, §5 ; fil `admin/echanges/_clos/registre-mines` (07 :
feu vert de Greg pour la PR 1a seule). **Ne stocke rien** : l'API d'écriture (PR 1b) attend le texte
de la politique en ligne et `policy:notify`.

### Added
- Table `mine_reports` + modèle `MineReport` : axes en clair, `payload` chiffré par `MODULE_DATA_KEY`.
- **Ajout seul, tenu par la base** : `active` = 1 / NULL et index unique `(province_id, reported_at,
  active)` — un seul relevé actif par province et par date, les remplacés s'accumulent (vérifié sur
  MariaDB et SQLite ; contrôle positif : sans l'index, le test échoue).
- `character_id` en `nullOnDelete`, **catégorie C** (`UserDataLifecycleTest`) : le relevé reste, le lien
  vers l'auteur est coupé.
- `MandateAuthority::canReadMines()` : le dirigeant de la province (comte, duc…) **consulte** le registre (Greg,
  08/10/2026 : « c'est le chef de la province ») ; l'écriture reste à `canManageMines()`. Remplace le
  « jamais le comte » du brief §4. Contrôle positif fait.
- `MandateAuthority::canManageMines()` : province du **poste** (commissaire aux mines ou bailli), jamais
  la résidence ; vérifie le titre.

⚠️ **Prod** : migration à lancer en SSH (`php artisan migrate`), le déploiement ne le fait pas.

## [2026-10-07] — PR #54 (les tests n'écrivent plus dans les journaux)

### Changed
- `phpunit.xml` : `LOG_CHANNEL=null` (`force="true"`, sinon le `LOG_CHANNEL` du conteneur
  l'emporte). Les erreurs **simulées** par les tests — « SMTP refusé » de `PolicyNotifyTest` —
  finissaient dans `storage/logs` du poste de dev, indiscernables d'une vraie : elles ont été prises
  le 07/10 pour un échec de `policy:notify` en prod (fil `bilan-mines`, 09 et 10). Contrôle positif :
  avec l'ancienne configuration, la ligne réapparaît.

## [2026-10-05] — PR #53 (plus aucun lien vers le domaine admin dans les emails)

Suite d'un email de test classé en spam (SPF, DKIM et DMARC pourtant PASS). Décision de Greg :
aucun domaine `odc-admin` dans un email de joueur — il ressemble à de l'hameçonnage.

### Fixed
- Logo servi par le site des joueurs (front #80) ; version texte des emails alignée sur le HTML
  (elle affichait le panneau admin en tête, « Tous droits réservés » et un lien en Markdown brut).
- Liens de confirmation d'email vers `/verify-email` du site (`EmailVerificationLink`, front #81),
  qui rappelle l'API en JSON ; la redirection reste pour les liens envoyés avant.

## [2026-10-04] — PR #52 (gabarit des emails, tous bilingues)

### Changed
- **Gabarit des emails** aux couleurs de la charte (`resources/views/vendor/{mail,notifications}`) :
  logo PNG, carte claire à liseré orange, bouton orange, pied « outil non officiel » bilingue.
  Plus de « Bonjour ! » ajouté par Laravel avant notre salutation, signature sur plusieurs lignes,
  ligne d'aide bilingue, filet entre français et anglais.
- Signature « Ludiquement, » / « Playfully, » ; « English version below. » retiré ; email
  d'inscription bilingue. `EmailLayoutTest` (10 tests).

## [2026-10-04] — PR #51 (première entrée du journal de la politique, purge activée)

Étape 5 du brief `admin/content/archives/brief-politique-promesses.md`, après la mise en ligne du texte
(front #79).

### Changed
- Journal `resources/policy/changelog.php` : entrée `2026-10-04-comptes-inactifs` (substantielle,
  Greg), premier envoi réel de `policy:notify`.
- `accounts.enforce` → `true` : `accounts:purge` cesse d'être une simulation. Lié par test à
  l'entrée substantielle du journal.

## [2026-10-04] — PR #50 (purge : refus de tourner sans configuration valide)

Correctif de la PR #49, après un incident en prod le 04/10/2026 (rien envoyé, rien supprimé).

### Fixed
- Config en cache d'avant `config/accounts.php` : durées lues à 0 jour, la simulation listait le
  compte de Greg pour un préavis « suppression le jour même ». `accounts:purge` refuse désormais de
  tourner si une durée manque, vaut 0 ou est incohérente (rien fait, pas de heartbeat) ; même garde
  sur `logs:prune`, qui aurait effacé tous les journaux sauf celui du jour.

## [2026-10-04] — PR #49 (purge des comptes inactifs et non confirmés, en simulation)

Étape 4 du brief `admin/content/archives/brief-politique-promesses.md` (§2).

### Added
- **`accounts:purge`** (09:00 Paris, heartbeat `accounts`, `--dry-run`) : préavis à 11 mois sans
  passage puis suppression à 12 mois (≥ 30 j après le préavis) ; rappel aux comptes non confirmés à
  J+23, avec un lien valable jusqu'à la suppression, puis suppression à J+30 (≥ 7 j après le rappel).
  Aucune suppression sans avis enregistré ; `last_seen_at` nul jamais prévenu ni supprimé ; mandat
  en cours → signalé sur `/dashboard`, pas supprimé. **Livrée en simulation** (`accounts.enforce` =
  `false`) tant que la politique en ligne annonce 2 ans.

### Fixed
- `AccountDeletion` efface les jetons OAuth et `password_reset_tokens` pour **tous** les chemins de
  suppression : par l'admin ou le profil Breeze, l'adresse email survivait dans `password_reset_tokens`.

## [2026-10-04] — PR #48 (purge des journaux par date)

Correctif de la PR #47.

### Fixed
- La rotation de Monolog garde les 180 derniers **fichiers**, pas jours, et ne purge qu'à la
  naissance d'un fichier : en `LOG_LEVEL=error`, des journaux de plus d'un an survivaient.
  **`logs:prune`** efface d'après la date du nom de fichier, chaque jour à 09:00 (Paris), avec
  heartbeat `logs` (alerte `/dashboard`, `mandates:status`).

## [2026-10-04] — PR #47 (rotation des journaux, 180 jours)

Étape 3 du brief `admin/content/archives/brief-politique-promesses.md` (§3).

### Changed
- Journaux applicatifs : canal `stack` → `daily`, **180 jours** écrits en dur (le défaut était 14),
  pour tenir la promesse de `/legal/privacy` §5 (12 mois maximum). `LoggingRetentionTest` déplie la
  pile et échoue sur tout canal sans rotation. ⚠️ Prod : `config:cache` en SSH, et l'ancien
  `laravel.log` à supprimer à la main.

## [2026-10-04] — PR #46 (notification des modifications de la politique, §10)

Étape 2 du brief `admin/content/archives/brief-politique-promesses.md` (fil `admin/echanges/_clos/politique-promesses`).

### Added
- **`php artisan policy:notify <id>`** : lancée à la main, jamais planifiée ; refuse une entrée
  inconnue, mal formée, non substantielle ou déjà envoyée ; comptes vérifiés seulement ; nombre de
  destinataires et confirmation avant l'envoi.
- Journal `resources/policy/changelog.php` (source unique, vide à la livraison), email
  `PolicyUpdated` bilingue FR puis EN sans lien de désinscription, table `policy_notifications`
  (anti double envoi, hors taxinomie des données utilisateur).

## [2026-10-04] — PR #45 (dernier passage des comptes, `last_seen_at`)

Étape 1 du brief `admin/content/archives/brief-politique-promesses.md` (fil `admin/echanges/_clos/politique-promesses`).

### Added
- **`users.last_seen_at`** (indexée) et **`deletion_notice_sent_at`** : mesure de l'inactivité promise
  par `/legal/privacy` §5. Comptes existants remplis à la date de la migration, jamais à `created_at`.
- `App\Support\LastSeen` (seul écrivain, une écriture par jour au plus, `updated_at` intact) et le
  middleware `RecordLastSeen` (groupes `api` et `web`, écriture après la réponse). « Connexion » =
  toute requête authentifiée ; `register`, `verifyEmail`, `login` et `refresh`, publiques, désignent
  le compte elles-mêmes.

## [2026-10-04] — PR #43 (MariaDB en dev et en CI)

### Added
- **Job CI `migrations`** (`tests.yml`) : `php artisan migrate` sur **MariaDB 11.4.13**, le moteur de
  la prod (pilote `mysql`, comme la prod). La suite Pest reste sur SQLite ; `deploy.yml` appelle ce
  workflow, donc une migration refusée par le moteur de prod bloque le déploiement. **Vu échouer**
  le 04/10/2026 (back #42, branche jetable, jamais mergée) : `1074 Column length too big`.

### Changed
- Le dev passe de MySQL 5.7 à **MariaDB 11.4.13** (conteneur `odc-db`) ; README à jour, version de
  prod écrite comme fait daté. Répétition du déploiement sur la structure de prod : les six
  migrations `2026_10_03_*` s'appliquent, 23 tables (brief `admin/content/archives/brief-mariadb-dev.md`).

## [2026-10-04] — PR #44 (mandats de maire et de conseiller comtal, historique des postes)

Lots 1 à 3 du brief `admin/content/archives/brief-mandats.md` et historique des postes, livrés ensemble.

#### Historique des postes

### Added
- **Historique des postes par province** (fil `admin/echanges/_clos/mandats-historique`) : onglet admin
  « Historique » (conseil par titre, maires par ville, réattributions en évidence, villes sans
  mandat comptées) et API `characters/{id}/province` pour la page joueur « Ma province ». Une seule
  fonction de fusion (`OfficeHistory`).
- **L'historique survit à la suppression d'un compte** : `office_history_archive` (catégorie D),
  écrite par la **porte unique** `AccountDeletion`, par laquelle passent désormais les trois
  suppressions de compte (API, admin, profil Breeze). Test structurel contre toute suppression
  hors de la porte.
- `GameCalendar` (année du jeu côté serveur), jumeau de `gameCalendar.js`, figé par un test jumeau.

### Changed
- **Emails des mandats** : adressés au joueur, personnage nommé (objets compris), dates
  « réelle (jeu) » ; `revoked` devient « L'Office a révoqué le mandat de votre personnage… Effet
  au… ». Anglais aligné.

#### Lot 2 — API joueur

### Changed
- **Réponses d'erreur de l'API des mandats complètes et bilingues** (`App\Support\MandateApiErrors`,
  `App\Exceptions\MandateRefusal`) : `codes` et `messages` {fr, en} pour chaque champ, refus
  métier comme validation de forme ; 404 et 429 avec `code` et `messages`. Aucun code `admin.` ne
  sort par l'API. `lang/en/mandates.php` gagne la section `api` ; `lang/{fr,en}/validation.php` les
  noms de champs des mandats.
- `GET /mandates` expose `requestable` par personnage et par niveau, et les libellés FR/EN des
  titres, motifs et causes de fin ; `GET /council-offices` les libellés des titres.
- Le code de révocation `deces` devient **`retranchement`** (terme du jeu, demande de Greg), en anglais
  **« Retrenchment »**, relevé en jeu par Greg.
- 10 tests (`Feature/Mandates/MandateApiErrorsTest`), contrôles positifs compris.

#### Lot 3 — tâches planifiées

### Added
- **Tâches planifiées des mandats** (`routes/console.php`, chaque jour à 09:00 Paris ; fil
  `admin/echanges/_clos/mandats-lot3/`) : rappel bilingue au joueur 2 jours après la fin effective de son
  mandat, tant qu'il est renouvelable, et jamais à un maire dont la mairie a un successeur validé
  (`mandates:send-reminders`), récapitulatif quotidien de la file de vérification aux comptes
  `admin` tant qu'il reste des lignes en retard (`mandates:verification-digest`), purge des refus
  de plus de 3 mois sans jamais toucher une demande en attente (`mandates:purge-rejected`).
- **Battement du planificateur** (`App\Support\MandateHeartbeat`) : chaque tâche écrit son
  dernier passage réussi ; au-delà de 36 h, `/dashboard` affiche une alerte qui nomme la tâche, et
  `mandates:status` échoue. ⚠️ Prérequis en prod : la tâche cron `schedule:run` dans cPanel.
- 18 tests, contrôles positifs compris (horodatage écrit avant les envois, renouvellement validé
  non exclu, purge sur l'âge de la ligne, alerte retirée du tableau de bord).

#### Lot 1 — modèle, gestes et administration

### Added
- **Mandats de maire et de conseiller comtal, lot 1** (`admin/content/archives/brief-mandats.md`, arbitrages
  `admin/echanges/_clos/mandats-lot1/`). Un joueur demande la validation de son poste, l'administrateur
  la vérifie, et le mandat devient une autorité datée que les modules liront par
  `App\Services\MandateAuthority`.
  - Schéma : `council_offices` (10 postes, semés par une migration qui appelle le seeder
    idempotent), `mayor_mandates`, `council_mandates`, `council_office_periods` (historique des
    postes). Catégorie A, `character_id` ajouté aux colonnes surveillées par le garde-fou du cycle
    de vie.
  - API joueur : demande, renouvellement (sans poste), annulation, « Déclarer mon poste »,
    référentiel public des postes.
  - Administration : file des demandes (validation groupée réservée aux renouvellements),
    mandats en cours avec prolongation, passation et vidage des postes par province, correction
    directe d'un poste, révocation avec ou sans successeur et son annulation, corrections de dates
    et de motif, file de vérification des mandats terminés.
  - Emails de décision bilingues, français puis anglais (`lang/en/mandates.php`, limité à l'email).
  - 101 tests, dont des contrôles positifs consignés dans la PR.

## [2026-10-02] — PR #41

### Performance
- **Cache de `/api/v1/map` porté d'1 h à 7 jours** (`App\Support\MapTree`). À 1 h, tout
  visiteur arrivé après une heure de calme — le cas lent qui a ouvert l'enquête — trouvait le
  cache expiré : le gain de back #39 ne valait que pour des appels rapprochés. La semaine ne sert
  plus qu'à réparer une écriture hors Eloquent. Le cache survit au déploiement : sa clé porte
  une **empreinte** de `MapTree.php` et des trois modèles, qui change seule quand l'un d'eux
  change. Un test de forme garde ce que l'empreinte ne voit pas (colonne ajoutée par migration).
  Mesure du 02/10 à 21:47 (heure belge), TTL d'1 h : `map` à 0,56 s d'attente serveur, cache
  expiré, contre 0,21 à 0,25 s cache chaud. Gardé par `Feature/Api/MapTest` : deux tests sur
  la durée (échouent avec 1 h), la forme du tableau, la liste des fichiers empreintés et le
  changement d'empreinte — chacun vu en échec.

## [2026-10-02] — PR #40

### Fixed
- **Plus de polices Font Awesome en 404 sur le panneau admin** (`resources/sass/app.scss`). Les
  feuilles SCSS de Font Awesome déclaraient des `@font-face` vers `build/webfonts/`, que Vite ne
  copie pas : deux 404 par page en prod depuis l'installation de Breeze. Les icônes s'affichaient
  malgré tout, en SVG, par le JS de Font Awesome importé dans `app.js` : le SCSS faisait doublon.
  Il est retiré (CSS : 534 → 448 Ko), et le rendu a été vérifié en navigateur headless : 6 icônes
  en SVG, aucune requête de police. Gardé par `Unit/Enforcement/AdminIconsTest`.

## [2026-10-02] — PR #39

### Performance
- **L'arbre de `/api/v1/map` est mis en cache** (`App\Support\MapTree`, TTL 1 h). La route
  renvoyait 69 938 octets identiques à chaque appel, pour une attente serveur de 0,43 à 8,83 s
  en prod. Le cache porte les données, jamais la réponse HTTP. Il est vidé à toute écriture
  Eloquent sur un royaume, une province ou une ville (trait `FlushesMapTree`), le TTL couvrant
  les écritures hors Eloquent. JSON identique au bit près avant et après. Gardé par
  `Feature/Api/MapTest`, qui compte les requêtes SQL (0 au second appel, contrôle positif au
  premier) ; chaque test échoue quand on retire le cache, l'invalidation ou le TTL.

## [2026-10-02] — PR #38

### Changed
- **Le jeton d'accès vit 1 h au lieu de 15 min** (`AppServiceProvider`). Chaque expiration faisait
  passer le joueur par le chemin le plus lent de l'API (préflight, `me` refusé, `refresh`, `me`),
  vu à ~30 s en prod le 01/10. La révocation reste vérifiée en base à chaque requête : la
  déconnexion et la suppression de compte coupent toujours l'accès aussitôt. Amendement de l'ADR
  Passport dans `docs/DECISIONS.md`. Gardé par un test dans `Feature/Api/AuthTest`, qui échoue
  à 15 min.
## [2026-10-02] — PR #37

### Fixed
- **Un jeton Bearer refusé n'écrit plus d'erreur dans `laravel.log`** (`bootstrap/app.php`). Le
  `TokenGuard` de Passport signale tout jeton refusé, qu'il soit expiré, révoqué ou illisible.
  Chaque expiration d'un jeton de joueur laissait donc une entrée
  ERROR d'environ 90 lignes pour un 401 ordinaire. La sonde de latence en ajoutait 15 par jour.
  Seul le refus `access_denied` est tu, les autres erreurs OAuth restent signalées. Gardé par
  `Feature/Api/RejectedTokenReportingTest`, qui échoue sans le correctif.

## [2026-10-01] — PR #36

### Security
- **Redirection vers l'origine canonique de l'admin passée en 301** (`public/.htaccess`). Elle
  était en 302 depuis back #31, le temps de vérifier la règle en prod. Elle a tenu du 29/09 au
  01/10 et l'étape « origine canonique » de `deploy.yml` la contrôle à chaque déploiement.

## [2026-09-30] — PR #34

### Fixed
- **L'admin et l'API ne s'indexent plus** : `public/robots.txt` était celui de Laravel
  (`Disallow:` vide, qui autorise tout), il porte désormais `Disallow: /`.
- **`public/favicon.ico` n'est plus vide** (0 octet servi en 200) : l'écu du site, repris du
  frontend. Gardés par `tests/Unit/Enforcement/AdminRobotsTest.php`.
## [2026-09-29] — PR #35

### Fixed
- **`public/vendor/` est de nouveau déployé** (`deploy.yml`). Le motif `**/vendor/**` excluait aussi
  les ressources publiées des paquets (`public/vendor/sweetalert/`), présentes en prod par un
  dépôt manuel ancien : un serveur reconstruit aurait perdu SweetAlert sans alerte. Le motif est
  resserré sur le `vendor/` Composer à la racine ; `DeployExcludeTest` couvre les deux cas.

## [2026-09-29] — PR #33

### Changed
- **Le déploiement n'envoie plus l'outillage ni la documentation** (`deploy.yml`) : `docs/`,
  `scripts/`, sources `resources/js|sass`, `README.md`, `CHANGELOG.md`, `.env.example`,
  `.env.testing`, `phpunit.xml`, `phpstan.neon`, `package*.json`, configs Vite/Tailwind/PostCSS,
  `.editorconfig`. Hors racine web, donc de l'encombrement plutôt qu'une divulgation. Ce qui est
  déjà sur le serveur se retire à la main (le déploiement ne supprime rien).
  `tests/Unit/Enforcement/DeployExcludeTest.php` garde le sens dangereux : n'exclure jamais
  `composer.json`/`composer.lock` (vendor/ est construit sur le serveur), `artisan`, `public/`,
  les vues, la config, les routes, les traductions, les migrations.

## [2026-09-29] — PR #32

### Sécurité
- **`SESSION_SECURE_COOKIE=true` documentée dans `.env.example`.** Posée à la main sur le serveur
  le 29/09/2026 (cookie de session admin et `XSRF-TOKEN` marqués `secure`, constaté au `curl`),
  elle manquait au dépôt : une réinstallation depuis l'exemple l'aurait perdue sans alerte. À
  mettre à `false` en local sur `http://localhost`.

## [2026-09-29] — PR #31

### Sécurité
- **Une seule adresse pour l'admin et l'API** (`public/.htaccess`). Les quatre variantes
  (`http`/`https`, avec ou sans `www`) servaient toutes le panneau admin et l'API, dont la page
  de connexion admin **en clair**. Elles redirigent désormais vers `https://odc-admin.creacube.be`,
  chemin et paramètres conservés, en **302** le temps de vérifier la règle en prod (301 ensuite).
  Un `POST` en `http://` échoue volontairement plutôt que d'être rejoué en https. Vérifié à chaque
  déploiement (`deploy.yml`) et par `tests/Unit/Enforcement/HtaccessCanonicalOriginTest.php`.
  Pas de HSTS : décision séparée.

## [2026-09-29] — PR #30

### Sécurité
- **La restriction CORS est vérifiée à chaque déploiement** (`deploy.yml`). Elle dépend de
  `CORS_ALLOWED_ORIGINS` dans le `.env` du serveur, que le déploiement ne touche jamais : la prod
  a répondu `Access-Control-Allow-Origin: *` des semaines sans que rien ne le signale. La
  variable est posée depuis le 29/09/2026 (après la redirection de `www`/`http` vers l'origine
  canonique, front #73). L'étape exige l'en-tête exact pour l'origine de l'Office et refuse `*`
  comme l'écho d'une origine tierce. Contrôle positif fait contre une API ouverte.

## [2026-09-29] — PR #29

### Sécurité
- **Limitation de débit enfin appliquée.** Le limiteur `api` était déclaré dans
  `AppServiceProvider` sans jamais être branché : 65 essais de mot de passe sur `login` depuis une
  IP donnaient 65 × 401 et aucun 429 (constat du 28/09/2026). Désormais : `login` à deux couches
  (5/min par email+IP, 30/min par IP, l'email compté qu'il existe ou non, sans verrouillage de
  compte), `register` 5/min/IP, `refresh` 20/min/IP, et un plancher de 60/min sur tout `/api/*`
  (`throttleApi()`). 429 en JSON français, distinct de celui d'O2Switch. ⚠️ En prod, la couche
  O2Switch retient ce 429 : la requête reste sans réponse, et c'est le délai d'attente de 20 s du
  frontend (front #72) qui la borne. Compteurs par visiteur vérifiés en prod le 29/09 (téléphone
  servi pendant que le PC était bloqué) : pas de `trustProxies` nécessaire.
- **`login` ne trahit plus l'existence d'un compte par son délai** : un email inconnu paie
  désormais le même `Hash::check` qu'un email connu (hash factice mis en cache).
- `tests/Feature/Api/RateLimitTest.php` (11 tests, dont 10 échouent sans le correctif ; un `X-Forwarded-For` forgé ne donne pas de compteur neuf).

## [2026-09-28] — PR #28

### Modifié
- **Préflights CORS mis en cache** : `config/cors.php` passe `max_age` de `0` à `86400`. À 0,
  chaque appel d'API du front payait un OPTIONS de plus, ~400 ms par aller-retour sur le
  mutualisé (mesure prod du 28/09/2026). Chromium/Edge plafonnent à 2 h, Firefox honore 24 h.
  Garde-fou `tests/Feature/Api/CorsTest.php`.

## [2026-09-20] — PR #26

### Ajouté
- **Chiffrement des données de module, avec une clé dédiée `MODULE_DATA_KEY`** — cast
  `App\Casts\EncryptedModuleData` bâti sur `Illuminate\Encryption\Encrypter`, alimenté par sa
  propre clé et **jamais par `APP_KEY`** : `php artisan key:generate` fait tourner `APP_KEY` en
  routine, ce qui ne coûte qu'une reconnexion, alors que la même rotation sur des données de
  module les rendrait définitivement illisibles. Config `config/module_data.php`, avec un
  équivalent d'`APP_PREVIOUS_KEYS` (`MODULE_DATA_PREVIOUS_KEYS`) : les clés antérieures sont
  essayées au déchiffrement, jamais au chiffrement, ce qui transforme une rotation accidentelle
  en incident réparable plutôt qu'en perte définitive.
- **`key:generate` désactivée en production** (`AppServiceProvider`) — ceinture-bretelles
  assumée : `--force` contournait la protection native de `ConfirmableTrait`. La vraie défense
  reste la clé dédiée ci-dessus, parce qu'elle supprime la conséquence au lieu de bloquer
  l'action.
- 7 tests Pest (`Feature/ModuleDataEncryptionTest`) : payload relu identique, clair absent de la
  base, axes laissés filtrables en SQL, déchiffrement d'une donnée écrite avec une clé
  antérieure, écriture toujours sur la clé courante, refus de démarrer sans `MODULE_DATA_KEY`,
  équivalence clé brute / `base64:`.

### Notes
- Aucune table de module n'existe encore : le mécanisme se livre et se teste seul. C'est
  délibéré — chiffrer après coup imposerait une migration de données sur des lignes de prod.
- **Le patron impose de chiffrer le contenu, jamais les axes** (`city_id`, `province_id`,
  `character_id`, `reported_at` restent en clair) : une colonne chiffrée n'est ni indexable, ni
  triable, ni filtrable, l'IV aléatoire faisant échouer jusqu'à l'égalité.
- ⚠️ **`MODULE_DATA_KEY` doit être reportée à la main sur le `.env` de prod** (rien ne le fait
  automatiquement) et **sauvegardée ailleurs que la base** : si le dump SQL et le `.env` voyagent
  ensemble, le chiffrement n'a rien acheté.
- Décision et raisonnement complets : `admin/strategies/donnees-utilisateur.md` §5.

## [2026-09-20] — PR #22

### Fixed
- **`password_reset_tokens` survivait à la suppression d'un compte** : la table est clé par
  `email`, sans FK vers `users`, donc ni la cascade base de données ni `destroyAccount()` ne la
  touchaient. Une adresse email persistait après un effacement art. 17, contre ce que promet
  `/legal/privacy` §5. Écart constaté par la vérification en prod du 19/09/2026, pas par un test.

### Changed
- `oauth_auth_codes` et `oauth_device_codes` sont désormais nettoyées elles aussi dans la
  transaction. Le projet n'utilise ni le code d'autorisation ni le device flow, mais
  `php artisan route:list` montre que Passport expose leurs routes par défaut et que leur
  `user_id` n'est qu'une colonne indexée : rien ne garantissait que ces tables restent vides.
- `model_has_permissions` : vérifiée, aucune ligne à ajouter — mais pas pour la raison supposée.
  Le hook `deleting` de `bootHasRoles` ne détache que les rôles ; ce qui couvre la table est
  `bootHasPermissions`, un second trait que `HasRoles` utilise en interne. Un test fige le
  comportement plutôt que de faire confiance à la dépendance.

## [2026-09-19] — PR #23

### Added
- Garde-fou structurel `tests/Feature/Enforcement/UserDataLifecycleTest.php` : toute table portant
  `user_id`, `email` ou `model_id` (pivots polymorphes de Spatie) doit figurer dans une liste
  déclarée avec sa catégorie de cycle de vie A/B/C/D, sinon la suite échoue. Il attrape **l'oubli**
  d'une future table — l'angle mort qui a laissé passer `password_reset_tokens` le 19/09 — là où un
  test comportemental ne couvre que les tables auxquelles l'auteur a pensé. Le message d'échec
  renvoie vers `admin/strategies/donnees-utilisateur.md` et rappelle les trois questions qui mènent
  à la catégorie.
- ADR « Toute donnée rattachée à un compte porte une catégorie de cycle de vie » dans
  `docs/DECISIONS.md`.

## [2026-09-13] — PR #21

### Added
- `DELETE /api/v1/auth/account` — suppression self-service du compte (art. 17 RGPD, promesse
  écrite en §7 de la politique de confidentialité). Le mot de passe courant est exigé en plus du
  jeton : une action irréversible ne doit pas reposer sur une session laissée ouverte. Réponses
  `204 No Content` en cas de succès, `403` sur mot de passe incorrect, `422` si le mot de passe
  est absent.
- La suppression porte **toujours** sur le compte du porteur du jeton : aucun identifiant n'est
  accepté, ni en corps de requête ni dans l'URL. Un test le vérifie explicitement.
- Effacement complet et immédiat, dans une transaction : personnages en cascade (FK), jetons
  d'accès Passport et refresh tokens associés supprimés — les tables OAuth n'ayant pas de
  contrainte vers `users`, ils survivraient sans ce nettoyage explicite. Trace d'audit
  non réidentifiante en log (`Account deleted (id=X)`).

## [2026-08-10] — PR #16

### Changed
- Case « Se souvenir de moi » du formulaire de connexion admin renommée « Rester connecté »
  (cohérence de vocabulaire avec la case équivalente côté frontend, PR #26 frontend). Nouvelle clé
  de traduction `Stay logged in` (`lang/fr.json`) à la place de `Remember me` — le mécanisme reste
  le remember-me Laravel standard (guard `web`, `remember_token`), inchangé.

## [2026-08-10] — PR #17 (mergée avant #16)

### Fixed
- `php artisan db:seed` plantait en production (`Call to undefined function
  Database\Factories\fake()`) : `UserSeeder`/`CharacterFactory` appellent `fake()` même pour les
  comptes déterministes (admin, Artifice, Buldo), car `Factory::definition()` s'exécute
  intégralement avant la fusion des attributs passés à `create()`. `fakerphp/faker` déplacé de
  `require-dev` vers `require` (recommandation standard Laravel dès qu'un seeder utilise des
  factories hors dev/test) — découvert et corrigé pendant le déploiement de la migration Passport
  (PR #15), qui a été la première occasion de lancer `db:seed` en prod avec `composer install
  --no-dev`.

## [2026-08-10] — PR #15

### Changed
- Migration de l'authentification API Sanctum → Passport (OAuth2) : `login()` émet désormais un
  couple access token (15 min) + refresh token (30 jours si « Rester connecté », 12h sinon),
  nouvel endpoint `POST /auth/refresh`. Voir `docs/DECISIONS.md` pour l'ADR complet.

### Removed
- Migration `personal_access_tokens` (table Sanctum, orpheline depuis le retrait du package).

## [2026-08-09] — PR #14

### Added
- `scripts/docs-sync-check.sh` en CI : échoue si le décompte de tests diverge entre fichiers, ou
  si `docs/ARCHITECTURE.md` accuse plus de 30 jours de retard sur le dernier commit touchant
  `app/`/`routes/`/`database/`/`config/`.

## [2026-08-09] — PR #13

### Changed
- Sources uniques : chiffre de tests obsolète retiré de `ARCHITECTURE.md` (README fait foi),
  structure détaillée retirée du README au profit d'un renvoi vers `ARCHITECTURE.md`.

## [2026-08-09] — PR #12

### Changed
- Branche principale renommée `master` → `main` côté GitHub ; `deploy.yml` et références mises à
  jour en conséquence (les entrées déjà datées de ce CHANGELOG gardent `master`, exact au moment
  des faits).

## [2026-08-09] — PR #11

### Added
- `docs/TESTS.md` : temps de référence mesurés par groupe de tests Pest.

## [2026-08-09] — PR #10

### Added
- `tests/Unit/Enforcement/CookieUsageTest.php` : échoue si `Cookie::`/`setcookie(` apparaît dans
  `app/`, ou si `Session::`/`session(` apparaît hors des contrôleurs Auth/Profile Breeze (guard
  `web`, session-based par nature) — équivalent backend du garde-fou frontend (PR frontend #21).

## [2026-08-09] — PR #9

### Changed
- `config/cors.php` lit désormais `CORS_ALLOWED_ORIGINS` (env, liste séparée par virgules) au
  lieu d'un `allowed_origins` hardcodé à `['*']`.

## [2026-08-08] — PR #8

### Added
- Scripts Composer par domaine (`test:api`, `test:auth`, `test:web`, `test:unit`, `test:filter`,
  `test:parallel`), `docs/TESTS.md` (miroir du frontend).

### Removed
- `tests/Unit/ExampleTest.php` (reste de template).

## [2026-08-08] — PR #7

### Added
- `CHANGELOG.md` (ce fichier) et `docs/DECISIONS.md` (ADR pour les choix structurants).

## [2026-08-08] — PR #6

### Changed
- Le déploiement (`deploy.yml`) attend désormais la réussite de `tests.yml` (appelé en
  `workflow_call`) avant de partir en prod — jusque-là les deux workflows tournaient en parallèle
  sans dépendance.

## [2026-08-06] — PR #5

### Added
- `AuthController::userPayload()` expose `is_admin` (`$user->hasRole('admin')`) — jusque-là aucune
  information de rôle n'était accessible depuis l'API, seulement côté Blade.
- Notification Discord sur `#coulisses-admin` (succès et échec) à chaque déploiement.

## [2026-08-05] — PR #4

### Fixed
- Signature des emails de vérification (`VerifyApiEmail`) : virgule manquante dans `lang/fr.json`
  empêchait la traduction Laravel par défaut, l'email restait partiellement en anglais.
- Traduction du nom du royaume dans `table-character.blade.php` (dashboard admin), oubliée lors de
  précédentes traductions.

### Changed
- `UserSeeder` ne génère plus 25 faux comptes/personnages par factory — ne crée que le compte
  admin réel et les personnages réels de Greg. Redevenu sûr à relancer tel quel en prod.

## [2026-08-04] — Merge `feat/account-verification`

### Added
- Flux d'inscription API en 3 étapes : `POST /api/v1/auth/register` (email + mot de passe
  uniquement) → email de vérification signé (`VerifyApiEmail`) → `GET
  /api/v1/auth/verify-email/{id}/{hash}` (connexion automatique, redirection frontend).
- `POST/GET /api/v1/characters` — un compte peut désormais créer et lister plusieurs personnages
  (avant : un personnage était créé directement à l'inscription).
- `GET /api/v1/map` — arbre royaumes → provinces → villes, public, pour le sélecteur de ville.
- Résidence des personnages : modification de ville via `PATCH /api/v1/characters/{id}`, repasse
  le personnage en attente de validation (`pending_residence_change`).
- `/users` (dashboard) liste désormais **tous** les comptes (avant : uniquement ceux sans
  personnage), avec recherche par email ou pseudo.

### Changed
- `login()` bloque désormais sur l'**email non vérifié** (403) — remplace l'ancien blocage par
  personnage non validé introduit en PR #3, devenu inadapté dès qu'un compte peut avoir plusieurs
  personnages.
- Un compte peut avoir plusieurs `Character` (`User::hasMany`) — la relation existait déjà en
  base, seul le code supposait jusque-là un seul personnage par compte.

### Removed
- Pas de migration des comptes inscrits avant ce changement — décision explicite : on repart à 0.

## [2026-08-03] — PR #3

### Added
- Connexion bloquée tant que le personnage n'est pas validé par un admin (403).

> ⚠️ Remplacé le lendemain (voir entrée du 2026-08-04) par un blocage sur l'email non vérifié —
> n'a plus de sens dès qu'un compte peut avoir plusieurs personnages.

## [2026-08-03] — PR #2

### Added
- Validation manuelle des personnages depuis le dashboard admin (`characters.validate`,
  `is_validated`).
- Rôle Spatie `admin` + middleware `role:admin` sur `dashboard`/`users`/`users.destroy`/
  `characters.validate` — avant, ces routes n'étaient protégées que par `auth+verified`,
  accessibles à n'importe quel compte inscrit sur le backend Blade.

## [2026-06-28] — Merge `feat/api-rest-auth`

### Added
- API REST `/api/v1` : `register`, `login` (par pseudo à l'origine), `logout`, `me` — Laravel
  Sanctum (tokens bearer, pas Passport malgré une ancienne commande `passport:install` restée
  dans certains scripts).

## [2026-06-27] — PR #1

### Changed
- Montée en Laravel 12 (PHP 8.2).
- Migration du système de rôles/permissions Laratrust → Spatie Permission.
- Ajout de la configuration Docker (dev local).
