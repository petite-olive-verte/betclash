import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { run, claudeCode } from "@ai-hero/sandcastle";
import { docker } from "@ai-hero/sandcastle/sandboxes/docker";

// Sandcastle ne découvre l'absence de jeton qu'une fois le conteneur démarré, et
// l'erreur qui remonte alors est « Not logged in · Please run /login » — peu parlante.
// On vérifie ici, avant de payer le démarrage du sandbox.
function verifieLesSecrets() {
  let env = "";
  try {
    env = readFileSync(new URL(".env", import.meta.url), "utf8");
  } catch {
    throw new Error(
      ".sandcastle/.env est absent.\n" +
        "  cp .sandcastle/.env.example .sandcastle/.env, puis remplis-le.",
    );
  }
  const lu = (cle: string) =>
    (env.match(new RegExp(`^${cle}=(.*)$`, "m"))?.[1] ?? "").trim();

  if (!lu("CLAUDE_CODE_OAUTH_TOKEN") && !lu("ANTHROPIC_API_KEY") && !process.env.ANTHROPIC_API_KEY) {
    throw new Error(
      "CLAUDE_CODE_OAUTH_TOKEN est vide dans .sandcastle/.env.\n" +
        "  Lance `claude setup-token` dans un terminal, puis colle le jeton sur cette ligne.\n" +
        "  (Ou renseigne ANTHROPIC_API_KEY pour passer par une clé API.)",
    );
  }
  if (!lu("GH_TOKEN") && !process.env.GH_TOKEN) {
    throw new Error(
      "GH_TOKEN est vide dans .sandcastle/.env — l'agent ne pourra pas lire les issues.\n" +
        "  gh auth token >> la ligne GH_TOKEN=",
    );
  }
}

// La branche d'atelier du run : celle que sandcastle sort dans son worktree, et
// dont l'agent tire ses branches d'issue. Ce n'est pas `develop`, et c'est le
// point : git refuse de sortir la même branche dans deux worktrees à la fois, et
// `develop` est la branche où l'humain vit. Elle n'est jamais poussée, jamais
// committée — les hooks refusent un commit qui n'est pas sur une branche d'issue.
const BRANCHE_ATELIER = "sandcastle/atelier";

// Le seul cas qui reste interdit : l'hôte assis sur la branche d'atelier. Le run
// échouerait alors après avoir démarré le sandbox, sur un message en anglais qui
// parle de HEAD ambiguë. On le dit ici, avant.
function verifieLaBrancheHote() {
  let branche = "";
  try {
    branche = execFileSync("git", ["branch", "--show-current"], {
      encoding: "utf8",
    }).trim();
  } catch {
    return; // pas un dépôt git : sandcastle le dira mieux que nous
  }

  if (branche === BRANCHE_ATELIER) {
    throw new Error(
      `L'hôte est sur \`${BRANCHE_ATELIER}\`, la branche que le run sort dans son worktree.\n` +
        "  git switch develop   (puis relance)\n" +
        "  Cette branche-là appartient au run ; la tienne est `develop`.",
    );
  }
}

verifieLesSecrets();
verifieLaBrancheHote();

// Boucle simple : un agent prend les issues « Sandcastle » ouvertes une par une.
// Lancer avec : npm run sandcastle
//
// Pour chacune il ouvre une branche liée à l'issue (`gh issue develop`), y committe,
// pousse une PR qui porte « Closes #n » vers `develop`, et la fusionne si les
// vérifications passent. Comme le ferait un humain : une issue, une branche, une PR.
//
// Les branches, de la plus exposée à la moins relue :
//
//   main    ← la production, branche par défaut. Ne bouge que par une fusion de
//             `develop`, et cette fusion-là est le geste d'un humain.
//   develop ← l'intégration : ce que l'agent a produit. N'avance que par la fusion
//             d'une PR d'issue, jamais par un push direct. C'est la branche que
//             l'humain garde sous la main ; le run ne la sort jamais.
//   <n>-mvp-XX-slug ← une issue, une branche, une PR.
//   sandcastle/atelier ← le point de départ du run, jetable et local.

await run({
  // Nom du run, préfixe des lignes de log.
  name: "worker",

  // Conteneur isolé (voir Dockerfile).
  sandbox: docker(),

  // claude-sonnet-5 est le repli économique si opus coûte trop cher sur une session.
  agent: claudeCode("claude-opus-5"),

  // Les expressions !`…` du prompt sont évaluées dans le conteneur au début de
  // chaque itération : l'agent voit toujours l'état frais du dépôt et des issues.
  promptFile: "./.sandcastle/prompt.md",

  // Une itération = une issue. Monter ce nombre pour enchaîner plus de tickets.
  maxIterations: 3,

  // Le run sort sa propre branche d'atelier, calée sur `origin/develop`. L'agent
  // n'y committe jamais : il en tire une branche par issue, et c'est la fusion de
  // la PR qui fait avancer `develop` — côté GitHub, jamais par un push local.
  //
  // Pourquoi une branche à part plutôt que `develop` : git refuse de sortir la
  // même branche dans deux worktrees, et `develop` est la branche que l'humain
  // garde sous la main. Le run qui la réclamait obligeait à s'en écarter pour
  // lancer un tour.
  //
  // `baseBranch` ne sert qu'à la création — ensuite la branche dérive. C'est
  // `onSandboxReady` qui la recale sur `origin/develop` à chaque itération.
  //
  // Pas de `merge-to-head` : il ramènerait le travail sur la branche que l'hôte a
  // sous la main, sans relecture ni PR.
  branchStrategy: { type: "branch", branch: BRANCHE_ATELIER, baseBranch: "origin/develop" },

  hooks: {
    sandbox: {
      // Joué une fois, après la synchro du dépôt et avant le démarrage de l'agent.
      onSandboxReady: [
        // Le conteneur n'a pas les clés SSH de l'hôte : on repasse `origin` en
        // HTTPS et on laisse `gh` servir de credential helper avec GH_TOKEN.
        // Sans ça l'agent peut lire les issues mais ne peut rien pousser.
        //
        // L'écriture est **conditionnelle**, et ce n'est pas une coquetterie :
        // ce hook rejoue à chaque itération, et le worktree du run partage son
        // `.git/config` avec le dépôt de l'hôte. Un `set-url` inconditionnel
        // reprend le verrou `.git/config.lock` à chaque tour, en concurrence
        // avec les opérations git que sandcastle mène côté hôte au même moment
        // — d'où le « could not lock config file » qui a tué l'itération 3.
        // En régime établi l'URL est déjà la bonne : on n'écrit rien.
        {
          command: [
            "set -e",
            "url=https://github.com/petite-olive-verte/betclash.git",
            '[ "$(git config --get remote.origin.url)" = "$url" ] || git remote set-url origin "$url"',
            "gh auth setup-git",
            "git fetch origin",
          ].join("\n"),
        },
        // La branche d'atelier est jetable : on la recale sur `origin/develop` à
        // chaque itération, sinon elle reste au commit de sa création et les
        // expressions !`…` du prompt montrent à l'agent un dépôt périmé.
        //
        // Deux gardes, et elles comptent : on ne recale que si le worktree est
        // *sur* la branche d'atelier et *propre*. Une itération interrompue laisse
        // le worktree sur sa branche d'issue, avec du travail à reprendre — le
        // prompt sait le faire, et un `reset --hard` le détruirait.
        {
          command: [
            "set -e",
            `atelier=${JSON.stringify(BRANCHE_ATELIER)}`,
            'if [ "$(git symbolic-ref --quiet --short HEAD || true)" = "$atelier" ] \\',
            "   && git diff --quiet && git diff --cached --quiet; then",
            '  git reset --hard origin/develop && echo "$atelier recalée sur origin/develop"',
            "else",
            '  echo "worktree laissé tel quel : $(git symbolic-ref --quiet --short HEAD || echo HEAD détachée)"',
            "fi",
          ].join("\n"),
        },
        // Une identité, sinon `git commit` refuse. On ne touche à rien si le
        // dépôt en a déjà une.
        {
          command:
            'git config user.email >/dev/null 2>&1 || git config user.email "sandcastle@betclash.local"; git config user.name >/dev/null 2>&1 || git config user.name "Sandcastle"; true',
        },
        // Les garde-fous du flux branche → PR. L'agent a dérivé plusieurs fois
        // (commits sur sa branche de départ, tickets enchaînés sur la branche
        // du précédent) : ces hooks refusent un commit hors branche d'issue,
        // un message qui cite une autre issue que celle de la branche, et tout
        // push direct sur `develop` ou `main`. Cf. .sandcastle/harness/git-hooks/.
        //
        // On les copie **hors du dépôt** avant de brancher `core.hooksPath`
        // dessus : l'agent change de branche à chaque itération, et des hooks
        // restés dans l'arbre de travail disparaîtraient silencieusement au
        // premier `gh issue develop` sur une base qui ne les porte pas encore.
        // Le garde-fou ne doit pas dépendre de la branche qu'il surveille.
        //
        // La portée compte : le worktree du run partage son `.git/config` avec
        // le dépôt de l'hôte. Un `git config core.hooksPath` ordinaire y écrit
        // un chemin conteneur (`/home/agent/…`) qui n'existe pas sur le Mac, et
        // désactive silencieusement les hooks côté hôte. D'où `--worktree`, qui
        // range le réglage dans .git/worktrees/<run>/config.worktree.
        {
          command: [
            // `set -e` : une copie ratée doit arrêter le run, pas laisser
            // l'agent tourner sans garde-fou.
            "set -e",
            'mkdir -p "$HOME/.git-hooks-betclash"',
            'cp .sandcastle/harness/git-hooks/* "$HOME/.git-hooks-betclash/"',
            'chmod +x "$HOME/.git-hooks-betclash"/*',
            // Conditionnel pour la même raison que le `set-url` ci-dessus :
            // c'est une écriture dans le `.git/config` partagé avec l'hôte, et
            // ce hook rejoue à chaque itération. Une fois posée, on n'y touche
            // plus. Sur un git trop ancien pour `--worktree`, on retombe sur la
            // portée locale : le garde-fou prime sur la propreté de la config.
            '[ "$(git config --get extensions.worktreeConfig)" = "true" ] || git config extensions.worktreeConfig true || true',
            '{ git config --worktree core.hooksPath "$HOME/.git-hooks-betclash" ' +
              '|| git config core.hooksPath "$HOME/.git-hooks-betclash"; }',
            // Vérification franche : mieux vaut échouer ici que découvrir un
            // commit posé directement sur `develop`.
            'test "$(git rev-parse --git-path hooks)" = "$HOME/.git-hooks-betclash"',
          ].join("\n"),
        },
        // Postgres local : le cluster est initialisé au build de l'image, sous
        // l'utilisateur agent. Les tests fonctionnels ont donc une vraie base
        // (triggers du ledger, contraintes) sans service externe.
        // Chemin absolu : pg_ctl n'est pas dans /usr/bin sur Debian.
        {
          command:
            "/usr/lib/postgresql/16/bin/pg_ctl -D /home/agent/pgdata status >/dev/null 2>&1 " +
            "|| /usr/lib/postgresql/16/bin/pg_ctl -D /home/agent/pgdata -l /tmp/postgres.log -w start",
        },
        {
          command:
            "createdb -h 127.0.0.1 -U agent betclash 2>/dev/null; createdb -h 127.0.0.1 -U agent betclash_test 2>/dev/null; true",
        },
        // L'URL de la base de test, posée là où git ne la verra pas.
        //
        // Le cluster du conteneur n'a que le rôle `agent` ; `.env.test` vise le rôle
        // `betclash` de `compose.yaml`, qui n'existe pas ici. Sans ce fichier, l'agent
        // doit deviner — et la seule fois où il s'en est sorti, c'est en le créant
        // lui-même.
        //
        // `betclash` et non `betclash_test`, bien que ce soit `betclash_test` que la
        // suite ouvre : `doctrine.yaml` ajoute `dbname_suffix: '_test'` en environnement
        // de test. L'URL qui nomme déjà la base `betclash_test` fait chercher
        // `betclash_test_test` et fait tomber toute la suite fonctionnelle.
        //
        // On n'écrase pas un fichier existant : l'agent ou l'humain peut avoir une
        // raison d'y mettre autre chose.
        {
          command: [
            "set -e",
            "if [ -f .env.test ] && [ ! -f .env.test.local ]; then",
            "  echo 'DATABASE_URL=\"postgresql://agent@127.0.0.1:5432/betclash?serverVersion=16&charset=utf8\"' > .env.test.local",
            "  echo '.env.test.local posé'",
            "fi",
          ].join("\n"),
        },
        // Tant que le squelette Symfony n'existe pas (MVP-01), il n'y a rien à installer.
        {
          command:
            "if [ -f composer.json ]; then composer install --no-interaction --prefer-dist; else echo 'pas encore de composer.json — MVP-01 le crée'; fi",
        },
        // Les dépendances npm, **seulement si le dépôt déclare Playwright**. Le
        // `package.json` de la racine n'est que l'outillage de dev (sandcastle,
        // tsx) : l'installer dans le conteneur ne sert à rien tant qu'il n'y a
        // pas de test de bout en bout à lancer. Chromium, lui, est dans l'image.
        //
        // Ce hook rejoue avant chaque itération, donc l'itération qui *ajoute*
        // `@playwright/test` au `package.json` ne l'a pas encore vu passer :
        // c'est à l'agent d'installer lui-même ce tour-là (`prompt.md` le lui
        // dit), et le hook prend le relais aux itérations suivantes.
        {
          command: [
            "set -e",
            'if [ -f package-lock.json ] && grep -q \'"@playwright/test"\' package.json; then',
            "  npm ci",
            "else",
            "  echo 'pas de @playwright/test dans package.json — rien à installer côté npm'",
            "fi",
          ].join("\n"),
        },
      ],
    },
  },
});
