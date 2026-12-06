# Contrôles automatiques (backend)

Des programmes vérifient chaque proposition de fusion. Ils vivent dans
`.github/workflows/controles.yml`, **que `deploy.yml` n'appelle pas** : un contrôle rouge bloque la fusion (une fois
`main` protégée), jamais une mise en production. Les tests (`tests.yml`, voir `TESTS.md`) restent les seuls à garder
le déploiement.

**Aucun contrôle ne réécrit le code** et aucun n'a besoin d'un secret ni d'un réglage du site.

## Ce qui tourne

| Travail | Quand | Ce qui bloque | Ligne de base |
|---|---|---|---|
| `secrets` | PR | un secret dans un commit de la PR (`gitleaks`, valeurs masquées), résolutions de conflit comprises | `.gitleaks.toml` (règles par défaut) ; `.gitleaksignore` pour les alertes anciennes |
| `motifs` | PR | un motif dangereux **absent de la base** (Semgrep : PHP, Laravel, JavaScript) | aucune : seul le nouveau est vu |
| `workflows` | PR, à la demande | une erreur dans `.github/workflows/` (`actionlint`) | le seul message sur `queue` est écarté |
| `scripts` | PR | une alerte « warning » ou plus (`shellcheck`) dans un `.sh` ajouté ou modifié | sans objet |
| `phpstan` | PR, à la demande | une erreur nouvelle de PHPStan (niveau 6, `app/`) | `tests/Controles/phpstan-baseline.neon` |
| `parite-lang` | PR, à la demande | une clé présente dans une langue et pas dans l'autre (`tests/Controles/`) | `tests/Controles/ecarts-lang.php` |
| `pint-nouveaux` | PR | un fichier PHP **ajouté** que Pint reformaterait | sans objet |
| `audits` | PR, à la demande, chaque lundi | un avis « high », « critical » ou sans gravité indiquée, ou une exception expirée | `scripts/audit-exceptions.json` (vide) |
| `mutation` | à la demande, chaque lundi | **rien** : rapport seulement (voir « Tests de mutation ») | aucune |

`tests/Controles/` est volontairement hors des suites de `phpunit.xml`.

Chaque travail garde 30 jours son rapport (JSON, SARIF ou JUnit) en artefact.

## Lancer en local

Les quatre contrôles en image Docker (images désignées par empreinte) portent sur **l'état commité** : le dépôt est
cloné dans un dossier temporaire.
Les images de Docker Hub sont demandées d'abord à son miroir public chez Google (`mirror.gcr.io`), puis à Docker Hub,
avec la même empreinte. Un téléchargement refusé (image ou règles) est redemandé jusqu'à cinq fois avant l'échec (code 4).

```bash
bash scripts/controles.sh secrets     # depuis l'ancêtre commun avec origin/main jusqu'à HEAD
bash scripts/controles.sh motifs
bash scripts/controles.sh workflows
bash scripts/controles.sh scripts
```

Les autres, dans le conteneur du backend :

```bash
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pest tests/Controles
vendor/bin/pint --test <fichiers ajoutés>
composer audit --locked --format=json > composer-audit.json
npm audit --package-lock-only --json > npm-audit.json     # depuis l'hôte
php scripts/audits.php --exceptions=scripts/audit-exceptions.json --composer=composer-audit.json --npm=npm-audit.json
```

## Tests de mutation

Pest modifie le code d'une classe, une modification à la fois, et regarde si un test s'en aperçoit. Le score est la part
des modifications remarquées : il dit ce que les tests vérifient vraiment, au-delà des lignes qu'ils traversent.

Classes suivies (liste en tête de `scripts/mutation.php`) : `MandateAuthority`, `MandateCalendar`, `CouncilWaiting`,
`CustomsAccess`, `EncryptedModuleData`, `AccountPurge`.

- **Rien n'est bloqué**, et le score ne fait jamais échouer le travail. Un travail rouge veut dire que la mesure n'a pas
  pu être faite : suite rouge, classe déplacée, sortie illisible.
- Le score paraît dans le résumé du passage ; l'artefact garde le journal complet (chaque modification restée inaperçue,
  avec son écart) et `mutation.json`.
- Lancer à la main : onglet « Actions », workflow « Controles », « Run workflow ». En local, dans le conteneur du
  backend, dont l'image doit contenir le pilote de couverture (`docker compose build backend` après sa mise à jour) :

```bash
bash scripts/mutation.sh        # environ huit minutes
```

- Une modification à la fois, sans `--parallel` : `MaintenanceModeTest` écrit le fichier de maintenance que les autres
  tests liraient.
- **Lire un reste sans le « corriger » à tout prix.** Deux sortes de modifications ne se tuent pas par un test :
  - les **listes de constantes** (`MINE_OFFICES`, `SECURITY_TRIO`…) : une déclaration de constante n'a aucune instruction que
    le pilote de couverture puisse voir, la modification est donc toujours « non couverte ». `Mandates/MandateAuthorityOfficesTest`
    tient quand même ces listes par leur **effet** (chaque poste ouvre exactement ses droits) ;
  - les **équivalentes** : un `?->` retiré sur une valeur qui ne peut pas être nulle (clé étrangère non nulle, `first()` sur ce que la
    même condition vient de sélectionner, accès sous un `??`). Aucun test ne peut les observer ; ne pas en fabriquer un.
- **Un test qui attend « aucune exception » s'écrit par un appel direct** (`expect($x->methode())->toBeNull()`), jamais par
  `->not->toThrow(Throwable::class)` : cette assertion a laissé passer une modification qui levait bel et bien l'exception
  (constaté le 06/12/2026 sur `AccountPurge`).

## Mettre à jour une ligne de base

Écarter une alerte, c'est accepter le défaut : **c'est une décision de Greg**, prise sur une PR qui dit pourquoi.
Corriger un défaut ancien n'oblige à rien ; la ligne devenue inutile se retire quand on passe par là.

- **PHPStan** : `vendor/bin/phpstan analyse --memory-limit=1G --generate-baseline=tests/Controles/phpstan-baseline.neon`.
- **Parité** : ajouter la clé (ou le fichier, avec son motif) dans `tests/Controles/ecarts-lang.php`.
- **Secrets** : ajouter l'empreinte donnée par le rapport dans `.gitleaksignore`, avec une ligne de commentaire. Un
  secret réel ne s'écarte pas : il se remplace.
- **Audits** : une faille sans correctif s'écarte par une entrée de `scripts/audit-exceptions.json`, les trois champs
  étant obligatoires. L'exception vaut jusqu'à sa date comprise ; le travail la signale sept jours avant, puis échoue.

```json
[{ "id": "GHSA-xxxx-xxxx-xxxx", "motif": "pas encore de version corrigée", "expiration": "2027-01-31" }]
```

- **Motifs** : un faux positif s'écarte sur la ligne par un commentaire `nosemgrep: <règle>`, avec la raison.

## Versions

Images et règles Semgrep (commit fixé) sont écrites en tête de `scripts/controles.sh` ; les actions, dans le
workflow, suivies par Dependabot. Monter une image ou les règles peut faire apparaître des alertes : le faire dans une
PR à part.

## Limites

- `secrets` ne lit que les commits de la PR. L'historique a été analysé à l'adoption.
- Les contrôles ne sont **obligatoires** qu'une fois `main` protégée dans les réglages du dépôt.
- GitHub suspend la passe du lundi après 60 jours sans activité sur le dépôt.
