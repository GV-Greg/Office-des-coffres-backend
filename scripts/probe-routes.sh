#!/usr/bin/env bash
# Sonde les routes de l'API listées dans scripts/probe-routes.txt (arbitrée le 25/11/2026).
#
# Usage : bash scripts/probe-routes.sh            (production)
#         PROBE_BASE=http://localhost:8000/api/v1 bash scripts/probe-routes.sh
# Sortie : 0 si toutes les routes répondent le code attendu, 1 sinon. Si $GITHUB_OUTPUT est défini : `failed` (la liste des écarts) et
# `advice` (la phrase juste à en tirer), toutes deux sans nom de machine ni corps de réponse (elles partent sur Discord).
#
# Le déploiement GitHub l'appelle APRÈS l'envoi des fichiers ; il ne peut pas lancer `route:cache` (pas de SSH). Une route ajoutée répond donc 404 jusqu'à
# ce que Greg le lance : l'alerte le dit. Après son `route:cache`, relancer ce script à la main (jamais pendant un déploiement en cours).
#
# Passes (12/12/2026, décision de Greg) : une page HTML de contrôle placée devant l'application peut répondre 503 aux POST de la sonde pendant un
# moment, puis tout redevient conforme (le détail des observations reste dans le suivi, pas dans ce dépôt public). Une route restée en 429, 502, 503 ou sans réponse est donc
# resondée PROBE_PASSES fois au plus (3), à PROBE_PAUSE secondes d'écart (90), avant qu'on alerte. Un 404 ou un autre code n'est jamais rejoué : ce n'est
# pas un blocage passager.
set -uo pipefail

BASE="${PROBE_BASE:-https://odc-admin.creacube.be/api/v1}"
ORIGIN="${PROBE_ORIGIN:-https://officedescoffres.creacube.be}"
FILE="${PROBE_FILE:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/probe-routes.txt}"
PASSES="${PROBE_PASSES:-3}"
PAUSE="${PROBE_PAUSE:-90}"
[ -f "$FILE" ] || { echo "::error::$FILE introuvable"; exit 2; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
HEADERS="$WORK/headers"
BODY="$WORK/body"

is_page() {
  # Pas de `| grep -q` sous pipefail : sa sortie dépend d'une course (shellcheck SC2337).
  grep -qi '^content-type:.*html' < <(tr -d '\r' < "$HEADERS")
}

# Les NOMS d'en-têtes de la dernière réponse, jamais leurs valeurs (ni `Server`, ni un cookie) : de quoi reconnaître d'où vient une page de contrôle sans
# rien écrire qu'un journal public ne doive pas porter. Seuls les caractères d'un nom d'en-tête passent ; 20 noms au plus ; `server` est écarté
# (décision de Greg : jamais `Server`) comme `set-cookie` et `cookie`, qui n'ont rien à faire dans un journal.
noms_entetes() {
  tr -d '\r' < "$HEADERS" | sed -n 's/^\([A-Za-z0-9-]\{1,40\}\):.*/\1/p' | tr 'A-Z' 'a-z' | grep -vxE 'server|set-cookie|cookie' | sort -u | head -n 20 | tr '\n' ',' | sed 's/,$//'
}

# Ce que la dernière réponse dit d'elle-même, pour le SEUL journal du travail (jamais dans `failed`, qui part sur Discord) : de quoi savoir
# si un 503 vient de l'application (réponse JSON) ou de l'hébergeur (page HTML, avec alors les noms de ses en-têtes).
resume_reponse() {
  local type retry noms=""
  type=$(tr -d '\r' < "$HEADERS" | grep -i '^content-type:' | tail -n 1 | cut -d: -f2- | sed 's/^ *//' | cut -c1-80)
  retry=$(tr -d '\r' < "$HEADERS" | grep -i '^retry-after:' | tail -n 1 | cut -d: -f2- | sed 's/^ *//' | cut -c1-20)
  is_page && noms=" en-têtes=$(noms_entetes)"
  echo "type=${type:-aucun} retry-after=${retry:-aucun} corps=$(wc -c < "$BODY" | tr -d ' ') octets${noms}"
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

# Une route, jusqu'à trois essais. Met le code dans $code ; laisse HEADERS et BODY de la dernière réponse.
# O2Switch répond parfois 429 aux rafales, et une connexion peut tomber : on réessaie, on n'alerte pas pour si peu.
# Chaque essai raté laisse sa trace au journal : un 503 passager qui se rétablit seul ne doit pas disparaître sans un mot.
request() {
  local method="$1" path="$2" attempt
  code=000
  for attempt in 1 2 3; do
    : > "$HEADERS"; : > "$BODY"
    if [ "$method" = "POST" ]; then
      code=$(curl -sS -X POST -d '{}' -D "$HEADERS" -o "$BODY" --max-time 15 -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Origin: $ORIGIN" "$BASE/$path" 2>/dev/null)
    else
      code=$(curl -sS -X "$method" -D "$HEADERS" -o "$BODY" --max-time 15 -w '%{http_code}' -H 'Accept: application/json' -H "Origin: $ORIGIN" "$BASE/$path" 2>/dev/null)
    fi
    code=${code:-000}
    case "$code" in
      429|000|502|503) echo "..  $method $path → essai $attempt$SUFFIX : $code ($(resume_reponse))"; sleep 5 ;;
      *) break ;;
    esac
  done
}

TODO=()
while read -r method path expected _; do
  case "${method:-}" in ''|'#'*) continue ;; esac
  TODO+=("$method $path $expected")
done < "$FILE"
N=${#TODO[@]}
if [ "$N" -eq 0 ]; then echo "::error::aucune route dans $FILE"; exit 2; fi

declare -A FINAL_CODE FINAL_PAGE
pending=("${TODO[@]}")
pass=1
SUFFIX=""
while :; do
  retry=()
  for entry in "${pending[@]}"; do
    read -r method path expected <<< "$entry"
    request "$method" "$path"
    if [ "$code" = "$expected" ]; then
      echo "OK  $method $path → $code$SUFFIX"
      unset "FINAL_CODE[$entry]" "FINAL_PAGE[$entry]"
      [ "$pass" -gt 1 ] && echo "::notice::$method $path a répondu normalement à la passe $pass : le blocage était passager."
    else
      echo "KO  $method $path → $code (attendu $expected)$SUFFIX"
      echo "      réponse : $(resume_reponse)"
      extrait="$(extrait_reponse)"
      [ -n "$extrait" ] && echo "      extrait : $extrait"
      FINAL_CODE[$entry]="$code"
      if is_page; then FINAL_PAGE[$entry]=1; else FINAL_PAGE[$entry]=0; fi
      case "$code" in 429|000|502|503) retry+=("$entry") ;; esac
    fi
    sleep 1
  done
  { [ "${#retry[@]}" -gt 0 ] && [ "$pass" -lt "$PASSES" ]; } || break
  pass=$((pass+1))
  SUFFIX=" (passe $pass)"
  echo "..  ${#retry[@]} route(s) restée(s) sans réponse conforme : passe $pass dans $PAUSE s."
  sleep "$PAUSE"
  pending=("${retry[@]}")
done

# Bilan, dans l'ordre du fichier. Chaque écart est rangé : 404 (route absente du cache : le seul cas où `route:cache` est le bon conseil), route non
# vérifiée (429, 502, 503 ou aucune réponse restés à la dernière passe, avec ou sans page HTML), autre (l'application répond autre chose que prévu).
FAILED=""
any404=0; anyUnverified=0; anyPage=0; anyOther=0
for entry in "${TODO[@]}"; do
  [ -n "${FINAL_CODE[$entry]+x}" ] || continue
  read -r method path expected <<< "$entry"
  c="${FINAL_CODE[$entry]}"
  if [ "$c" = "404" ]; then
    label="$c"; any404=1
  else
    case "$c" in
      429|000|502|503) anyUnverified=1 ;;
      *) anyOther=1 ;;
    esac
    label="$c"
    if [ "${FINAL_PAGE[$entry]}" = "1" ]; then label="$c, page HTML"; anyPage=1; fi
  fi
  FAILED="${FAILED:+$FAILED, }$method $path ($label au lieu de $expected)"
done

if [ -n "$FAILED" ]; then
  ADVICE=""
  [ "$any404" -eq 1 ] && ADVICE="Une route répond 404 : si ce déploiement ajoute des routes, lancez « php artisan route:cache » en SSH une fois le déploiement terminé, puis « bash scripts/probe-routes.sh »."
  if [ "$anyUnverified" -eq 1 ]; then
    PAGE=""; [ "$anyPage" -eq 1 ] && PAGE=" (une page HTML a répondu à la place de l'application)"
    ADVICE="${ADVICE:+$ADVICE }Des routes ne sont pas vérifiées : elles sont restées sans réponse conforme à la dernière passe (429, 502, 503 ou aucune réponse)${PAGE}. Relancez « bash scripts/probe-routes.sh » plus tard ; voyez le journal du travail si cela dure."
  fi
  [ "$anyOther" -eq 1 ] && ADVICE="${ADVICE:+$ADVICE }Une route répond autre chose que prévu : voir le journal du travail."
  echo "❌ $FAILED"
  echo "::warning::$ADVICE"
  if [ -n "${GITHUB_OUTPUT:-}" ]; then
    echo "failed=$FAILED" >> "$GITHUB_OUTPUT"
    echo "advice=$ADVICE" >> "$GITHUB_OUTPUT"
  fi
  exit 1
fi
echo "✅ $N routes répondent le code attendu."
exit 0
