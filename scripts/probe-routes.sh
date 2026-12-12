#!/usr/bin/env bash
# Sonde les routes de l'API listées dans scripts/probe-routes.txt (arbitrée le 25/11/2026).
#
# Usage : bash scripts/probe-routes.sh            (production, les GET seulement : ce que lancent les workflows)
#         bash scripts/probe-routes.sh --tout     (la liste entière, POST compris : depuis un poste de développement)
#         PROBE_BASE=http://localhost:8000/api/v1 bash scripts/probe-routes.sh --tout
# Sortie : 0 si toutes les routes jouées répondent le code attendu, 1 sinon, 2 si l'appel ou la liste est faux. Si $GITHUB_OUTPUT est défini :
# `failed` (la liste des écarts), `headline` (le titre de l'alerte) et `advice` (la phrase juste à en tirer), sans nom de machine ni corps de
# réponse (elles partent sur Discord).
#
# Le déploiement GitHub l'appelle APRÈS l'envoi des fichiers ; il ne peut pas lancer `route:cache` (pas de SSH). Une route ajoutée répond donc 404 jusqu'à
# ce que Greg le lance : l'alerte le dit. Après son `route:cache`, relancer ce script à la main (jamais pendant un déploiement en cours).
#
# POST (12/12/2026, décision de Greg) : depuis GitHub, la protection de l'hébergeur répond une page HTML en 503 aux POST de la sonde, sans que
# l'application soit en cause, et le blocage n'est pas passager. On ne touche pas à cette protection : les POST ne sont joués qu'avec « --tout ».
set -uo pipefail

BASE="${PROBE_BASE:-https://odc-admin.creacube.be/api/v1}"
ORIGIN="${PROBE_ORIGIN:-https://officedescoffres.creacube.be}"
FILE="${PROBE_FILE:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/probe-routes.txt}"
TOUT=0
case "${1:-}" in
  '') ;;
  --tout) TOUT=1 ;;
  *) echo "::error::argument inconnu : $1 (seul --tout est reconnu)"; exit 2 ;;
esac
[ -f "$FILE" ] || { echo "::error::$FILE introuvable"; exit 2; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
HEADERS="$WORK/headers"
BODY="$WORK/body"

is_page() {
  # Pas de `| grep -q` sous pipefail : sa sortie dépend d'une course (shellcheck SC2337).
  grep -qi '^content-type:.*html' < <(tr -d '\r' < "$HEADERS")
}

# Ce que la dernière réponse dit d'elle-même, pour le SEUL journal du travail (jamais dans `failed`, qui part sur Discord) : de quoi savoir
# si un 503 vient de l'application (réponse JSON) ou de l'hébergeur (page HTML). Aucun nom d'en-tête : certains nomment les outils de l'hébergeur,
# et ce journal est public.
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
      429|000|502|503) echo "..  $method $path → essai $attempt : $code ($(resume_reponse))"; sleep 5 ;;
      *) break ;;
    esac
  done
}

TODO=()
SKIPPED=0
while read -r method path expected _; do
  case "${method:-}" in ''|'#'*) continue ;; esac
  if [ "$method" = "POST" ] && [ "$TOUT" -eq 0 ]; then SKIPPED=$((SKIPPED+1)); continue; fi
  TODO+=("$method $path $expected")
done < "$FILE"
N=${#TODO[@]}
if [ "$N" -eq 0 ]; then echo "::error::aucune route à sonder dans $FILE"; exit 2; fi
[ "$SKIPPED" -gt 0 ] && echo "..  $SKIPPED route(s) POST non jouée(s) ici : « --tout » les joue, depuis un poste de développement."

# Chaque écart est rangé : 404 (route absente du cache : le seul cas où `route:cache` est le bon conseil), pare-feu (503 en page HTML : la
# protection de l'hébergeur a répondu à la place de l'application), non vérifiée (429, 502, autre 503 ou aucune réponse), autre (l'application
# répond autre chose que prévu). Un pare-feu ou une route non vérifiée n'est pas une route cassée.
FAILED=""
any404=0; anyFirewall=0; anyUnverified=0; anyOther=0
for entry in "${TODO[@]}"; do
  read -r method path expected <<< "$entry"
  request "$method" "$path"
  if [ "$code" = "$expected" ]; then
    echo "OK  $method $path → $code"
  else
    echo "KO  $method $path → $code (attendu $expected)"
    echo "      réponse : $(resume_reponse)"
    extrait="$(extrait_reponse)"
    [ -n "$extrait" ] && echo "      extrait : $extrait"
    label="$code"
    if [ "$code" = "404" ]; then
      any404=1
    elif [ "$code" = "503" ] && is_page; then
      label="$code, pare-feu de l'hébergeur"; anyFirewall=1
    else
      case "$code" in
        429|000|502|503) anyUnverified=1 ;;
        *) anyOther=1 ;;
      esac
      is_page && label="$code, page HTML"
    fi
    FAILED="${FAILED:+$FAILED, }$method $path ($label au lieu de $expected)"
  fi
  sleep 1
done

if [ -n "$FAILED" ]; then
  RELANCE="« bash scripts/probe-routes.sh --tout » depuis un poste de développement"
  ADVICE=""
  [ "$any404" -eq 1 ] && ADVICE="Une route répond 404 : si ce déploiement ajoute des routes, lancez « php artisan route:cache » en SSH une fois le déploiement terminé, puis $RELANCE."
  [ "$anyFirewall" -eq 1 ] && ADVICE="${ADVICE:+$ADVICE }Pare-feu de l'hébergeur : une page HTML a répondu à la place de l'application, ces routes ne sont pas vérifiées. Lancez $RELANCE."
  [ "$anyUnverified" -eq 1 ] && ADVICE="${ADVICE:+$ADVICE }Des routes ne sont pas vérifiées : elles sont restées sans réponse conforme (429, 502, 503 ou aucune réponse). Lancez plus tard $RELANCE ; voyez le journal du travail si cela dure."
  [ "$anyOther" -eq 1 ] && ADVICE="${ADVICE:+$ADVICE }Une route répond autre chose que prévu : voir le journal du travail."

  if [ "$any404" -eq 1 ] || [ "$anyOther" -eq 1 ]; then
    HEADLINE="des routes de l'API ne répondent pas comme prévu"
  elif [ "$anyUnverified" -eq 1 ]; then
    HEADLINE="des routes de l'API ne sont pas vérifiées"
  else
    HEADLINE="pare-feu de l'hébergeur, routes non vérifiées"
  fi

  echo "❌ $FAILED"
  echo "::warning::$ADVICE"
  if [ -n "${GITHUB_OUTPUT:-}" ]; then
    echo "failed=$FAILED" >> "$GITHUB_OUTPUT"
    echo "headline=$HEADLINE" >> "$GITHUB_OUTPUT"
    echo "advice=$ADVICE" >> "$GITHUB_OUTPUT"
  fi
  exit 1
fi
echo "✅ $N routes répondent le code attendu."
exit 0
