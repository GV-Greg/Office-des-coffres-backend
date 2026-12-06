#!/usr/bin/env bash
# Sonde les routes de l'API listées dans scripts/probe-routes.txt (arbitrée le 25/11/2026).
#
# Usage : bash scripts/probe-routes.sh            (production)
#         PROBE_BASE=http://localhost:8000/api/v1 bash scripts/probe-routes.sh
# Sortie : 0 si toutes les routes répondent le code attendu, 1 sinon (la liste des écarts est aussi dans $GITHUB_OUTPUT si défini : `failed`).
#
# Le déploiement GitHub l'appelle APRÈS l'envoi des fichiers ; il ne peut pas lancer `route:cache` (pas de SSH). Une route ajoutée répond donc 404 jusqu'à
# ce que Greg le lance : l'alerte le dit. Après son `route:cache`, relancer ce script à la main (jamais pendant un déploiement en cours).
set -uo pipefail

BASE="${PROBE_BASE:-https://odc-admin.creacube.be/api/v1}"
ORIGIN="${PROBE_ORIGIN:-https://officedescoffres.creacube.be}"
FILE="${PROBE_FILE:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/probe-routes.txt}"
[ -f "$FILE" ] || { echo "::error::$FILE introuvable"; exit 2; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
HEADERS="$WORK/headers"
BODY="$WORK/body"

# Ce que la dernière réponse dit d'elle-même, pour le SEUL journal du travail (jamais dans `failed`, qui part sur Discord) : de quoi savoir
# si un 503 vient de l'application (réponse JSON) ou de l'hébergeur (page HTML). Trois en-têtes seulement — jamais `Server` ni les autres :
# une page d'erreur d'hébergeur peut en dire plus qu'on ne veut en écrire.
resume_reponse() {
  local type retry
  type=$(tr -d '\r' < "$HEADERS" | grep -i '^content-type:' | tail -n 1 | cut -d: -f2- | sed 's/^ *//' | cut -c1-80)
  retry=$(tr -d '\r' < "$HEADERS" | grep -i '^retry-after:' | tail -n 1 | cut -d: -f2- | sed 's/^ *//' | cut -c1-20)
  echo "type=${type:-aucun} retry-after=${retry:-aucun} corps=$(wc -c < "$BODY" | tr -d ' ') octets"
}

# Début du corps : seulement s'il est en JSON (l'application elle-même) ; d'une page HTML, seulement son <title>. Les chemins `/home/…` sont masqués.
extrait_reponse() {
  local type
  type=$(tr -d '\r' < "$HEADERS" | grep -i '^content-type:' | tail -n 1)
  case "$type" in
    *[Jj][Ss][Oo][Nn]*)
      head -c 300 "$BODY" | LC_ALL=C tr '\r\n\t' '   ' | LC_ALL=C tr -c '[:print:]' '?' | sed -E 's#/home/[^[:space:]"<>]*#/home/…#g' ;;
    *[Hh][Tt][Mm][Ll]*)
      tr '\r\n' '  ' < "$BODY" | LC_ALL=C grep -o -i '<title>[^<]*</title>' | head -n 1 | sed -E 's/<[^>]*>//g' | cut -c1-80 ;;
  esac
}

FAILED=""
N=0
while read -r method path expected _; do
  case "${method:-}" in ''|'#'*) continue ;; esac
  N=$((N+1))
  code=000
  for attempt in 1 2 3; do
    : > "$HEADERS"; : > "$BODY"
    if [ "$method" = "POST" ]; then
      code=$(curl -sS -X POST -d '{}' -D "$HEADERS" -o "$BODY" --max-time 15 -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Origin: $ORIGIN" "$BASE/$path" 2>/dev/null)
    else
      code=$(curl -sS -X "$method" -D "$HEADERS" -o "$BODY" --max-time 15 -w '%{http_code}' -H 'Accept: application/json' -H "Origin: $ORIGIN" "$BASE/$path" 2>/dev/null)
    fi
    code=${code:-000}
    # O2Switch répond parfois 429 aux rafales, et une connexion peut tomber : on réessaie, on n'alerte pas pour si peu.
    # Chaque essai raté laisse sa trace au journal : un 503 passager qui se rétablit seul ne doit pas disparaître sans un mot.
    case "$code" in
      429|000|502|503) echo "..  $method $path → essai $attempt : $code ($(resume_reponse))"; sleep 5 ;;
      *) break ;;
    esac
  done
  if [ "$code" = "$expected" ]; then
    echo "OK  $method $path → $code"
  else
    echo "KO  $method $path → $code (attendu $expected)"
    echo "      réponse : $(resume_reponse)"
    extrait="$(extrait_reponse)"
    [ -n "$extrait" ] && echo "      extrait : $extrait"
    FAILED="${FAILED:+$FAILED, }$method $path ($code au lieu de $expected)"
  fi
  sleep 1
done < "$FILE"

if [ "$N" -eq 0 ]; then echo "::error::aucune route dans $FILE"; exit 2; fi
if [ -n "$FAILED" ]; then
  echo "❌ $FAILED"
  [ -n "${GITHUB_OUTPUT:-}" ] && echo "failed=$FAILED" >> "$GITHUB_OUTPUT"
  exit 1
fi
echo "✅ $N routes répondent le code attendu."
exit 0
