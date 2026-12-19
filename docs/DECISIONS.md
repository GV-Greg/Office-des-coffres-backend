# Décisions structurantes — Office des Coffres (backend)

ADR minimalistes : titre, contexte, décision, conséquences. Une entrée par décision non triviale
qui aurait pu raisonnablement être prise autrement. But : que la raison derrière un choix
survive au contributeur qui l'a fait, sans avoir à fouiller `roadmap.md` ou l'historique git.

## Envoi par l'action du frontend, appelée par son commit (01/12/2026)

**Contexte** — Le déploiement et la maintenance n'avaient aucune vérification du serveur (certificat jamais
contrôlé) et passaient par une action tierce. Le frontend a une action d'envoi vérifiée (`DECISIONS.md` du
frontend, même titre de date) ; une copie dans chaque dépôt aurait dû rester identique.

**Décision** — Le backend **appelle l'action du frontend par son commit complet** (`.github/actions/deploy-site`).
Le certificat est vérifié et sa clé épinglée **avant** de fermer l'Office ; `maintenance.sh` n'accepte plus de se
connecter sans cette clé. Un seul code d'envoi, des essais réalisés sur les deux dépôts.
_06/12/2026 : `--insecure` est retiré de `maintenance.sh` ; `curl` vérifie chaîne et nom (voir `ARCHITECTURE.md`, « Envoi du site »)._

**Corrigé au passage** — `maintenance.sh` lisait un échec de `curl` comme « open », y compris dans `up` : une
lecture ratée après un déploiement pouvait laisser l'Office fermé sans signal. L'état inconnu arrête désormais le
script (test Pest avec un faux `curl`). Même file d'attente (`queue: max`, jamais d'annulation) pour le déploiement
et la maintenance, délais sur les travaux, nouvel essai des redirections pour les seules erreurs réseau.

**Conséquences** — Le backend peut avoir une version de **retard** sur l'action : Dependabot est ignoré (il
proposerait la tête de `main` à presque chaque fusion du frontend), le réépinglage est manuel (README) et le job
`retard` avertit sur Discord, sans bloquer. **Renommer le dépôt du frontend casserait ce déploiement** (GitHub ne
redirige pas les actions) ; le passer en privé demande d'ouvrir l'accès à ses actions. Le secret `FTP_CERT_NAME`
(nom de la machine d'hébergement, pas l'adresse de connexion) est à tenir à jour dans les deux dépôts ; c'est un
secret, pour qu'il n'apparaisse pas dans les journaux publics.

## Aucune commande destructrice de base en production (29/11/2026)

**Contexte** — La procédure Passport du README, section « Production », finissait par
`migrate:fresh --seed`, qui efface toutes les tables ; seule la demande de confirmation de Laravel
protégeait la base, et `--force` passe outre.

**Décision** — `DB::prohibitDestructiveCommands` en production, et une procédure qui remplace les clés
dans `.env` puis ne rejoue que le seeder du client OAuth.

**Conséquences** — `migrate:rollback` est refusé aussi : un retour en arrière se fait par une nouvelle
migration (ou par la restauration d'une sauvegarde).

## Construire sans secret, envoyer sans paquet (29/11/2026)

**Contexte** — Un seul job installait les paquets npm, construisait puis envoyait. Un paquet compromis
y aurait pu altérer les étapes suivantes et lire les identifiants de production.

**Décision** — Deux jobs. `build` ne reçoit aucun secret ; `deploy` reçoit le seul dossier construit,
en archive, extrait hors de portée du reste du dépôt et contrôlé avant tout envoi.

**Conséquences** — Les identifiants ne côtoient plus le code des paquets. Le contenu construit reste,
lui, à la merci d'un paquet compromis. Un envoi demande un transfert de plus entre les deux jobs.

## Déploiement chiffré : FTPS avec le compte limité, SFTP écarté (29/11/2026)

**Contexte** — Les deux déploiements et la maintenance envoyaient le mot de passe FTP de production en
clair. L'hébergeur recommande le SFTP et juge le FTPS acceptable. Le SFTP n'y est ouvert qu'au compte
principal, depuis des adresses autorisées : les machines GitHub changent d'adresse, il aurait fallu
leur confier un jeton cPanel, sans limitation possible de ses droits, et une clé SSH du compte.

**Décision** — FTPS avec le compte FTP limité au dossier du site, en deux temps.
1. Chiffrer sans vérifier le certificat (`security: loose`, `curl --ssl-reqd --insecure`) : le
   certificat ne porte pas le nom de serveur utilisé, et l'action ne sait pas épingler une clé.
2. Plus tard, remplacer l'action par un script `curl` qui n'accepte qu'une clé épinglée.

**Conséquences**
- Le mot de passe et les fichiers ne circulent plus en clair. Quelqu'un capable de **se faire passer**
  pour le serveur pourrait encore les obtenir jusqu'au temps 2.
- Une fuite des secrets GitHub n'ouvre que le dossier du site, ni les emails, ni les bases, ni les
  autres sites ; du code PHP déposé s'exécuterait toutefois sous le compte.
- La voie de fuite la plus réaliste étant une action tierce compromise, toutes les actions sont
  désignées par leur commit et le jeton des workflows est en lecture seule. Leurs mises à jour sont
  donc volontaires : Dependabot les propose chaque mois en une PR groupée, relue à la main, sauf
  l'action d'envoi, gardée dans sa version essayée (`.github/dependabot.yml`).

**Suite (01/12/2026)** — Le temps 2 est réalisé : voir l'entrée « Envoi par l'action du frontend » plus haut.

## Export de données (art. 20 RGPD) : format JSON, sans mot de passe ni identifiants internes

**Contexte** — Le droit à la portabilité (RGPD art. 20) exige un format structuré et lisible par
machine. Plusieurs choix de contenu auraient été légitimes.

**Décisions**
- **Pas de mot de passe** : le jeton d'accès suffit à vérifier l'identité, et un fichier
  téléchargé peut fuiter — un hash ne serait ni utile ni sécurisé dans l'export.
- **Pas d'identifiants internes** (`id`, `user_id`, `city_id`…) : ils n'ont aucun sens hors du
  site ; la résidence et le lieu des mandats sont exportés en noms lisibles.
- **Pas de jetons OAuth ni de note admin** : secrets techniques ou donnée interne, non portables.
- **Format versionné** (`version: 1`) : incrémenté uniquement si la structure change (renommage,
  déplacement). Ajouter une section pour un nouveau module ne change pas la version.
- **Pas de mot de passe redemandé** : l'export ne détruit rien. Le limiteur `throttle:6,1` suffit
  à éviter l'aspiration en masse.

**Conséquences** — Tout nouveau module qui stocke des données liées à un compte doit déclarer
une section dans `AccountExport` (ou la raison de l'exclusion dans `AccountExportCoverageTest`).
Le test de couverture passe au rouge sur toute table liée à un compte non déclarée.

## Sanctum plutôt que Passport pour l'authentification API

**Contexte** — Laravel propose deux solutions officielles pour l'auth API : Sanctum (tokens
simples, sessions SPA) et Passport (OAuth2 complet). Passport a été évoqué au tout début du
projet (une commande `passport:install` traînait encore dans d'anciens scripts).

**Décision** — Sanctum. Le frontend est un client de confiance (même éditeur), pas un
consommateur tiers : pas besoin du protocole OAuth2 complet, ses scopes, ni la complexité de
gestion de clients qui va avec.

**Conséquences** — Auth simple par token bearer (`personal_access_tokens`). Si un jour un client
tiers doit consommer l'API (partenaire externe, appli mobile indépendante), Passport ou un
OAuth2 dédié redeviendra pertinent — pas un blocage architectural, juste hors scope actuel.

## Deux flux de vérification d'email indépendants (Blade admin vs API joueurs)

**Contexte** — Le projet sert deux publics distincts : Greg en admin via le panneau Blade
(session `web`), et les joueurs via l'API Vue (token Sanctum). Les comptes admin n'ont pas de
`Character`.

**Décision** — Ne pas réutiliser le flux Breeze standard (`verification.verify`, Blade) pour les
joueurs. Créer un second flux API dédié (`verification.verify.api`, `VerifyApiEmail`) avec son
propre lien signé, sa propre redirection (`FRONTEND_URL`), son propre texte 100% français.

**Conséquences** — Deux notifications à maintenir en parallèle, mais aucun couplage entre le
scaffolding Breeze (non modifié, stable) et la logique métier joueurs (évolutive). Un changement
du flux joueurs ne risque jamais de casser l'auth admin, et inversement.

## Connexion par email plutôt que par pseudo

**Contexte** — Le flux initial (Phase 1) authentifiait par pseudo, hérité du fait qu'un compte
n'avait qu'un seul personnage à l'origine.

**Décision** — Basculer sur l'email dès qu'un compte peut avoir plusieurs personnages (04/08/2026)
— un pseudo n'identifie plus un compte de façon unique, seul l'email le fait.

**Conséquences** — `login()` et l'écran `LoginView.vue` changent de champ. Le blocage associé
change de nature au même moment (voir entrée suivante).

## Login bloqué sur l'email non vérifié, plus sur le personnage non validé

**Contexte** — Avant la refonte multi-personnages (PR #3, 03/08/2026), la connexion était bloquée
tant qu'un admin n'avait pas validé le personnage unique du compte — logique quand un compte = un
personnage.

**Décision** — Dès qu'un compte peut avoir plusieurs personnages, ce blocage n'a plus de sens
(lequel des personnages ferait foi ?). Remplacé par un blocage sur l'email non vérifié — la
validation par personnage continue d'exister (`characters.validate`, dashboard admin) mais ne
bloque plus l'accès au compte, seulement les fonctionnalités liées à ce personnage précis.

**Conséquences** — Un compte peut se connecter avec 0 personnage validé. Les modules qui
nécessitent un personnage validé doivent vérifier ce statut eux-mêmes, pas compter sur le login
pour l'avoir déjà filtré.

## Pas de migration des comptes pré-existants à la refonte inscription

**Contexte** — La refonte du 04/08/2026 (email vérifié, comptes multi-personnages) change en
profondeur le schéma logique des comptes joueurs.

**Décision explicite de Greg** — Repartir à 0. Aucun code de compatibilité ascendante pour les
comptes créés avant cette date.

**Conséquences** — Les comptes joueurs antérieurs au 04/08/2026 (peu nombreux, projet en phase de
reprise) sont perdus. Choix délibéré pour ne pas alourdir le code d'un chemin de migration à
usage unique.

## Passport plutôt que Sanctum pour l'authentification API (bascule du 09/08/2026)

**Contexte** — La décision Sanctum ci-dessus tenait tant que l'auth se limitait à un token bearer
sans notion de renouvellement. L'implémentation de « Rester connecté » (item #13 de
`admin/strategies/cookies.md`) impose un couple access token court (15 min) + refresh token long
(30 jours si coché, 12h sinon), avec rotation à chaque refresh — logique de sécurité non triviale
(détection de réutilisation d'un refresh token volé, expiration glissante) que Sanctum ne fournit
pas nativement.

**Décision** — Migrer vers Laravel Passport (OAuth2), en n'utilisant que le strict nécessaire :
grant `password` (émission access+refresh depuis email/mot de passe, appelé en interne par
`AuthController::login()`, jamais exposé tel quel au frontend) et `refresh_token`. Pas de flux
`authorization_code`, pas d'écran d'autorisation, pas de notion de client tiers — le frontend reste
un client de confiance comme au moment de la décision Sanctum initiale, seul le mécanisme de
renouvellement change. Inverse donc la décision précédente sans en contredire le motif : le besoin
d'un protocole OAuth2 complet reste hors scope, seule la brique refresh-token-avec-rotation d'un
serveur OAuth2 standard et audité (`league/oauth2-server`, sur lequel Passport s'appuie) était
recherchée, plutôt que réinventer cette logique côté maison sur Sanctum.

**Conséquences** — `AuthController::login()` route la connexion à travers le grant `password` via
un dispatch HTTP interne vers `/oauth/token` (`Request::create()` + `app()->handle()`, pas un vrai
appel réseau sortant — évite la dépendance à `config('app.url')` et fonctionne identiquement en
test/dev/prod). Un unique client OAuth (`PassportClientSeeder`, ID/secret fixés via `.env` pour
survivre à un `migrate:fresh`) cumule les grant types `password`/`refresh_token`/`personal_access`
— ce dernier réutilisé par le lien de vérification d'email (`AuthController::verifyEmail()`), qui
émet un jeton simple sans refresh (pas de mot de passe disponible à cette étape). Les clés de
chiffrement Passport (`PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY`) sont stockées en variables
d'environnement (contenu PEM, `\n` échappés) plutôt qu'en fichiers `storage/oauth-*.key` : évite un
problème de permissions Unix sur les montages Windows (WSL/DrvFs) en dev, et simplifie le
déploiement FTP (rien à déposer manuellement en plus de `.env`).

**Amendement du 02/10/2026 — access token porté de 15 min à 1 h.** Chaque expiration faisait
passer le joueur par le chemin le plus lent de l'API : préflight, `me` refusé, `refresh`, puis
`me` à nouveau. C'est ce chemin qu'on a vu prendre ~30 s en prod le 01/10. Avec 1 h, une session
de jeu courte ne renouvelle plus du tout ; un retour après une pause repasse toujours par le
renouvellement. Les 15 min apportaient peu de sécurité :
- la révocation est vérifiée en base à chaque requête (`isAccessTokenRevoked`) : déconnexion et
  suppression de compte coupent l'accès aussitôt, quelle que soit la durée ;
- le jeton d'accès et le refresh token sont rangés au même endroit côté navigateur, donc un vol de
  l'un emporte l'autre.

Ce qui change vraiment : un jeton d'accès volé meurt au prochain renouvellement de la victime
(`RefreshTokenGrant` révoque l'ancien), au plus 1 h au lieu de 15 min. Sans « Rester connecté »,
la session peut durer jusqu'à ~13 h au lieu de 12 h, le dernier jeton d'accès survivant au refresh
token. 4 h étaient envisagées, 1 h a été retenue par Greg comme compromis. Ce n'est pas la cause de
la lenteur, qui se cherche du côté de MySQL (`admin/content/archives/brief-sonde-latence.md`).

## Reset complet de la base prod plutôt que migration corrective (incident du 05/08/2026)

**Contexte** — Premier test réel d'inscription en prod : la base de production s'est révélée
être celle du projet original de 2021, jamais recréée, avec un décalage de schéma majeur
(`users.username` legacy, tables Passport OAuth mortes) et 7 tables `anim_*` contenant de vraies
données communautaires 2022-2024, jamais reprises par le code actuel.

**Décision prise avec Greg** — `migrate:fresh` + reseed plutôt qu'une migration corrective qui
aurait dû composer avec un schéma hybride imprévisible. Dump de sauvegarde gardé en local par Greg
avant le reset.

**Conséquences** — Perte définitive assumée des 8 comptes legacy et des données `anim_*` côté
prod (dump froid conservé, potentiellement réutile pour le futur module Animation). Base repartie
propre depuis les migrations actuelles, sans dette de schéma cachée.

## Toute donnée rattachée à un compte porte une catégorie de cycle de vie (19/09/2026)

**Contexte** — La vérification en prod de `DELETE /api/v1/auth/account` a été concluante sur tout
ce qui avait été prévu, et a laissé passer `password_reset_tokens` : la table est clé par `email`,
sans FK vers `users`, et une adresse email survivait donc à un effacement art. 17 — contre ce que
promet `/legal/privacy` §5. Ce n'était pas une erreur dans `destroyAccount()` : la table n'avait
simplement jamais été regardée. Le code de suppression avait été écrit à partir des données qu'on
avait en tête, pas de l'inventaire des tables rattachées à un compte. Tant que le schéma se
limitait à `users` + `characters`, la question ne se posait pas ; Douane, Registre des mines,
Animation et Compagnie sont tous des modules où un compte produit de la donnée.

**Décision** — Toute table portant un lien vers un compte appartient à **exactement une**
catégorie, décidée **à la création de la table**, pas le jour où quelqu'un demande son effacement :
**A** cascade (le défaut), **B** nettoyage explicite dans `destroyAccount()` ou par un hook de
paquet, **C** anonymisation (`user_id` à `NULL`, contenu conservé), **D** conservation justifiée et
non réidentifiante. La règle complète, les trois questions qui mènent à la catégorie et
l'inventaire à jour vivent dans `admin/strategies/donnees-utilisateur.md`.

La première formulation envisagée était « tout cascader pour les futurs modules privés ». Écartée :
sur un module où un compte produit de la donnée que d'autres consultent, cascader détruit de la
donnée communautaire à chaque suppression, et ne pas cascader viole l'art. 17. La catégorie C est
la sortie de ce conflit — la personne disparaît, la contribution reste.

**Conséquences** — Une décision de plus à chaque migration créant une table liée à un compte,
contre une donnée personnelle orpheline découverte après coup. La règle est tenue par un test
structurel (`tests/Feature/Enforcement/UserDataLifecycleTest.php`) qui échoue sur toute table non
déclarée, parce qu'une convention écrite ne survit pas à trois modules. Ce test vérifie la
*déclaration*, pas que l'effacement *fonctionne* : l'introspection des FK diffère entre SQLite (CI)
et MariaDB (prod), et une table MyISAM ignorerait ses contraintes sans rien signaler — seule une
vérification en prod attrape ça, et elle reste nécessaire après tout changement de
`destroyAccount()`.

## Les données de module sont chiffrées avec une clé dédiée, jamais `APP_KEY` (20/09/2026)

**Contexte** — Greg est à la fois éditeur de l'Office et joueur de Renaissance Kingdoms. Les
modules à venir (Douane, Registre des mines) porteront des données qui donnent un avantage de jeu :
quantités, prix, stocks. L'objectif n'est **pas** une impossibilité technique d'accès — elle
n'existe pas, qui détient l'hébergement, la base et le code peut lire ce que l'application
affiche. L'objectif est qu'un `SELECT *` en phpMyAdmin ne rende rien d'exploitable, et que lire
suppose d'écrire délibérément un script qui amorce Laravel. C'est de la friction, assumée comme
telle.

Le réflexe aurait été d'utiliser le cast `encrypted` de Laravel, qui s'appuie sur `APP_KEY`.

**Décision** — Une clé dédiée `MODULE_DATA_KEY` et un cast maison (`App\Casts\EncryptedModuleData`)
bâti sur `Illuminate\Encryption\Encrypter`, plus un équivalent d'`APP_PREVIOUS_KEYS`
(`MODULE_DATA_PREVIOUS_KEYS`). Décidé **avant** la première migration de module, alors qu'aucune
table concernée n'existe.

La raison tient au coût asymétrique d'une rotation de clé : `php artisan key:generate` est une
commande de routine, et faire tourner `APP_KEY` ne casse que des choses récupérables — sessions,
cookies, jetons de réinitialisation, tous réparés par une reconnexion. La même rotation sur des
données de module les rendrait **définitivement illisibles**. Une clé dont la perte est
irréversible ne doit pas être celle qu'un framework fait tourner en routine.

Corollaire du patron : **on chiffre le contenu, jamais les axes.** `city_id`, `province_id`,
`character_id` et `reported_at` restent en clair, parce qu'une colonne chiffrée n'est ni
indexable, ni triable, ni filtrable en SQL — l'IV aléatoire fait qu'une même valeur produit un
chiffré différent à chaque écriture, si bien que même l'égalité échoue. Filtrage par lieu et date
en SQL, déchiffrement puis agrégation en PHP.

**Conséquences** — Une variable d'environnement de plus, à reporter à la main sur le `.env` de
prod et à **sauvegarder ailleurs que la base** : si le dump SQL et le `.env` voyagent ensemble, le
chiffrement n'a rien acheté, même contre un vol de dump. Une sauvegarde jamais restaurée n'étant
pas une sauvegarde, la restauration doit être testée une fois.

`key:generate` est par ailleurs désactivée en production, mais c'est une ceinture-bretelles, pas
la défense : bloquer une action se contourne (`--force`, un accès direct au `.env`, un futur qui a
oublié pourquoi), tandis que supprimer la conséquence ne se contourne pas. Ordre d'importance :
la clé dédiée et le filet de clés antérieures d'abord, le blocage ensuite.

Enfin, l'agrégation en PHP plutôt qu'en SQL est négligeable à l'échelle de cette communauté
(quelques milliers de lignes) et deviendrait rédhibitoire sur un volume réel — limite à rappeler
si un module prend de l'ampleur.

Raisonnement complet : `admin/strategies/donnees-utilisateur.md` §5.

## Mandats : une seule fin effective, et un historique des postes dès le lot 1 (03/10/2026)

**Contexte** — Le brief `admin/content/archives/brief-mandats.md` prévoyait un `ended_at` à côté de
`holds_until`, un `council_office_id` sur le mandat et aucun historique des postes. Vingt-neuf
questions, arbitrées par Greg et Cowork dans `admin/echanges/_clos/mandats-lot1/`, ont montré trois
défauts : deux dates de fin effective imposaient un `min()` à chaque lecture (le premier lecteur
qui l'oublie lit un mandat révoqué comme actif) ; un poste change jusqu'à deux fois par jour et
**tous** les postes sont vidés à chaque élection de dirigeant, si bien qu'un poste stocké sur le
mandat perdait l'historique au premier événement ; et l'expiration, jamais stockée, laissait
« ouverte » pour toujours toute période qui ne serait fermée que par un geste.

**Décision** —
- `holds_until` porte **toute** fin effective, et `holds_until_set_by` dit qui l'a fixée (nominal,
  prolongation, passation, révocation). Une seule méthode écrit les deux, plus la fin de la
  période de poste en cours (`MandateWorkflow::setHoldsUntil`).
- `council_office_periods` est l'historique des postes ; le poste détenu est la période en
  vigueur. Une période naît **fermée** à la fin du mandat, avec `end_reason = fin_du_mandat`, et
  n'est jamais rouverte ni réécrite.
- `MandateAuthority` ne répond que « maintenant » : un paramètre de date sur le passé arrivera avec
  un besoin réel.

**Conséquences** — La lecture n'a plus aucune condition à oublier ; la complexité est concentrée
dans un service, à l'écriture, où elle est testée (contrôles positifs consignés au tour 18 du fil
et dans la PR). L'exclusivité d'un poste dans une province ne s'exprime pas en MySQL (pas d'index
partiel) : le test `officeOverlaps()` est le seul garde-fou. Les gestes qui recalculent une date
(annulation de révocation, correction de `started_at`) refusent plutôt que d'écraser un fait
constaté par un autre geste (Q23 à Q28).

## Registre des mines : prix par période, gérés à part (14-15/10/2026)

**Contexte** — Les prix et le taux horaire étaient embarqués dans chaque relevé, à la saisie : un prix faux
faussait tous les bilans qui en dépendent, sans correction possible (brief `admin/content/archives/brief-prix-registre.md`).

**Décision** (Greg) —
- **Approche 1** : une table `province_mine_prices` gérée à part, `effective_from` seul (pas de `effective_to`),
  les bilans se recalculent **jour par jour** avec le jeu en vigueur ce jour-là ; les 5 ressources et le taux.
- **Trois postes égaux** écrivent (commissaire au commerce, commissaire aux mines, bailli), le dirigeant lit.
- Un prix se corrige tant que son auteur tient, ou a tenu depuis moins de 7 jours, le poste qui couvre sa date
  d'effet ; **mandats révoqués exclus** ; pas de suppression.
- Notification : **résumé quotidien par email à 15:00**, seulement s'il y a eu des changements (pas un email par
  modification, pas de notification interne : aucun système n'existe).
- Le joueur ne saisit plus les prix au collage d'un relevé : le Registre y fige ceux de la table.

**Écarts avec le brief** — l'auteur est un **personnage** (`*_character_id`), pas un compte : il n'y a pas de pseudo
côté `users`, et c'est le schéma de `mine_reports` ; `created_by` du brief n'était pas nullable alors que
`nullOnDelete` l'exige ; le commissaire au commerce lit les prix (le brief renvoyait à `canReadMines`, qu'il
n'a pas) ; création refusée pour une date future ou hors de la période de l'auteur ; la date d'un jeu peut être
corrigée (mêmes règles qu'une création). **Limite levée le 16/10/2026** : un poste ne couvrait une date qu'à partir de sa
**validation** dans l'Office (`council_office_periods.started_at`) — le commissaire aux mines de Franche-Comté, en fonction le
29/09 et validé le 08/10, ne pouvait pas dater un prix du 29/09. La règle regarde désormais la **fenêtre du mandat** (entrée en
fonction → fin effective) d'un mandat qui a connu l'un des trois postes ; le verrou de 7 jours et l'exclusion des mandats
révoqués sont inchangés. Contrepartie assumée : un conseiller qui reçoit le poste en cours de mandat peut dater un prix du
début de son mandat (l'Office ne sait pas depuis quand le poste est tenu).

## Début d'un poste : l'entrée en fonction, pas la validation (16/10/2026)

**Contexte** — En prod, le commissaire aux mines de Franche-Comté, en fonction depuis le 29/09 et validé le 08/10, apparaissait
« du 08/10 » dans son profil et ne pouvait pas dater un prix du 29/09 : la période de poste (`council_office_periods`) naissait à
l'instant de la validation du mandat.

**Décision** (Greg) — « La validation, c'est ma validation : elle ne doit pas rentrer en compte sur le poste occupé par le
personnage. » Un titre inscrit avec un mandat en fonction est tenu depuis l'**entrée en fonction du mandat** ; une nomination
après coup commence à sa date. Garde-fou : l'exclusivité du poste dans la province (jamais deux titulaires à la fois).

**Conséquences** — `MandateWorkflow::grantOffice` reçoit un début facultatif (`OfficeStart::isFree`) ; les données déjà inscrites se
recalent par `mandates:realign-office-starts`. `council_mandates` et `council_office_periods` ne sont pas des doublons (un mandat,
zéro à plusieurs postes dans le temps), mais le début du premier poste n'est plus un second fait : c'est l'entrée en fonction.

## Gestion du compte en self-service : email, mot de passe, pseudo (29/10/2026)

**Contexte** — Back #75 (brief `admin/content/archives/brief-compte-self-service.md`). Un joueur pouvait supprimer son compte (art. 17 RGPD)
mais pas changer son email ni son mot de passe, et son pseudo était figé depuis l'inscription.

### Mot de passe actuel obligatoire

**Décision** — `PATCH account/email` et `PATCH account/password` exigent tous les deux `current_password`. Sans cette vérification,
une session ouverte non surveillée (poste partagé, session volée) permettrait de remplacer les credentials et de verrouiller le
compte d'origine.

### Verify-before-apply pour le changement d'email

**Décision** — Le nouvel email est stocké dans `users.pending_email` sans modifier `users.email`, jusqu'à ce que le joueur clique le
lien signé envoyé à la nouvelle adresse. Ce n'est qu'à la confirmation que `email` est mis à jour et `pending_email` remis à null.

L'alternative (appliquer immédiatement, envoyer un lien d'annulation à l'ancienne adresse) était écartée : si le joueur saisit une
adresse invalide ou n'y a plus accès, il perd l'accès à son compte jusqu'à une intervention admin. Avec le schéma retenu, une erreur
de saisie est corrigeable en relançant la demande.

Le lien signé pointe vers `/verify-email-change` sur le site des joueurs (jamais le domaine admin), qui rappelle l'API en JSON —
même mécanique que la vérification d'email à l'inscription (`EmailVerificationLink`).

### Notification à l'ancienne adresse

**Décision** — Après confirmation du changement, `EmailChanged` est envoyée à l'**ancienne** adresse (celle que le modèle `User`
avait avant la mise à jour). Objectif : alerter le joueur si quelqu'un d'autre a initié le changement depuis une session ouverte.

Implémentation : `Notification::route('mail', $oldEmail)->notify(new EmailChanged($newEmail))` — adressage anonyme, sans modifier ni
rechanger le modèle (qui porte déjà la nouvelle adresse au moment de l'envoi).

### Révocation complète vs partielle des tokens

**Décision** — Les deux opérations révoquent les tokens Passport existants, mais pas de la même façon :
- **Changement d'email** : révocation **totale** (accès + refresh). L'email est le credential de connexion ; on change de credential,
  toutes les sessions tombent, le joueur se reconnecte avec la nouvelle adresse.
- **Changement de mot de passe** : révocation de tous les tokens **sauf le courant**. Le joueur reste connecté sur l'appareil où il
  a effectué le changement ; les autres sessions (autres appareils, sessions oubliées ouvertes) tombent — logique analogue à
  « Se déconnecter partout sauf ici ».

### Pseudo non modifiable par le joueur

**Décision** — Le joueur ne peut pas changer son pseudo en self-service. Le pseudo identifie le personnage en jeu et dans les
données communautaires (historique des postes, Registre des mines) ; une modification libre briserait la cohérence visible entre le
jeu et l'Office. Seul l'admin peut corriger un pseudo (`PATCH admin/characters/{id}/pseudo`), sur demande du joueur, en cas d'erreur
à l'inscription.

Cette route admin est exposée **via l'API** (avec `role:admin` côté Passport), non via Blade, parce qu'aucun écran Blade ne gère
les personnages à ce niveau de détail — l'admin Blade liste et valide, il ne modifie pas les attributs joueurs.

**Conséquences** — Colonne `pending_email` nullable ajoutée à `users` (migration #9). Les tokens Passport n'ont pas de FK vers
`users` : toute révocation passe par `App\Services\AccountSessions` (depuis le 11/12/2026, voir « Changer d'identifiants » plus bas).
Amélioration future envisagée : notification email au changement de mot de passe (mentionnée dans le brief, hors scope back #75).

---

## Migration vers Laravel 13, PHP 8.4, Pest 4 (18/11/2026)

**Décision** — Le backend passe de Laravel 12.71 à **13.43**, de PHP 8.2 à **8.4**, de Pest 3 à **4** (PHPUnit 11 → 12) et Passport 13.7 à **13.12**
(`phpseclib` 3 → 4, seulement tiré par Passport). Brief `admin/content/archives/brief-laravel13.md` ; migration suivie à la lettre de la commande
`upgrade-laravel-v13` de Laravel Boost (invite MCP lue directement, sans installer de fichiers de consignes dans le dépôt).

- **PHP 8.4 d'abord, en prod** : Greg a basculé o2switch avant le merge (8.4.27 vérifié en SSH). Laravel 13 et Pest 4 exigent PHP ≥ 8.3 ; `composer.json` exige `^8.4`.
  Conteneur de dev (`Dockerfile.dev`) et CI (`tests.yml`, deux tâches) en 8.4 : la même version partout.
- **Pest 4 obligatoire** : `pest-plugin-laravel` 3 ne supporte pas Laravel 13. Laravel 13 refusait de s'installer tant que Pest restait en 3.
- **`session.serialization` = `json`** (défaut de Laravel 13) : les sessions du panneau d'administration Blade (guard `web`) sont invalidées **une fois** — l'administrateur
  se reconnecte. L'API joueurs n'est pas touchée (jetons Passport).
- **`cache.serializable_classes` = `false`** : audit du 18/11/2026 (PR chore/laravel-boost) — ODC ne met en cache que des chaînes et des tableaux de valeurs simples.
- **`VerifyCsrfToken`** (classe de l'application, reste inutilisé du squelette Laravel 10, enregistré nulle part) **supprimée** : le middleware s'appelle désormais `PreventRequestForgery`.
- **`Js::from`** garde les accents (`JSON_UNESCAPED_UNICODE`) : un test des icônes d'items attendait `\u00e7` ; l'apostrophe, elle, reste échappée.
- **Sans impact vérifié** : aucun `DELETE` avec `JOIN`, aucun `upsert`, aucun écouteur `JobAttempted`/`QueueBusy`, aucun préfixe de cache ni nom de cookie codé en dur,
  le middleware de maintenance de l'application (méthode `hasValidBypassCookie` surchargée) existe toujours dans Laravel 13.
- **Vérifié** : suite complète verte (863 tests à la date de la migration — le décompte courant s'affiche à la fin de la suite, il n'est plus recopié), cycle réel de connexion Passport sur l'API locale avec de vraies clés RSA (connexion, profil, renouvellement du jeton, déconnexion).

---

## Le jour du jeu commence à 04:00 heure de Paris (20/11/2026)

**Contexte** — Le jeu change de jour à **04:00 heure de Paris** (heure locale, toute l'année), pas à minuit. Constaté le 20/11/2026 avec le mandat n°5 de Buldo
(Ventadour) : fin calculée à 00:00, donc « sorti de fonction » 4 h trop tôt, et le niveau « Ville » de l'inventaire disparu pendant la nuit. Source : **constat
joueur (Greg, 20/11/2026)** ; aucune documentation officielle publique identifiée (recherche de Cowork). Fil `admin/echanges/_clos/mandats-heure-bascule/` ; remplace la
réponse Q11 de `mandats-lot1` (« 00:00 heure de Paris »), qui ne connaissait pas la bascule.

**Décision** — `MandateCalendar::GAME_DAY_STARTS_AT_HOUR = 4`, en **constante de classe** (jamais `config/*.php` : un fichier de config modifié ou ajouté n'est pas
pris par le cache de configuration de la prod, incident du 04/10/2026).
- `startOfGameDay($date)` = 04:00 Paris de ce jour ; `endOfGameDay` = 04:00 le lendemain ; `addGameDays` ajoute des jours au local Paris, donc **garde 04:00**,
  changement d'heure compris ; `today()` = le jour du jeu en cours (avant 04:00, c'est encore la veille du calendrier).
- Un mandat « commencé le 21/10 » entre en fonction le 21/10 à **04:00** et finit, pour 30 jours, le 20/11 à **04:00** (60 jours pour un conseiller). Les durées
  annoncées aux joueurs ne changent pas : seul le point de départ.
- Même jour du jeu pour les **prix** (`MandateAuthority::canEditPriceOn`, `MinePrices`), le **registre des mines** (`MineRegistry`) et le **registre des stocks de la
  province** (`ProvinceInventoryRegistry`). Inchangés : les tâches planifiées (09:00 et 15:00 Paris), les durées « en jours » (délais de grâce), les affichages `d/m/Y`,
  le `todayIso()` du frontend (semaine proposée au joueur, pas une contrainte métier).

**Migration** `2026_11_20_000001_shift_mandate_instants_to_game_day_04h` — décale de **+4 h** les instants dont l'heure locale Paris est **exactement 00:00:00**
(`mayor_mandates`, `council_mandates` : `valid_until`, `in_office_from`, `holds_until` ; `council_office_periods` et `office_history_archive` : `started_at`, `ended_at`).
Une valeur posée à la main à une autre heure ne bouge pas ; rejouable sans effet. **`down()` est sans effet** : on ne peut pas distinguer une valeur d'origine à 04:00
d'une valeur migrée. ⚠️ Prod : le déploiement ne lance pas les migrations — `php artisan migrate` à la main ; ni `route:cache` ni `config:cache` nécessaires.

---

## Changer d'identifiants ferme ce qui était ouvert (11/12/2026)

**Contexte** — La connexion révoque les jetons d'accès des autres appareils sans toucher leurs jetons de rafraîchissement : c'est ce qui permet
d'être connecté sur plusieurs appareils. La réinitialisation ne parcourait que les jetons d'accès **non révoqués** : ces jetons de
rafraîchissement « orphelins » lui survivaient. Un changement d'adresse en attente et un lien de réinitialisation en attente survivaient aussi à
un changement de mot de passe.

**Décisions**
- Plusieurs appareils restent possibles ; **la connexion ne change pas**.
- Toute réinitialisation, tout changement de mot de passe, et toute confirmation d'une nouvelle adresse par l'API, révoquent **tous** les jetons
  d'accès et de rafraîchissement du compte, orphelins compris. Le changement depuis le profil garde l'appareil courant.
- Tout changement de mot de passe **annule le changement d'adresse en attente et tout lien de réinitialisation en attente**.
- Les deux écrans du panneau qui écrivent un mot de passe suivent la même règle : elle vise le compte, pas l'écran.
- Un seul endroit : `App\Services\AccountSessions` (`passwordChanged`, `revokeSessions`). Un nouveau chemin qui écrit un mot de passe l'appelle.
- La demande de lien « mot de passe oublié » fait tout **après la réponse** (`defer()`, jeton compris) : sa durée ne dit plus si le compte existe.

**Réserve** — L'effet de `defer()` en production dépend de la capacité de PHP à fermer la connexion avant la fin du script, non mesurée sur
l'hébergement.

**Complément (12/12/2026)**
- La règle vaut aussi pour les **sessions du panneau** : `authenticateSessions()` de Laravel lie chaque session au mot de passe avec lequel elle a
  été ouverte. La session qui fait le changement reste ouverte. Retenu plutôt qu'un effacement des sessions dans `AccountSessions`, qui dépendrait
  du pilote de session.
- Le renvoi de l'e-mail de confirmation passe **après la réponse**, comme la demande de lien.

---

## Toute suppression de compte laisse une trace, dans un journal à part (11/12/2026)

**Contexte** — Seule la suppression par l'API écrivait une ligne, au niveau `info` du journal technique : un `LOG_LEVEL` plus haut la faisait
taire, et les trois autres voies (panneau, profil web, purge) ne laissaient rien.

**Décisions**
- Un canal `audit` à part, au niveau écrit en dur, quotidien : une ligne par suppression, par la porte unique `AccountDeletion::deleteUser`.
- La voie est **obligatoire** à l'appel (`DeletionPath`) : un nouveau chemin de suppression doit la déclarer.
- La ligne s'écrit **après** la transaction, et son échec (droits du fichier, disque plein) est signalé par `report()` sans défaire ni
  interrompre rien : le compte est déjà supprimé, le joueur ne doit pas lire une erreur, et la purge doit finir sa boucle. Un canal absent
  de la configuration en cache ne casse rien non plus : Laravel écrit alors dans son journal de secours.
- La ligne porte l'horodatage, le numéro interne du compte et la voie. Jamais d'adresse ni de nom : elle suit un effacement demandé (art. 17).
- 180 jours, comme les journaux techniques, effacés **par la date** par `logs:prune` : la rotation garde 180 *fichiers*, et un journal écrit les
  seuls jours de suppression resterait des années.

---

## Le PDF de l'export est un résumé, le JSON est la copie complète (11/12/2026)

**Contexte** — Le PDF (art. 15) avait sa propre liste de champs, écrite à la main dans la vue : il omettait des champs du JSON (art. 20). Une première décision l'avait aligné sur le JSON « tout dit », inventaire compris. Mesuré sur un inventaire de taille maximale (200 000 caractères, 3 000 objets classés et 3 000 masqués) : **671 s et 238 Mo de mémoire** pour 1,5 Mo de PDF — intenable sur l'hébergement. Greg a abandonné l'inventaire complet (échange `corrections-controleur/17`, 11/12/2026).

**Décisions**
- Le PDF donne **le compte en entier** et, pour chaque personnage, **un résumé** : pseudo, résidence (ville, province, royaume) et des compteurs (postes déclarés et demandes de poste, demandes de douanier, activité de douane, inventaire enregistré ou non avec sa date). Plus aucun détail de poste, de douane ni d'inventaire. Même inventaire maximal : moins d'une seconde.
- **La copie complète est le JSON**, que le profil propose en second bouton (« Télécharger la copie complète (JSON) ») : aucun texte légal modifié (décision A, `19`). Le PDF le dit en une phrase, en français et en anglais.
- Le JSON ajoute **`character`** (le pseudo) à chaque élément de `mandates[]`, comme `inventory[]`, `customs[]` et `customs_activity[]` : sans lui, le compteur par personnage ne se rattache à rien (décision b, `19`). `version` inchangée. Le pseudo est unique (`unique:characters,pseudo` à la création).
- `App\Services\AccountExportPdf` reste construit **à partir de `AccountExport::build()`** : aucune liste de champs dans la vue ni dans le contrôleur ; textes dans `lang/{fr,en}/export.php`.
- **Chaque section du JSON est imprimée (`account`, `characters`), comptée (`COUNTED`, `INVENTORY`) ou déclarée hors PDF avec sa raison (`EXCLUDED`)** ; un champ de `characters[]` non imprimé est déclaré (`HIDDEN_CHARACTER_FIELDS`). Une section ou un champ ajouté au JSON qui n'est rien de cela fait échouer `AccountExportPdfParityTest` ; les compteurs imprimés y sont comparés au nombre d'éléments du JSON par personnage.
- Le PDF reste **bilingue** : une page en français, puis une en anglais (le compte n'a pas de langue). Les trois explications de fin du JSON viennent des mêmes fichiers de langue (« français / anglais »), octet pour octet comme avant.

---

## Grille des lots : clôture, réouverture, case attribuée (11/12/2026)

**Contexte** — Le contrôleur a trouvé quatre défauts dans la grille : une grille close sans tirage devenait publique et révélait ses lots ; elle pouvait être rouverte et passait à `confirmed` sans tirage (ni `drawn_at`, ni places) ; une case attribuée pouvait être écrasée ou vidée ; le nombre de lots était vérifié hors verrou (deux ajouts simultanés dépassaient `width × height`). Greg a tranché le 11/12/2026 (échange `corrections-controleur/04` Q7 à Q10, brief § 2 décision 3).

**Décisions**
- **Close sans tirage : définitive** — quel que soit celui qui la clôt, y compris `anim:close-inactive` (30 jours sans action) : une grille jamais tirée puis close par l'inactivité ne se rouvre pas. Jamais publique, jamais de lot révélé ; l'organisateur en crée une nouvelle. **Close après le tirage** : publique, **rouvrable tant qu'aucune grille plus récente du même organisateur n'existe** (même close) ; **sans compte** (définitive), tous les lots sont révélés au public ; **avec compte**, le public ne reçoit que les lots attribués (le serveur n'envoie pas les autres : une réouverture ne pourrait pas les « recacher » ; l'organisateur voit tout) — décision de Greg du 12/12/2026. Attribuer une case et marquer « remis / non remis » comptent comme une action pour les 30 jours, dans les deux modes (même date). Rien n'est mémorisé : si la plus récente est supprimée, l'ancienne redevient rouvrable (Q9, « au plus simple »). À la réouverture, les lots non réclamés sont de nouveau cachés (Q8).
- La règle vit à **un seul endroit** (`RewardsGridReopening`), lue par le geste et par `can_reopen` : le bouton ne promet jamais ce que le geste refuse.
- **Ancrage géographique inchangé** : un seul niveau (royaume OU province OU ville), comme Décode ; le point « royaume avec province » du brief est retiré (Q7).
- **Case attribuée : ni modifiée, ni vidée** (`lot_already_assigned`). Le même nom renvoyé n'est pas une modification : aucun refus.
- **G07** : verrou sur la ligne de la grille + compte relu après l'écriture (Q10). La borne ne dépend pas du verrou seul : sur SQLite, qui l'ignore, le test simule l'ajout concurrent.
- Les messages d'erreur de la grille sont **propres à la grille** (`grid_not_found`, `grid_not_owner`, `grid_full`, `grid_not_filled`, `grid_already_open`) ; ceux de Décode gardent leurs clés « activité ».

**Écart signalé** — Le texte légal dit « en mode privé, vous pouvez la rouvrir et tout est conservé » (`legal.*` · Animation, durées de conservation). Pour la grille, la réouverture est désormais limitée ; la formule est à ajuster dans une PR frontend **avant** la fusion de ce lot (proposition dans l'échange `corrections-controleur`).

---

## Prix des mines : un mandat passé reste figé (11/12/2026)

**Contexte** — Le contrôleur a relevé que le registre ne sert pas les prix de la table par date (`MineRegistryReader` rend, pour chaque relevé, `payload.prices` et `payload.rate`, figés à l'inscription ; brief `corrections-controleur` § 2 décision 2, lot 3 point 1). Trois pistes étaient posées (échange `corrections-controleur/03` Q11) : (A) joindre au registre les jeux de prix de la fenêtre du mandat, mandat passé compris, et les lire côté site ; (B) laisser un mandat passé figé ; (C) récrire `reports[].prices` côté serveur.

**Décision** (Greg, 11/12/2026, `04` Q11 : **B**) —
- **Un mandat passé reste figé** sur les prix du jour de chaque relevé. Une correction faite dans la table après coup ne change pas le bilan d'un mandat terminé : il est en lecture seule (`read_only`), et c'est ce que son titulaire a vu à l'époque.
- **Le registre du mandat en cours applique la table par date** : le calcul est **côté frontend** (`priceResolver` dans `src/modules/minePrices.js`, repli sur les prix du dernier relevé quand aucun jeu ne couvre la date) ; le serveur ne fait que servir les relevés et la table. C'est le comportement déjà en place, il ne change pas.
- Le point 1 du lot 3 du brief est **retiré** et la décision 2 du brief (§ 2) est remplacée par celle-ci. Aucun code, aucune migration. Les règles de correction (`canEditPrice`, grâce de 7 jours après la fin du mandat, `config/mandates.php`) ne changent pas.

**Écart avec le brief** — Le brief demandait que le registre « fournisse les prix par date, pris dans la table » pour tout mandat. Pour un mandat passé, il ne le fait pas : c'est voulu. Pour savoir ce que valait un prix un jour donné, on lit la table (`GET provinces/{id}/mine-prices`), pas le bilan d'un mandat passé.

---

## Journal d'administration : qui, où, quand, jamais le contenu (14/12/2026)

**Contexte** — Le journal du tableau de bord (« Activité récente », `App\Services\DashboardJournal`) ne montrait qu'une partie de ce qui se fait sur le site : rien de la Salle des gardes, ni refus ni révocation d'un mandat, ni poste du conseil. Pour mesurer l'utilisation du site, l'administrateur a besoin de voir toute action faite avec un compte. Mais la politique de confidentialité promet qu'aucune interface d'administration ne permet de consulter les inventaires, les listes ni les bilans.

**Décision** (Greg, 14/12/2026, échange `journal-actions-economiques`, messages `16` à `27`) —
- **Le journal montre toute action faite avec un compte qu'une colonne date, Salle des gardes comprise : qui, où, quand, jamais le contenu.** Ni inventaire, ni bilan, ni pseudo ou raison d'une liste, ni couleur d'une liste, ni montant d'un prix, ni motif ou message d'une décision.
- **Colonnes permises** : dans chaque table, le journal ne lit que les colonnes de `DashboardJournal::COLUMNS` (identifiant, lieu, auteur, dates, statut ; pseudo d'un personnage, nom d'un lieu, clé d'un poste) et n'ouvre aucune table de `FORBIDDEN_TABLES`. `tests/Feature/Enforcement/DashboardJournalColumnsTest` écoute chaque requête du journal et échoue sur toute autre colonne. **Ajouter une colonne à `COLUMNS` est une décision sur ce que l'administrateur voit : elle se prend avec le texte de la politique**, jamais en passant.
- **Aucune ligne sans auteur sûr** : quand une colonne ne désigne plus avec certitude qui a fait le geste (inventaire d'une ville après un changement de réglage), le journal se tait plutôt que de nommer quelqu'un d'autre. Un geste sans personnage (administration, tâche automatique) le dit en toutes lettres.
- **Sécurité** : l'auteur d'un bilan ou d'une entrée de liste n'est **jamais montré aux joueurs** ; il est montré à l'administrateur, dans ce journal seulement. La ligne d'une entrée de liste ne dit pas de quelle liste il s'agit.
- **Animation** : création, lancement, tirage et clôture d'une activité, avec son nom et son organisateur, avec ou sans compte. **Rien de ce qui se passe à l'intérieur** : les lignes « Coffre percé » et « Lot attribué » sont retirées (coffres, propositions et lots ne sont plus lus).
- **Pas de table de journal** : le journal relit les tables existantes sur 30 jours. Ce que rien ne date (une entrée retirée d'une liste, une demande retirée, une réouverture) n'y figure pas ; l'ajouter demanderait une colonne, donc une décision.
- **Le texte légal d'abord** : la politique (site des joueurs, §3, §4 et §6) dit ce que ce journal montre **avant** que le code qui le montre soit en ligne.

**Conséquence technique** — Les tables liées (personnages, villes, provinces, postes) sont lues une fois pour tout le journal et réduites aux mêmes colonnes permises, sans relation chargée : le garde-fou juge le texte de chaque requête, quelle que soit la façon dont elle est construite.

## Réserves du Bilan des stocks : le serveur ne contrôle pas le stock (16/12/2026)

**Contexte** — Une réserve ne doit pas dépasser le stock du dernier inventaire collé. Or le collage d'une province n'est jamais
enregistré (son historique s'inscrit à la main) : le contrôler sur le serveur demandait de lui envoyer l'inventaire à chaque
écriture, ou de conserver une donnée de plus.

**Décision** (Greg) — Le contrôle se fait **à l'écran seulement**, contre l'inventaire affiché. Le serveur garde les droits, les
bornes, la version de chaque réserve et le chiffrement. À une date passée, les réserves se notent dans la page et ne partent
qu'avec l'inscription ; le jour même, le serveur copie lui-même les réserves actives. Une réserve se désactive et ne se supprime
pas : celles d'une ville ou d'une province restent au poste, sans auteur enregistré.

**Conséquences** — Deux appareils qui créent chacun une réserve peuvent dépasser ensemble le stock : chaque réponse porte la liste
entière, et l'écran relit les réserves avant d'inscrire. Un client qui n'est pas le site peut enregistrer une réserve trop grande ;
cela ne touche que sa propre collectivité et s'affiche en alerte.

## Registre financier : qui lit quoi (18/12/2026)

**Décision** (Greg, échange `module-finances`, `46`) —
- Le **bailli** et le **dirigeant** en fonction lisent **tous** les jours inscrits de leur province, depuis toujours (comme le Registre
  des mines), et non la seule période de leur mandat. Le dirigeant n'inscrit rien.
- Un **ancien bailli** ou un **ancien dirigeant** relit la période de son mandat seulement, de son entrée en fonction au jour où il a
  pris fin, exclu ; jamais un mandat révoqué. Il ne lit pas les jours d'avant son mandat.
- Jamais un auteur ni un bilan remplacé n'est servi à un lecteur.

**Conséquence technique** — Pour garder la réponse légère avec tout l'historique, chaque jour est servi en **résumé** (trésorerie,
totaux) ; le **détail** des comptes ne l'est qu'à partir de la veille de l'entrée en fonction du lecteur, et un jour plus ancien se
lit à la demande (`GET …/finance/registry/days/{date}`, titulaire en fonction seulement ; un jour à venir est refusé).

## Livre des naissances : une opération et son nombre de fois (19/12/2026)

**Décision** (Greg et Cowork, échange `naissances-multiplicateur`) — Une inscription garde les valeurs d'**une** opération du jeu
(`quantity` 1 à 4, `taken`, `wasted`), plus `times` (1 à 10), le nombre de fois qu'elle a été faite ce jour-là. Le serveur ne
multiplie rien ; le site fait les totaux. Les bornes de `taken` et `wasted` restent celles d'une opération.

**Écarté** — Écrire les totaux dans `taken` et `wasted` : il aurait fallu relever les bornes (jusqu'à 2 760 brins), et `taken`
aurait voulu dire « par opération » sur les anciennes lignes et « total » sur les nouvelles.

**Conséquences** — Une naissance d'avant le multiplicateur, sans `times`, est servie à `times: 1`, sans migration. `times` absent à
l'inscription vaut 1 : un site encore en cache pendant un déploiement continue d'inscrire. `times: null` est refusé (règle
`integer` sans `nullable`).
