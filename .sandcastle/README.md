# Agents sandcastle sur BetClash

[sandcastle](https://github.com/mattpocock/sandcastle) fait tourner un agent Claude Code
dans un conteneur isolé. Ici il travaille depuis la branche d'intégration `develop`, où il
fusionne ses tickets **un par un, en continu, sans attendre de relecture** — et **rien de
ce qu'il produit n'atteint `main` sans qu'un humain l'ait relu**.

```bash
npm run sandcastle   # depuis `develop`, sans rien changer de branche
```

Tu restes sur `develop`. Le run, lui, sort sa propre branche — `sandcastle/atelier` —
dans un worktree sous `.sandcastle/worktrees/`, et la recale sur `origin/develop` à
chaque itération. Git refuse de sortir la même branche dans deux worktrees : c'est
précisément pour ça que le run n'en réclame pas une que tu gardes sous la main. Ton
arbre de travail n'est jamais touché.

Le seul cas que `main.mts` refuse avant de démarrer le conteneur, c'est l'hôte assis sur
`sandcastle/atelier` — elle appartient au run.

## Les branches

| Branche | Ce que c'est | Comment elle avance |
|---|---|---|
| `sandcastle/atelier` | le point de départ du run, jetable | recalée sur `origin/develop` avant chaque itération, jamais poussée |
| `<n>-mvp-XX-slug` | une issue, une branche, une PR | l'agent y committe, une fois |
| `develop` | l'intégration : ce que l'agent a produit | la fusion d'une PR d'issue, par l'agent |
| `main` | la production, branche par défaut | **toi**, quand tu fusionnes `develop` |

L'agent s'arrête à `develop`. Il y fusionne chaque PR d'issue dès qu'elle est verte, puis
enchaîne le ticket suivant : **aucune relecture ne s'intercale entre deux tickets**. Il
n'ouvre pas de PR vers `main`, ne pousse directement sur aucune des deux branches longues,
et ne pose jamais une carte en `Review`.

Il n'y a pas de branche d'attente entre `develop` et l'agent. Il y en a eu une —
`sandcastle` — et elle a été retirée : elle imposait un geste humain entre chaque lot,
alors que le point de relecture qui compte est `develop` → `main`.

Les issues, elles, ne se ferment qu'en arrivant sur `main` : GitHub n'honore les
`Closes #n` que sur la branche par défaut. D'où le `gh pr merge --squash --body
"Closes #n"` de l'agent — la mention reste dans le commit et voyage avec lui jusqu'à
`main`, où elle ferme l'issue. Une carte en **Done** avec une issue encore ouverte est
donc normale : elle dit « c'est dans `develop` », pas « c'est en production ».

## Ce qu'il fait

`main.mts` lance une **boucle simple** : à chaque itération l'agent lit les issues ouvertes
portant le label `Sandcastle`, en prend **une**, et la mène jusqu'au bout. Trois itérations
par défaut (`maxIterations`).

Une itération, vue de GitHub :

| Étape | Trace laissée |
|---|---|
| L'agent prend le ticket | la carte passe en **In Progress** sur le [tableau](https://github.com/users/petite-olive-verte/projects/5) |
| Il ouvre sa branche | `gh issue develop --base develop` → `2-mvp-01-squelette-symfony` apparaît dans l'encart « Development » de l'issue |
| Il se fait griller | un sous-agent adversarial attaque le ticket ; rien n'en sort sur GitHub, mais les décisions passent dans la spec |
| Il écrit la spec | commentaire d'issue : problème, solution, récits, décisions, **seams de test**, hors-périmètre |
| Il déclare ses angles morts | second commentaire « À trancher par un humain » — les hypothèses que `doc/` ne couvrait pas |
| Il code en TDD | rouge → vert, aux seams que la spec a nommés, une tranche verticale à la fois |
| Il se fait relire | deux sous-agents parallèles, axes **Standards** et **Spec** ; l'axe Spec peut le renvoyer coder, deux fois au plus |
| Il committe | un commit, message en français, `Closes #<numéro>` |
| Il ouvre la PR | `--base develop`, corps en `Closes #<numéro>` + le verdict des deux axes, donc PR ↔ issue liées |
| Les vérifications passent | `gh pr merge --squash` dans `develop` → carte en **Done**, et l'itération suivante démarre sur le ticket d'après |
| Elles ne passent pas | la PR reste ouverte, carte en **In pause**, le pourquoi en commentaire |
| Il est bloqué | carte en **In pause**, commentaire, et l'itération s'arrête là — le ticket suivant est pour l'itération suivante |
| **Toi**, quand ça t'arrange | tu relis `develop` et tu la fusionnes dans `main` ; les issues se ferment toutes seules |

Les issues sont la projection de [`doc/13-tickets.md`](../doc/13-tickets.md) — le plan MVP.
Elles sont ordonnées par dépendances : `MVP-01` avant `MVP-02`, etc. Le tableau de projet
en est le miroir : **c'est là qu'on lit où en est la semaine**, pas dans les logs.

### Ce qui empêche l'agent de refaire un ticket

`-linked:pr` seul **ne suffit pas**, et c'est contre-intuitif : une issue dont la PR a
été fusionnée dans `develop` reste ouverte **et redevient « sans PR liée »** aux yeux de
GitHub. Deux raisons cumulées — le lien « closed by » n'est créé que pour une PR visant
la branche par défaut (les nôtres visent `develop`), et le `--delete-branch` de la fusion
efface le lien « Development » qui restait. Vérifiable :

```bash
gh issue view 2 --json closedByPullRequestsReferences   # {"...": []} alors que #58 est fusionnée
```

Le 26 août 2026, la file proposait de nouveau MVP-01 et MVP-02 alors que les deux étaient
dans `develop` — l'agent aurait réécrit un squelette Symfony par-dessus l'existant.

Le prompt écarte donc trois ensembles, et c'est le troisième qui tient :

| Écarté | Comment |
|---|---|
| PR liée au sens GitHub | `-linked:pr` dans la recherche |
| cité par un `Closes #n` d'une PR **ouverte** | corps des PR ouvertes |
| cité par un `Closes #n` d'un commit de **`origin/develop`** | `git log origin/develop` |

Le troisième est le seul signal fiable de « c'est déjà fait ». Si aucun `Closes` n'est
trouvé (dépôt neuf), la liste d'exclusion vaut `[]` et rien n'est filtré à tort.

`prompt.md` est ce que l'agent reçoit. Il y trouve la table des documents `doc/` à lire
selon le ticket, le déroulé attendu en onze étapes, et les règles du dépôt.
**C'est le fichier à ajuster quand l'agent dérive** — pas le code.

## Les skills

Le déroulé n'est plus « code, teste, committe ». Quatre skills, commitées dans
[`.claude/skills/`](../.claude/skills/), portent chacune une étape :
`griller-le-ticket`, `rediger-la-spec`, `tdd`, `revue-de-code`. Le prompt dit
**quand** les invoquer ; elles disent **comment**.

Elles sont commitées à dessein : le conteneur bind-monte un worktree git, qui ne
contient que les fichiers suivis. Une skill non commitée n'existe pas pour l'agent.

Elles viennent des [skills de Matt Pocock](https://github.com/mattpocock/skills)
(MIT), adaptées sur un point : les originales attendent qu'un humain réponde,
valide, confirme — et le conteneur n'a personne. **La spec écrite dans l'issue tient
ce rôle.** Elle est publiée avant le premier test, elle nomme les seams, et c'est
elle que la revue finale oppose au code. Ce qu'aucune spec ne peut couvrir part dans
un commentaire « À trancher par un humain », séparé exprès — c'est celui-là que tu
lis en premier.

Le raisonnement complet est dans [`.claude/skills/README.md`](../.claude/skills/README.md).

Ça coûte : deux sous-agents pour le grill, deux pour la revue, plus les
allers-retours éventuels. Une itération est nettement plus longue qu'avant. Si un
run doit être court, baisse `maxIterations` — ne rogne pas le pipeline.

## `harness/` — le harnais, partagé avec d'autres projets

`bin/projet` et les trois hooks ne sont plus propres à BetClash : ils vivent dans
[sandcastle-harness](https://github.com/petite-olive-verte/sandcastle-harness) et sont
montés ici en subtree. Ce qui reste à BetClash est autour : `prompt.md`, `main.mts`,
`Dockerfile`, `projet.env`.

```bash
git subtree pull --prefix=.sandcastle/harness harness main --squash   # redescendre l'amont
git subtree push --prefix=.sandcastle/harness harness main            # y renvoyer une amélioration
```

Le remote s'ajoute une fois par clone :

```bash
git remote add harness https://github.com/petite-olive-verte/sandcastle-harness.git
```

Tu édites les fichiers de `harness/` là où ils sont ; c'est le `subtree push` qui décide
si l'amélioration remonte. Rien n'oblige les deux à rester alignés.

Le harnais lit sa configuration dans `.sandcastle/projet.env` — versionné, sans secret.
Ici, une seule ligne : le numéro du tableau. Le dépôt et le porteur se déduisent du dépôt
courant.

## `harness/bin/projet` — la carte du tableau

Le tableau de projet n'a pas de CLI dans `gh` pour « déplace l'issue #12 en Done » : il
faut passer par GraphQL. `bin/projet` emballe ça en une ligne, et c'est ce que le prompt
demande à l'agent d'appeler.

```bash
.sandcastle/harness/bin/projet statut 12 "In Progress"
.sandcastle/harness/bin/projet montre 12
.sandcastle/harness/bin/projet lie 12 75         # lie la PR #75 à l'issue #12
.sandcastle/harness/bin/projet colonnes          # Todo · In Progress · In pause · Done · Review
```

`lie` est là parce que GitHub ne pose pas ce lien tout seul chez nous : il n'honore les
`Closes #n` que pour une PR visant la branche par défaut, et les nôtres visent
`develop`. Une carte en `Done` ne dit alors plus *par quoi* elle a été faite. `lie`
appelle `addCloseIssueReferences`, la mutation qui remplit l'encart « Development » —
c'est le lien que GitHub aurait posé lui-même, et il survit au `--delete-branch`. La
commande est idempotente : rappelée sur un couple déjà lié, elle ne fait rien.

`statut … "Done"` retrouve la PR par la convention de branche, appelle `lie`, et assigne
l'issue au porteur du projet (`PROJET_PORTEUR`, `petite-olive-verte` par défaut) : une
carte en `Done` sans personne dessus ne dit plus à qui revient la suite.

Les colonnes, et à qui appartient chacune :

| Colonne | Qui la pose | Ce qu'elle dit |
|---|---|---|
| `Todo` | toi | le ticket attend |
| `In Progress` | l'agent | il l'a pris |
| `In pause` | l'agent | bloqué, ou PR non fusionnable |
| `Done` | l'agent | fusionné dans `develop` — l'issue reste ouverte jusqu'à `main` |
| `Review` | toi | tu as pris `develop` en relecture avant de la fusionner |

`Review` est après `Done` à dessein : les colonnes se lisent dans l'ordre du temps, et la
relecture humaine vient **après** que l'agent a fusionné dans `develop`. « Done » veut dire
« l'agent en a fini », pas « c'est en production ».

Une issue absente du tableau y est ajoutée au premier `statut` — un ticket créé après coup
n'est donc jamais perdu de vue. `montre` ne modifie rien.

Le script ne dépend que de `gh` (il utilise `gh api graphql --jq`, pas `jq`). Le projet
visé se règle par `PROJET_NUMERO`, `PROJET_PROPRIETAIRE`, `PROJET_DEPOT`.

## `harness/git-hooks/` — le flux branche → PR, en dur

Le prompt a décrit ce flux dès le départ ; l'agent en est sorti quand même. Il a
committé sur sa branche de départ, puis enchaîné le ticket suivant sur la branche du
précédent : du code sur une branche longue sans branche liée ni pull request, et un
tableau qui affichait « In Progress » sur un ticket déjà écrit.

Trois hooks git, copiés par `onSandboxReady` hors du dépôt (`$HOME/.git-hooks-betclash`,
puis `git config core.hooksPath`), rendent la dérive impossible plutôt que déconseillée.
Hors du dépôt, parce que l'agent change de branche à chaque itération : des hooks restés
dans l'arbre de travail s'évaporeraient au premier `gh issue develop` sur une base qui ne
les porte pas encore, et le garde-fou tomberait sans bruit.

| Hook | Ce qu'il refuse |
|---|---|
| `pre-commit` | un commit sur `develop`, `main`, `sandcastle/atelier`, en HEAD détachée, ou sur une branche qui ne commence pas par `<numéro>-` |
| `commit-msg` | un message qui ne cite pas le `#<numéro>` porté par le nom de la branche |
| `pre-push` | un push vers `develop` ou `main` |

D'où la convention de nom : `gh issue develop <numéro> --name <numéro>-mvp-XX-slug`.
Le numéro en tête n'est pas cosmétique, c'est la clé que lisent `commit-msg` et
`pre-commit`. C'est ce qui attrape le cas coûteux : l'agent qui passe à MVP-02 sans
quitter la branche de MVP-01 voit son `refs #3` refusé sur une branche `2-…`.

Chaque refus explique en français quoi faire à la place — le message est lu par
l'agent, pas par un humain. Le prompt lui interdit `--no-verify`.

Les hooks ne s'appliquent **que dans le conteneur** : rien n'est posé sur le dépôt de
l'hôte. Pour les essayer :

```bash
git -c core.hooksPath=.sandcastle/harness/git-hooks commit -m "…"
```

## Après un run — ce qu'il te reste à faire

L'agent a fusionné ses PR dans `origin/develop` et posé ses cartes en **Done**. Rien n'a
bougé sur `main` : c'est ton tour, quand ça t'arrange — l'agent n'attend pas après toi
pour continuer.

```bash
git fetch origin
git log --oneline origin/main..origin/develop           # ce qu'il a produit
gh pr create --base main --head develop --title "…" --body "…"
```

La file de ce qui attend ta relecture, ce sont les tickets fusionnés dans `develop` mais
pas encore sur `main` — ceux dont la carte est en **Done**. Ne la cherche pas avec
`linked:pr`, qui ne rend plus rien une fois la PR fusionnée (voir plus haut) : lis-la
dans les commits.

```bash
git fetch origin
git log origin/main..origin/develop --pretty=%B \
  | grep -oiE 'close[sd]? #[0-9]+' | sort -u        # les issues concernées
```

Tu relis, tu passes les cartes en **Review** si tu veux marquer que tu t'y es mis, puis
tu fusionnes `develop` dans `main` quand ça te va. Les `Closes #n` portés par les commits
ferment les issues en arrivant sur `main` — tu n'as rien à reposer sur le tableau.

Le worktree du conteneur est réutilisé d'un run à l'autre et avancé depuis `origin` :
pas de `merge-to-head`, donc la branche que tu as sous la main sur l'hôte n'est jamais
touchée par un run.

## L'environnement

Le `Dockerfile` étend `node:22-bookworm` avec la stack applicative :

| Outil | Version | Pourquoi |
|---|---|---|
| PHP + extensions | 8.3 (dépôt Sury) | `doc/09-ci-cd.md` §1.2 |
| Composer | dernière | dépendances |
| Symfony CLI | dernière | `symfony console`, serveur local |
| PostgreSQL | 16 (dépôt PGDG) | tests fonctionnels, triggers du ledger |
| gh | dernière | issues, branches liées, PR, tableau de projet |
| Playwright + Chromium | figée par `PLAYWRIGHT_VERSION` | tests de bout en bout, lancés avant le push — pas en CI |

**Postgres tourne dans le conteneur**, pas à côté. Le cluster est initialisé au build sous
l'utilisateur `agent` (pas de root au runtime) et démarré par le hook `onSandboxReady`.
Deux bases sont créées : `betclash` et `betclash_test`.

Le cluster n'a que le rôle `agent`, quand `.env` et `.env.test` visent le rôle `betclash`
de `compose.yaml`. `onSandboxReady` pose donc un `.env.test.local` — ignoré par git, donc
invisible pour les commits de l'agent :

```
DATABASE_URL="postgresql://agent@127.0.0.1:5432/betclash?serverVersion=16&charset=utf8"
```

**`betclash`, et non `betclash_test`**, alors que c'est bien `betclash_test` que la suite
ouvre : `config/packages/doctrine.yaml` ajoute `dbname_suffix: '_test'` en environnement
de test. Nommer la base `betclash_test` dans l'URL la ferait chercher
`betclash_test_test`, et les 72 tests fonctionnels tomberaient d'un coup. Même mécanique
que le service Postgres de `ci.yml`, et même piège.

Le même hook repasse `origin` en HTTPS et branche `gh` comme credential helper : le
conteneur n'a pas les clés SSH de l'hôte, sans quoi l'agent lirait les issues sans jamais
pouvoir pousser.

**Chromium est dans le conteneur**, et il n'y a toujours **pas** de hub Mercure. Les deux
vont ensemble et dessinent ce que les tests de bout en bout peuvent atteindre : un seul
écran à la fois — rejoindre, le lobby tel qu'il se charge, un code inconnu, le rate limit.
Les tickets temps réel (MVP-05, 06, 11, 13, 15 → 24) se vérifient en fonctionnel avec un
hub espion, et la chaîne complète à la main avec `compose.yaml` (MVP-01).

Playwright ne tourne **que là et en local, jamais en CI** : `ci.yml` garde ses quatre jobs
(cs, stan, unit, functional). Un test de bout en bout qui casse doit arrêter l'agent avant
qu'il pousse, pas rougir une PR déjà ouverte — d'où la ligne `[ -f playwright.config.ts ]
&& npx playwright test` à l'étape 5 de `prompt.md`, sur le même modèle conditionnel que
php-cs-fixer et phpstan.

La version compte : `@playwright/test` du `package.json` doit être *exactement* celle que
l'image porte, sinon « Executable doesn't exist ». Le `npm ci` d'`onSandboxReady` ne se
déclenche que si le `package.json` déclare déjà `@playwright/test` — l'itération qui l'y
ajoute installe elle-même, les suivantes trouvent le terrain prêt.

Après toute modification du `Dockerfile` :

```bash
npx @ai-hero/sandcastle docker build-image
```

## Les secrets

`.env` est **ignoré par git**. Il contient :

| Variable | D'où elle vient |
|---|---|
| `CLAUDE_CODE_OAUTH_TOKEN` | `claude setup-token` sur l'hôte |
| `GH_TOKEN` | `gh auth token` sur l'hôte — portées `repo` **et `project`** |

La portée `project` n'est pas optionnelle : sans elle l'agent code et ouvre ses PR, mais
le tableau reste figé. `.env.example` détaille les permissions d'un jeton fine-grained.

**`workflow` manque, et ça se voit sur MVP-02.** Le jeton issu de `gh auth token` ne
porte pas la portée `workflow` : GitHub refuse alors tout push qui touche à
`.github/workflows/`. L'agent a livré MVP-02 sans son `ci.yml` et a posé le fichier en
commentaire de l'issue #3 plutôt que de contourner le refus — **aucune CI ne tourne donc
sur les PR du dépôt.** Pour la débloquer :

```bash
gh auth refresh -s workflow          # puis regénérer la ligne GH_TOKEN du .env
gh auth token > /dev/null && echo ok
```

## Régler le tir

| Envie | Où |
|---|---|
| Enchaîner plus de tickets | `maxIterations` dans `main.mts` |
| Changer la branche d'intégration | `branchStrategy` dans `main.mts`, les trois hooks, et `prompt.md` |
| Remettre un point d'arrêt avant `develop` | rouvrir une branche d'attente : même triplet que ci-dessus, `develop` → la nouvelle |
| Réduire le coût d'une session | `claudeCode("claude-sonnet-5")` dans `main.mts` |
| Changer ce que l'agent lit ou vérifie | `prompt.md` |
| Changer sa méthode de conception ou de test | `.claude/skills/` — le prompt dit quand, les skills disent comment |
| Rendre la revue non bloquante | la section « Ce que la revue déclenche » de `.claude/skills/revue-de-code/SKILL.md` **et** l'étape 6 de `prompt.md` |
| Durcir le grill (panel de lentilles) | `.claude/skills/griller-le-ticket/SKILL.md` — un sous-agent par angle, au lieu d'un seul |
| Assouplir ou durcir le flux branche → PR | `harness/git-hooks/` **et** `prompt.md` — les deux disent la même chose |
| Relire chaque PR d'issue plutôt que le lot | retirer l'étape 9 de `prompt.md` — les PR restent alors ouvertes sur `develop` |
| Restreindre les tickets pris | retirer le label `Sandcastle` des issues à mettre de côté |
| Viser un autre tableau | `.sandcastle/projet.env` |
| Voir les logs d'un run | `.sandcastle/logs/` |
| « Branch 'sandcastle/atelier' is already checked out » | l'hôte est assis sur la branche du run — `git switch develop` |
| « could not lock config file .git/config » | voir ci-dessous |

### Le `.git/config` est partagé avec l'hôte

Le worktree du run n'a pas son propre `.git` : c'est un fichier qui pointe vers celui
du dépôt. **Toute écriture de `git config` depuis le conteneur atterrit dans
`/Users/…/betclash/.git/config`**, celui de la machine.

Deux conséquences, toutes deux rencontrées pour de vrai :

- `onSandboxReady` **rejoue à chaque itération**. Une écriture inconditionnelle y
  reprend le verrou `.git/config.lock` à chaque tour, en concurrence avec les
  opérations git que sandcastle mène côté hôte au même moment. C'est ce qui a tué
  l'itération 3 d'un run le 26 août 2026, après deux itérations réussies. D'où les
  `[ "$(git config --get …)" = … ] ||` dans `main.mts` : en régime établi, le hook
  n'écrit rien.
- Un `git config core.hooksPath` ordinaire y pose un chemin conteneur
  (`/home/agent/.git-hooks-betclash`) qui n'existe pas sur le Mac, et **désactive
  silencieusement les hooks côté hôte**. D'où `git config --worktree`, précédé de
  `extensions.worktreeConfig true` : le réglage va dans
  `.git/worktrees/develop/config.worktree`.

Si tu ajoutes une commande `git config` à `onSandboxReady`, rends-la conditionnelle ou
donne-lui la portée `--worktree`. Sinon le run repartira en « could not lock ».

## Ce qu'un agent ne fera pas tout seul

- **Redessiner.** Le conteneur n'a pas le MCP Claude Design. Les canvas sont commités dans
  [`design/`](../design/) et l'agent les lit — mais il ne peut pas en produire de nouveaux.
  Un écran qui n'a pas d'artboard, il l'inventera. Voir [`design/README.md`](../design/README.md)
  pour la table artboard → ticket, et [`doc/15-maquettes.md`](../doc/15-maquettes.md) pour
  les règles du système.
- **MVP-27** (#28) — la répétition avec cinq téléphones réels. Rien à automatiser : le
  label `Sandcastle` lui a été retiré.
- **MVP-25** (#26) — l'agent peut écrire le `Dockerfile` et le `compose.prod.yaml`, mais
  pas provisionner le VPS ni poser le DNS. Relis sa PR avant de la fusionner.
