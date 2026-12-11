# Les fenêtres Chrome d'une partie de test, partagées par « bin/playtest » et
# « bin/playtest-organisateur ». Ce fichier se lit par « source », il ne se
# lance pas : il attend « dry_run » de celui qui l'appelle.
#
# Chaque fenêtre a son propre profil Chrome : trois onglets d'un même Chrome
# partagent le cookie de session, et on y verrait trois fois le même joueur.

# Le mode à blanc imprime **la** commande, pas une paraphrase : les drapeaux
# sont posés une fois, et les deux chemins lisent la même liste.
open_window() {
  profile="$1"
  size="$2"
  position="$3"
  shift 3

  set -- \
    --user-data-dir="$profile" \
    --no-first-run \
    --no-default-browser-check \
    --window-size="$size" \
    --window-position="$position" \
    "$@"

  if [ "$dry_run" = "1" ]; then
    # Chaque argument est cité : la ligne imprimée doit être rejouable telle
    # quelle, et l'URL de reprise porte des « & ». Aucune de ces valeurs ne
    # contient d'apostrophe — ni un code de partie, ni une URL.
    quoted=""

    for argument in "$@"; do
      quoted="$quoted '$argument'"
    done

    echo "open -na \"Google Chrome\" --args$quoted"
  else
    open -na "Google Chrome" --args "$@"
  fi
}

# Une fenêtre au format téléphone par joueur, sur le formulaire d'entrée :
#   open_player_windows <dossier des profils> <nombre> <URL d'entrée>
open_player_windows() {
  profiles="$1"
  players="$2"
  join_url="$3"
  urls=()

  while [ "${#urls[@]}" -lt "$players" ]; do
    urls+=("$join_url")
  done

  # Zéro fenêtre, zéro URL : le bash du Mac (3.2) refuse un tableau vide sous
  # « set -u », d'où l'expansion protégée.
  open_phone_windows "$profiles" ${urls[@]+"${urls[@]}"}
}

# Une fenêtre au format téléphone par URL, dans l'ordre, chacune son profil :
#   open_phone_windows <dossier des profils> <URL>...
# C'est ce qu'ouvre l'Olympiade de Noël (#292) : un lien de reprise par joueur.
open_phone_windows() {
  profiles="$1"
  shift
  players="$#"

  # La largeur de l'écran : donnée, sinon lue sur le bureau du Mac, sinon celle
  # d'un portable de 14 pouces.
  screen_width="${PLAYTEST_LARGEUR:-}"

  if [ -z "$screen_width" ] && command -v osascript >/dev/null 2>&1; then
    screen_width=$(osascript -e 'tell application "Finder" to get item 3 of (get bounds of window of desktop)' 2>/dev/null || true)
  fi

  case "$screen_width" in
    ''|*[!0-9]*) screen_width=1512 ;;
  esac

  # Côte à côte tant que l'écran le permet. Au-delà, les fenêtres se chevauchent
  # pour que la dernière s'arrête au bord : une fenêtre hors de l'écran ne
  # s'inscrit pas.
  window_width=400
  step=420

  if [ "$players" -gt 1 ]; then
    fitting=$(( (screen_width - window_width) / (players - 1) ))

    if [ "$fitting" -lt "$step" ]; then
      step="$fitting"
    fi
  fi

  number=1
  for url in "$@"; do
    open_window "$profiles/joueur$number" "$window_width,860" "$(( (number - 1) * step )),60" "$url"
    number=$(( number + 1 ))
  done
}
