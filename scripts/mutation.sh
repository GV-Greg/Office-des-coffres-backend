#!/usr/bin/env bash
# Tests de mutation des classes critiques : Pest modifie leur code, une modification à la fois, et regarde si un test
# s'en aperçoit. Liste des classes et lecture du résultat : scripts/mutation.php. Pilote « pcov » nécessaire.
#
# Usage : bash scripts/mutation.sh [dossier de sortie]
# Sortie : 0 rapport écrit, quel que soit le score ; autre valeur si la mesure n'a pas pu être faite.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

SORTIE="${1:-$(mktemp -d -t odc-mutation-XXXXXX)}"
mkdir -p "$SORTIE"

CLASSES="$(php scripts/mutation.php --classes)"

# Une modification à la fois : en parallèle, un test écrit le fichier de maintenance que les autres liraient.
vendor/bin/pest --mutate --no-cache --colors=never --class="$CLASSES" 2>&1 | tee "$SORTIE/mutation.log"

php scripts/mutation.php --journal="$SORTIE/mutation.log" --sortie="$SORTIE"
