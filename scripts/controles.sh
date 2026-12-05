#!/usr/bin/env bash
# Contrôles qui tournent dans des images Docker désignées par empreinte : la même commande en CI
# (.github/workflows/controles.yml) et en local. Ils portent sur l'état COMMITÉ : le dépôt est cloné dans un
# dossier temporaire, aucun fichier non suivi n'est lu. Aucun contrôle ne modifie le code.
#
# Usage : bash scripts/controles.sh <contrôle> [base] [tête]
#   secrets    gitleaks sur les commits de base..tête, valeurs masquées
#   motifs     Semgrep : seulement les alertes absentes de la base
#   workflows  actionlint sur .github/workflows/
#   scripts    shellcheck (à partir de « warning ») sur les .sh ajoutés ou modifiés depuis la base
# base : par défaut l'ancêtre commun avec origin/main ; tête : par défaut HEAD.
# Variables : CONTROLES_SORTIE (dossier des rapports), SEMGREP_REGLES (copie des règles Semgrep),
# CONTROLES_ATTENTE (secondes ajoutées entre deux essais de téléchargement, 10 par défaut).
# Code de sortie : 0 rien à signaler ; autre valeur sinon, y compris quand l'outil n'a pas pu tourner
# (4 : téléchargement impossible).
#
# Détail et lignes de base : docs/CONTROLES.md.

set -euo pipefail

GITLEAKS='ghcr.io/gitleaks/gitleaks@sha256:c00b6bd0aeb3071cbcb79009cb16a60dd9e0a7c60e2be9ab65d25e6bc8abbb7f'     # v8.30.1
SEMGREP='semgrep/semgrep@sha256:6b9720fe4840fd9469f9189ce61a8cfa5ff6200c786e7ef5a822c3ec58f880c8'                 # 1.188.0
ACTIONLINT='rhysd/actionlint@sha256:b1934ee5f1c509618f2508e6eb47ee0d3520686341fec936f3b79331f9315667'            # 1.7.12
SHELLCHECK='koalaman/shellcheck@sha256:58f379f5dc85dd049c9795f66706745f7cf9c8638f5149f4a5b87c0d42de4149'         # v0.12.0

REGLES_DEPOT='https://github.com/semgrep/semgrep-rules.git'
REGLES_COMMIT='a5ad1714f00c9f7fde980cab0ea1d6dc6d414fd2'
REGLES_DOSSIERS=(php/lang php/laravel javascript/lang javascript/browser)

# `queue` (concurrency) est admis par GitHub mais inconnu d'actionlint 1.7.12 : ce seul message est écarté.
ACTIONLINT_IGNORE='unexpected key "queue" for "concurrency" section'

ESSAIS=5
ATTENTE="${CONTROLES_ATTENTE:-10}"

# Un registre peut refuser un téléchargement sans raison durable (« 401 » de Docker Hub) : il est redemandé avant
# d'abandonner. L'image et les règles restent désignées par leur empreinte.
reessayer() {
  local essai
  for ((essai = 1; essai <= ESSAIS; essai++)); do
    "$@" > /dev/null && return 0
    [ "$essai" -lt "$ESSAIS" ] || break
    echo "Téléchargement refusé (essai $essai/$ESSAIS) : nouvel essai dans $((essai * ATTENTE)) s." >&2
    sleep "$((essai * ATTENTE))"
  done
  echo "Téléchargement impossible après $ESSAIS essais : contrôle en échec." >&2
  return 1
}

# Les images de Docker Hub sont demandées d'abord au miroir public de Google, puis à Docker Hub. L'empreinte est la
# même des deux côtés : le contenu ne peut pas différer. Le miroir n'est qu'un cache, d'où le repli.
MIROIR='mirror.gcr.io'

premiere_disponible() {
  local source
  for source in "$@"; do
    if docker pull --quiet "$source"; then
      OBTENUE="$source"
      return 0
    fi
  done
  return 1
}

# $1 : nom de la variable qui désigne l'image ; elle reçoit la référence obtenue, celle que `docker run` utilisera.
# L'image est demandée à part, avant `docker run` : seul le téléchargement est répété, jamais le contrôle.
image() {
  local -n reference="$1"
  local sources=("$reference") source
  # Aucun point avant le premier « / » : pas de nom d'hôte, l'image vient de Docker Hub.
  [[ "${reference%%/*}" == *.* ]] || sources=("$MIROIR/$reference" "$reference")
  OBTENUE=''
  for source in "${sources[@]}"; do
    if docker image inspect "$source" > /dev/null 2>&1; then
      OBTENUE="$source"
      break
    fi
  done
  [ -n "$OBTENUE" ] || reessayer premiere_disponible "${sources[@]}" || exit 4
  reference="$OBTENUE"
  echo "Image : $reference" >&2
}

usage() { echo "Usage : bash scripts/controles.sh secrets|motifs|workflows|scripts [base] [tête]" >&2; exit 2; }

CONTROLE="${1:-}"
case "$CONTROLE" in secrets|motifs|workflows|scripts) ;; *) usage ;; esac

RACINE="$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)"
TETE="$(git -C "$RACINE" rev-parse --verify "${3:-HEAD}^{commit}")"
if [ -n "${2:-}" ]; then
  BASE="$(git -C "$RACINE" rev-parse --verify "$2^{commit}")"
else
  BASE="$(git -C "$RACINE" merge-base origin/main "$TETE")"
fi

TRAVAIL="$(mktemp -d)"
trap 'rm -rf -- "$TRAVAIL"' EXIT
SORTIE="${CONTROLES_SORTIE:-$(mktemp -d -t odc-controles-XXXXXX)}"
mkdir -p "$SORTIE"
SORTIE="$(cd "$SORTIE" && pwd)"

DEPOT="$TRAVAIL/depot"
git -c advice.detachedHead=false clone --quiet --no-hardlinks "$RACINE" "$DEPOT"
git -C "$DEPOT" -c advice.detachedHead=false checkout --quiet --detach "$TETE"

# Sans réseau, avec l'utilisateur courant : les rapports restent à lui et git accepte le dépôt monté.
CONTENEUR=(docker run --rm --network none --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$SORTIE:/sortie")
CODE=0

case "$CONTROLE" in
  secrets)
    image GITLEAKS
    echo "gitleaks : commits ${BASE:0:7}..${TETE:0:7}"
    # remerge : d'une fusion, seul ce que son auteur a écrit en la résolvant est lu. git y écrit des objets
    # temporaires : le clone jetable est monté en écriture.
    "${CONTENEUR[@]}" -v "$DEPOT:/depot" -w /depot "$GITLEAKS" git . --redact=100 --no-banner --no-color --verbose --exit-code 1 \
      --log-opts="--diff-merges=remerge $BASE..$TETE" --report-format sarif --report-path /sortie/secrets.sarif \
      > "$TRAVAIL/journal" 2>&1 || CODE=$?
    cat "$TRAVAIL/journal"
    # gitleaks sort en succès quand git échoue sous lui (« 0 commits scanned ») : une erreur au journal est un échec.
    if [ "$CODE" -eq 0 ] && { grep -q ' ERR ' "$TRAVAIL/journal" || ! grep -q 'commits scanned' "$TRAVAIL/journal"; }; then
      echo "gitleaks n'a pas pu lire les commits : contrôle en échec." >&2
      CODE=3
    fi
    ;;

  motifs)
    REGLES="${SEMGREP_REGLES:-${XDG_CACHE_HOME:-$HOME/.cache}/odc-semgrep-regles}"
    if [ "$(git -C "$REGLES" rev-parse --verify -q HEAD 2>/dev/null || true)" != "$REGLES_COMMIT" ]; then
      mkdir -p "$REGLES"
      git -C "$REGLES" init --quiet
      reessayer git -C "$REGLES" fetch --quiet --depth 1 "$REGLES_DEPOT" "$REGLES_COMMIT" || exit 4
      git -C "$REGLES" checkout --quiet --detach FETCH_HEAD
    fi
    CONFIG=()
    for dossier in "${REGLES_DOSSIERS[@]}"; do CONFIG+=(--config "/regles/$dossier"); done
    image SEMGREP
    echo "Semgrep : alertes nouvelles depuis ${BASE:0:7}"
    # Dépôt monté en écriture : la comparaison à la base y crée un arbre de travail temporaire (clone jetable).
    # L'image de Semgrep attend le code sous /src.
    "${CONTENEUR[@]}" -v "$DEPOT:/src" -v "$REGLES:/regles:ro" -w /src "$SEMGREP" semgrep scan "${CONFIG[@]}" \
      --metrics=off --disable-version-check --baseline-commit "$BASE" --error \
      --json-output=/sortie/motifs.json --sarif-output=/sortie/motifs.sarif || CODE=$?
    ;;

  workflows)
    image ACTIONLINT
    LANCER=("${CONTENEUR[@]}" -v "$DEPOT:/depot:ro" -w /depot "$ACTIONLINT" -no-color -ignore "$ACTIONLINT_IGNORE")
    "${LANCER[@]}" -format '{{json .}}' > "$SORTIE/workflows.json" || CODE=$?
    if [ "$CODE" -eq 0 ]; then echo "actionlint : rien à signaler"; else "${LANCER[@]}" -oneline || true; fi
    ;;

  scripts)
    git -C "$DEPOT" diff -z --name-only --diff-filter=AMR "$BASE" "$TETE" -- '*.sh' > "$TRAVAIL/fichiers"
    mapfile -d '' -t FICHIERS < "$TRAVAIL/fichiers"
    if [ "${#FICHIERS[@]}" -eq 0 ]; then
      echo "shellcheck : aucun script ajouté ou modifié depuis ${BASE:0:7}"
      echo '{"comments":[]}' > "$SORTIE/scripts.json"
    else
      image SHELLCHECK
      echo "shellcheck : ${FICHIERS[*]}"
      LANCER=("${CONTENEUR[@]}" -v "$DEPOT:/depot:ro" -w /depot "$SHELLCHECK" -S warning)
      "${LANCER[@]}" -f json1 "${FICHIERS[@]}" > "$SORTIE/scripts.json" || CODE=$?
      if [ "$CODE" -eq 0 ]; then echo "shellcheck : rien à signaler"; else "${LANCER[@]}" -f gcc "${FICHIERS[@]}" || true; fi
    fi
    ;;
esac

echo "Rapport : $SORTIE (code $CODE)"
exit "$CODE"
