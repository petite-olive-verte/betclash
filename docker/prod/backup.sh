#!/bin/sh
# Sauvegarde de la base toutes les 15 minutes pendant l'évènement
# (doc/09-ci-cd.md §4, ADR-021). Un service de la pile plutôt qu'une crontab de
# la machine : une crontab est invisible du dépôt, et personne ne saurait dire
# si elle tourne encore.
#
# Trois précautions contre la sauvegarde qui ment :
#   - le dump s'écrit dans un fichier temporaire, renommé seulement en cas de
#     succès : jamais de fichier de 0 octet qui passe pour une sauvegarde ;
#   - un échec écrit sur la sortie d'erreur, donc dans `docker compose logs` ;
#   - le healthcheck du service (compose.prod.yaml) échoue si le dump le plus
#     récent a plus de 20 minutes, donc `docker compose ps` le montre.
set -eu

# Fixés ici plutôt que réglables : le quart d'heure vient de doc/09 §4, et les
# 192 fichiers en sont les 48 h. Le seuil de 20 minutes du healthcheck se lit
# contre INTERVAL — les changer l'un sans l'autre rend le service menteur.
INTERVAL=900
KEEP=192
DIRECTORY=/backups

echo "sauvegarde toutes les ${INTERVAL} s dans ${DIRECTORY}, ${KEEP} fichiers conservés"

while true; do
	# Un conteneur tué en plein dump laisse un temporaire derrière lui : il
	# n'est pas une sauvegarde, et la rétention ne le voit pas.
	rm -f "${DIRECTORY}"/betclash-*.dump.tmp

	target="${DIRECTORY}/betclash-$(date -u +%Y%m%dT%H%M%SZ).dump"

	if pg_dump --format=custom --file="${target}.tmp"; then
		mv "${target}.tmp" "${target}"
		echo "sauvegarde ${target} ($(wc -c <"${target}") octets)"
	else
		rm -f "${target}.tmp"
		echo "ERREUR : pg_dump a échoué, aucune sauvegarde écrite" >&2
	fi

	# Rétention : les KEEP dumps les plus récents, soit 48 h.
	ls -1t "${DIRECTORY}"/betclash-*.dump 2>/dev/null | tail -n "+$((KEEP + 1))" | while read -r stale; do
		rm -f "${stale}"
		echo "purge ${stale}"
	done

	sleep "${INTERVAL}"
done
