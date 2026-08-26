# BetClash — les gestes courants du projet, en un seul endroit.
#
# `make` seul affiche l'aide. Chaque cible est une **façade** : elle appelle
# `composer`, `bin/console`, `docker compose` ou `npm`, et ne recopie jamais
# leurs options. Le jour où un script de `composer.json` change, ce fichier
# suit tout seul — et si les deux divergent, c'est `composer.json` qui a raison.
#
# Où tournent les commandes PHP : la détection est automatique.
#   - un `php` >= 8.3 sur le PATH  → sur la machine, comme dans le README
#   - sinon                        → dans le conteneur `app` de compose.yaml
# Forçable par `RUNNER=hote` ou `RUNNER=docker`, et `PHP=<chemin>` pour désigner
# un binaire précis : `make check PHP=$(brew --prefix php@8.4)/bin/php`.
#
# Compatible GNU Make 3.81 — celui des Mac. Rien qui demande 4.x.

.DEFAULT_GOAL := help

PHP ?= php

# Le `php` désigné tient-il la contrainte de composer.json (>= 8.3) ?
PHP_UTILISABLE := $(shell $(PHP) -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' >/dev/null 2>&1 && echo oui)

ifeq ($(PHP_UTILISABLE),oui)
RUNNER ?= hote
else
RUNNER ?= docker
endif

ifeq ($(RUNNER),docker)
COMPOSER := docker compose exec -T app composer
CONSOLE  := docker compose exec -T app php bin/console
# En mode docker, toute cible PHP exige que la pile tourne.
PILE     := _pile
else
# `composer` est un script `#!/usr/bin/env php` : le lancer par $(PHP) garantit
# qu'il s'exécute sous la bonne version, même si le PATH en expose une autre.
COMPOSER := $(PHP) $(shell command -v composer 2>/dev/null)
CONSOLE  := $(PHP) bin/console
PILE     :=
endif

# Garde-fou des cibles destructrices. `FORCE=1` la court-circuite.
confirme = @if [ "$(FORCE)" != "1" ]; then printf '%s\n' "$(1)"; printf 'Taper « oui » pour continuer : '; read reponse; [ "$$reponse" = "oui" ] || { echo "Annulé."; exit 1; }; fi

##@ Démarrage

.PHONY: help
help: ## Affiche cette aide — cible par défaut
	@awk 'BEGIN { FS = ":.*##" } \
		/^##@/ { printf "\n\033[1m%s\033[0m\n", substr($$0, 5); next } \
		/^[a-zA-Z_-]+:.*##/ { printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2 }' $(MAKEFILE_LIST)
	@printf '\n  Commandes PHP exécutées : \033[1m%s\033[0m' "$(RUNNER)"
	@if [ "$(RUNNER)" = "docker" ]; then printf ' (aucun php >= 8.3 sur le PATH)'; fi
	@printf '\n\n'

.PHONY: dev
dev: ## Machine neuve : pile, dépendances, schéma, données — puis les URL
	@$(MAKE) --no-print-directory up
	@$(MAKE) --no-print-directory install
	@$(MAKE) --no-print-directory migrate
	@$(MAKE) --no-print-directory db-test
	@$(MAKE) --no-print-directory seed
	@$(MAKE) --no-print-directory _urls

.PHONY: install
install: $(PILE) ## Installe les dépendances PHP (composer install)
	$(COMPOSER) install

##@ Pile de développement

.PHONY: up
up: ## Démarre FrankenPHP, PostgreSQL et le hub Mercure, et attend qu'ils soient sains
	docker compose up -d --wait

.PHONY: down
down: ## Arrête la pile — les volumes, donc la base, sont conservés
	docker compose down

.PHONY: ps
ps: ## Affiche l'état des trois services
	docker compose ps

.PHONY: logs
logs: ## Suit les logs — un service au choix : make logs s=mercure
	docker compose logs -f $(s)

.PHONY: shell
shell: ## Ouvre un shell dans le conteneur applicatif
	docker compose exec app bash

.PHONY: nuke
nuke: ## Arrête la pile ET DÉTRUIT ses volumes — la base de développement avec
	$(call confirme,« make nuke » supprime les volumes Docker : la base de développement sera perdue.)
	docker compose down -v

##@ Base de données

.PHONY: migrate
migrate: $(PILE) ## Applique les migrations Doctrine en attente
	$(CONSOLE) doctrine:migrations:migrate --no-interaction

.PHONY: seed
seed: $(PILE) ## Crée l'évènement, son programme et ses jeux — rejouable, affiche le code de partie
	$(CONSOLE) betclash:seed

.PHONY: db-test
db-test: $(PILE) ## Crée la base de la suite fonctionnelle si elle manque (betclash_test)
	$(CONSOLE) doctrine:database:create --env=test --if-not-exists

.PHONY: db-reset
db-reset: $(PILE) ## Repart d'une base de développement vide : drop, create, migrate, seed
	$(call confirme,« make db-reset » supprime la base de développement et ses données.)
	$(CONSOLE) doctrine:database:drop --force --if-exists
	$(CONSOLE) doctrine:database:create
	@$(MAKE) --no-print-directory migrate
	@$(MAKE) --no-print-directory seed

##@ Qualité — les quatre jobs de .github/workflows/ci.yml

.PHONY: cs
cs: $(PILE) ## Style : php-cs-fixer en lecture seule
	$(COMPOSER) cs

.PHONY: cs-fix
cs-fix: $(PILE) ## Style : corrige ce que « make cs » signale
	$(COMPOSER) cs:fix

.PHONY: stan
stan: $(PILE) ## Analyse statique : phpstan niveau max
	$(CONSOLE) cache:warmup --env=dev
	$(COMPOSER) stan

.PHONY: test
test: db-test ## Toute la suite de tests — les deux suites
	$(COMPOSER) test

.PHONY: test-unit
test-unit: $(PILE) ## Tests du domaine pur — ni noyau, ni base
	$(COMPOSER) test:unit

.PHONY: test-functional
test-functional: db-test ## Tests fonctionnels — Postgres requis, base de test créée au besoin
	$(COMPOSER) test:functional

.PHONY: check
check: cs stan test ## Ce que la CI dira, avant de pousser : style, types, tests

##@ Divers

.PHONY: console
console: $(PILE) ## Passe-plat vers bin/console : make console c="debug:router"
	$(CONSOLE) $(c)

.PHONY: cache
cache: $(PILE) ## Vide le cache Symfony
	$(CONSOLE) cache:clear

.PHONY: sandcastle
sandcastle: ## Lance un agent sandcastle sur le prochain ticket (.sandcastle/README.md)
	npm run sandcastle

# Cibles internes : le préfixe « _ » les tient hors de l'aide.

.PHONY: _pile
_pile:
	@docker compose ps --services --filter status=running 2>/dev/null | grep -qx app || { \
		echo "Les commandes PHP passent par le conteneur, et la pile n'est pas démarrée."; \
		echo "Lance d'abord : make up"; \
		exit 1; }

.PHONY: _urls
_urls:
	@printf '\n\033[1mBetClash est prêt.\033[0m\n'
	@printf '  application   http://localhost:8000\n'
	@printf '  hub Mercure   http://localhost:3000/.well-known/mercure\n'
	@printf '  PostgreSQL    postgresql://betclash:betclash@127.0.0.1:5432/betclash\n'
	@printf '\n  Le code de partie est celui affiché par « make seed » ci-dessus.\n\n'
