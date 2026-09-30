# 09 — CI/CD, environnements, déploiement

## 1. Pipeline (GitHub Actions)

Un workflow `ci.yml` sur chaque push et pull request, avec des jobs parallèles quand c'est possible :

```mermaid
flowchart LR
    subgraph fast["Rapide (~2 min)"]
        CS[php-cs-fixer<br/>--dry-run --diff]
        ST[phpstan<br/>niveau max]
        LINT[tsc --noEmit<br/>+ oxlint]
        ARCH[deptrac<br/>frontières de modules]
    end
    subgraph test["Tests (~5 min)"]
        UNIT[phpunit unit<br/>sans base]
        FUNC[phpunit functional<br/>Postgres service]
        BUILD[vite build]
    end
    CS & ST & LINT & ARCH --> UNIT & FUNC & BUILD
    UNIT & FUNC & BUILD --> DEPLOY{main ?}
    DEPLOY -- oui --> STAGING[Déploiement staging]
    STAGING -- tag v* --> PROD[Déploiement production]
```

### 1.1 Jobs

| Job | Commande | Bloque le merge ? |
|---|---|---|
| `cs` | `vendor/bin/php-cs-fixer fix --dry-run --diff` | ✔ |
| `phpstan` | `vendor/bin/phpstan analyse --memory-limit=1G` (niveau `max`, extensions symfony + doctrine, cache restauré) | ✔ |
| `deptrac` | `vendor/bin/deptrac analyse` — couches `Module\*` ne dépendent que de `Shared`, de leurs propres sous-namespaces, et de `Module\*\Event`/`Contract` des autres | ✔ |
| `ts` | `npm ci && npx tsc --noEmit && npx oxlint assets/` | ✔ |
| `unit` | `vendor/bin/phpunit --testsuite unit` | ✔ |
| `functional` | `vendor/bin/phpunit --testsuite functional` avec service Postgres 16, `dama/doctrine-test-bundle` (chaque test dans une transaction annulée) | ✔ |
| `build` | `npm run build` → artefact `public/build` | ✔ |
| `security` | `composer audit` + `npm audit --audit-level=high` | avertissement |

**Playwright n'est pas un job.** La suite de bout en bout tourne là où on code —
sur la machine du développeur et dans le conteneur de l'agent, avant le push
(`make e2e`). `ci.yml` ne la lance pas et n'aura pas de job `e2e`, ni obligatoire,
ni facultatif, ni derrière un label : un test de bout en bout qui casse doit
arrêter celui qui écrit le code, pas une pull request déjà ouverte. Ce qu'elle
laisse hors filet — le temps réel, qui demande un hub Mercure — reste couvert par
les tests fonctionnels et `SpyHub`, et se vérifie à la main à la répétition
générale (§4).

### 1.2 Conventions

- **PHP 8.3**, Composer avec `--prefer-dist`, cache de `vendor/` et `.phpstan-cache/` par hash du lockfile.
- Tous les outils sont **épinglés** dans `composer.json` / `package.json` ; Dependabot ouvre les PR de mise à jour (hebdo, groupées).
- Une PR = un sujet ; squash merge sur `main` ; messages de commit en français, à l'impératif descriptif comme sur le dépôt de la page évènement (`feat: …`, `fix: …`, `docs: …`).
- `main` est **toujours déployable**. `develop` est la branche d'intégration : les PR de
  ticket y sont fusionnées au fil de l'eau (y compris par les agents sandcastle), et
  `develop` remonte dans `main` par une PR relue.

## 2. Environnements

| Env | Où | Données | Mercure | Usage |
|---|---|---|---|---|
| `dev` | `compose.yaml` local : `php` (FrankenPHP), `postgres`, `mercure`, `mailpit` | fixtures Olympiade | conteneur | Développement |
| `test` | CI | fixtures + transactions annulées | conteneur en E2E, `SpyHub` en fonctionnel | Tests |
| `staging` | un VPS (ou Fly.io / Clever Cloud) | copie anonymisée ou fixtures | service | Répétition générale, démos, QA sur vrais téléphones |
| `prod` | même hébergeur, instance séparée | réelles | service | Le jour J |

**Hébergement conseillé** : une seule machine (2 vCPU / 4 Go) suffit largement — un conteneur **FrankenPHP** (qui embarque Caddy **et** un hub Mercure : un seul binaire, un seul port, TLS automatique) + Postgres managé ou conteneur avec sauvegardes. FrankenPHP est aussi l'image de dev, donc parité.

## 3. Déploiement

`deploy.yml`, déclenché par le succès de `ci.yml` sur `main` (staging) et par un tag `v*` (prod) :

1. Build de l'image Docker (`Dockerfile` multi-stage : `composer install --no-dev`, `vite build`, `cache:warmup`) → GHCR, taguée par SHA et par tag.
2. SSH sur la machine : `docker compose pull && docker compose up -d --no-deps app`.
3. Dans le conteneur : `bin/console doctrine:migrations:migrate --no-interaction` puis `bin/console cache:clear`.
4. Smoke test : `GET /health` (vérifie DB + hub Mercure) doit répondre 200 ; sinon rollback à l'image précédente (`docker compose up -d app@previous`).
5. Notification (Discord/Slack webhook) avec le SHA et le changelog.

Les migrations sont **additives** pendant un évènement en cours (pas de suppression de colonne le samedi). Règle : une migration destructive n'est mergée que hors période d'évènement.

Secrets (GitHub Environments, protégés pour `prod`) : `APP_SECRET`, `DATABASE_URL`, `MERCURE_JWT_SECRET`, `MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_SUBSCRIBER_JWT_KEY`, `MASTER_TOKEN_SECRET`, `MAILER_DSN`.

## 4. Le jour J : runbook

Avant :
- Gel des déploiements 48 h avant (`prod` est **verrouillé** : l'environnement GitHub exige une approbation).
- Sauvegarde Postgres complète ; `pg_dump` toutes les 15 min pendant l'évènement (cron sur la machine), copie hors machine.
- Répétition générale sur staging avec 10 vrais téléphones, une semaine avant.
- Tester le Wi-Fi de la salle et prévoir un partage de connexion de secours.

Pendant :
- Un **écran de supervision** minimal (`/e/{code}/desk` onglet « santé ») : connexions Mercure actives, dernière publication, latence DB, erreurs récentes.
- Logs en JSON (Monolog) → fichier + `docker logs`, niveau `info` pour tout ce qui touche au ledger.
- Sentry (ou équivalent) pour les exceptions, avec l'`eventId` en tag.

Après :
- Export JSON de l'évènement ([03-flow-partie.md](03-flow-partie.md) §9), archivage, levée du gel.

## 5. Qualité : réglages

### PHPStan (`phpstan.neon`)
```neon
parameters:
    level: max
    paths: [src, tests]
    symfony: { containerXmlPath: var/cache/dev/App_KernelDevDebugContainer.xml }
    doctrine: { objectManagerLoader: tests/object-manager.php }
includes:
    - vendor/phpstan/phpstan-symfony/extension.neon
    - vendor/phpstan/phpstan-doctrine/extension.neon
    - vendor/phpstan/phpstan-strict-rules/rules.neon
```

### PHP-CS-Fixer
`@Symfony`, `@Symfony:risky`, `declare_strict_types`, `final_class` (sauf entités Doctrine), `native_function_invocation`.

### Playwright (`playwright.config.ts`)

La suite vit dans `tests/e2e/` et se lance par `make e2e` — jamais en CI (§1.1).

- Trois projets, `salle` puis `partie` puis `relance`, tous sur Chromium — le seul
  navigateur de l'image. Ce qui les sépare est le moment de la partie qu'ils
  décrivent : la suite partage une seule partie, et une partie lancée fait entrer
  tout arrivant comme spectateur (doc/05-flow-invitation.md §4). `partie` déclare
  `dependencies: ['salle']`, donc la salle d'avant le lancement passe d'abord ;
  `relance` déclare `dependencies: ['partie']` et ferme la marche, parce qu'il
  archive la partie et rend un lobby — rien ne peut passer après lui (#147).
- `workers: 1`, `fullyParallel: false`, `retries: 1` : un seul serveur, une seule
  base, des limiteurs de débit partagés.
- Traces, vidéos et captures conservées sur échec, dans `test-results/`.
- `webServer` : `symfony server:start --no-tls`, en environnement **`test`**. C'est
  là que `SpyHub` remplace le hub Mercure (`config/services_test.yaml`) ; sans lui,
  la moindre entrée dans la partie publierait vers un hub absent. `MERCURE_PUBLIC_URL`
  est ramenée sur l'origine de l'application, faute de quoi le bundle Mercure refuse
  de poser son cookie d'abonnement. L'URL ne mène à rien : les écrans se rendent,
  l'`EventSource` ne reçoit jamais rien.
- `globalSetup` refait le schéma de la base de test puis lance `betclash:seed`, et
  écrit le code de partie tiré au sort dans `var/e2e/partie.json`. Les cas le
  relisent par la fixture `joinCode` : le code reste aléatoire, personne ne le devine.
- Fixtures maison : `joinCode`, `nickname` (qui change à la reprise d'un cas, les
  pseudos étant uniques par partie) et `join(pseudo, rôle)`.

**Ce qui reste hors filet** : tout ce qui n'a de sens qu'à plusieurs écrans — le
lobby qui se remplit sous les yeux, la cote qui bouge sur un autre téléphone. Il n'y
a pas de hub dans le conteneur de l'agent, et on n'en simule pas un pour faire
verdir un test. Cette couverture-là est celle des tests fonctionnels et de `SpyHub`.

### Deptrac (`deptrac.yaml`)
Couches par regex sur les namespaces : `Shared`, `Core`, `Duels`, `Teams`, `Betting`, `Games`, `Titles`, `Admin`, plus `*Event` et `*Contract` par module. Règle : `X` → `Shared`, `Core`, `Y\Event`, `Y\Contract` seulement.

## 6. Scripts

`composer.json` :
```json
"scripts": {
  "check": ["@cs", "@stan", "@test"],
  "cs": "php-cs-fixer fix --dry-run --diff",
  "cs:fix": "php-cs-fixer fix",
  "stan": "phpstan analyse",
  "deptrac": "deptrac analyse",
  "test": "phpunit",
  "test:unit": "phpunit --testsuite unit"
}
```

`package.json` porte la seule commande front du dépôt : `"e2e": "playwright test"`,
avec `@playwright/test` épinglé à la version **exacte** du Chromium de l'image (un
écart, et Playwright refuse de démarrer).

Un `Makefile` à la racine rassemble ces scripts et les gestes de la pile ; `make` seul en
affiche la liste, groupée. Il ne redéfinit aucune option : chaque cible appelle le
`composer`, le `bin/console` ou le `docker compose` correspondant.

`make dev` est la commande d'une machine neuve : `docker compose up -d --wait`,
`composer install`, `bin/console doctrine:migrations:migrate -n`,
`bin/console doctrine:database:create --env=test --if-not-exists`, puis
`bin/console betclash:seed`. Ni `npm install` ni `npm run dev` : le front passe par
AssetMapper, il n'y a pas de build, et le `package.json` de la racine ne sert qu'à
l'outillage sandcastle.

Les cibles PHP tournent sur la machine si son `php` tient le `>= 8.3` de `composer.json`,
dans le conteneur `app` sinon — `RUNNER=host|docker` force le choix. La CI, elle, appelle
les outils directement : ce qui a échoué doit se lire dans le log du job, pas derrière une
cible `make`.
