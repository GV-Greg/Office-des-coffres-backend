#!/usr/bin/env bash
# Sonde l'origine canonique (voir public/.htaccess). Sortie : 0 si tout va bien, 1 sinon.
#
# Les trois autres variantes de l'adresse doivent rediriger vers https://odc-admin.creacube.be en gardant chemin et
# paramètres — sans quoi la page de connexion admin redevient servable en clair. 301 ou 302 acceptés (302 le temps de
# vérifier la règle en prod, 301 ensuite). La variante canonique doit répondre 200 sans redirection — une boucle échouerait ici.
#
# Appelé par deploy.yml (après l'envoi, Office ouvert) ET par maintenance.yml (action « up », corrections du contrôleur lot 4 :
# un déploiement qui laisse l'Office fermé saute les sondes, la réouverture à la main les rend).
# Variable d'essai : PROBE_CANONICAL (adresse canonique), jamais utilisée par les workflows.
set -uo pipefail

CANONICAL="${PROBE_CANONICAL:-https://odc-admin.creacube.be}"
PROBE="/login?verif=1"
FAILED=0

# Nouvel essai pour les seules erreurs RÉSEAU (nom introuvable, délai dépassé, connexion refusée ou
# coupée : curl sort en erreur). Une réponse du serveur, bonne ou mauvaise (code, destination), n'est
# jamais rejouée. Cinq essais, 5 s entre eux ; sans réponse, le jeton « erreur-réseau » fait échouer
# la comparaison.
probe() {
  local out
  for attempt in 1 2 3 4 5; do
    if out=$(curl -sS -o /dev/null --max-time 15 -w "$1" "$2"); then
      printf '%s' "$out"
      return 0
    fi
    echo "Tentative $attempt/5 ($2) : erreur réseau, nouvel essai dans 5s..." >&2
    sleep 5
  done
  echo "erreur-réseau"
  return 0
}

STATUS=$(probe '%{http_code}' "${CANONICAL}${PROBE}")
echo "${CANONICAL}${PROBE} → ${STATUS}"
if [ "$STATUS" != "200" ]; then
  echo "::error::L'origine canonique répond ${STATUS} au lieu de 200 (boucle de redirection ?)."
  FAILED=1
fi

# Les variantes se déduisent de l'adresse canonique : www, et http pour les deux.
HOST="${CANONICAL#https://}"
for VARIANT in "https://www.${HOST}" "http://${HOST}" "http://www.${HOST}"; do
  sleep 2
  RESULT=$(probe '%{http_code} %{redirect_url}' "${VARIANT}${PROBE}")
  echo "${VARIANT}${PROBE} → ${RESULT}"
  case "$RESULT" in
    "301 ${CANONICAL}${PROBE}"|"302 ${CANONICAL}${PROBE}") ;;
    *)
      echo "::error::${VARIANT} ne redirige pas vers ${CANONICAL}${PROBE}."
      FAILED=1
      ;;
  esac
done

if [ "$FAILED" != "0" ]; then exit 1; fi
echo "✅ Les trois variantes redirigent vers l'origine canonique."
