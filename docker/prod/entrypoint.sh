#!/bin/sh
# Ce que le conteneur fait avant d'accepter la première requête (MVP-25, #26).
#
# L'ordre compte : on refuse de servir une installation dont les secrets sont
# restés sur les valeurs d'exemple du dépôt, puis on met le schéma à jour, et
# seulement ensuite on passe la main au serveur.
set -e

php bin/console betclash:prod:check
php bin/console doctrine:migrations:migrate --no-interaction

exec "$@"
