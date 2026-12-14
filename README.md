# BetClash

**BetClash turns any get-together between friends into a real tournament: duels, teams,
live odds, and a currency you can't buy. You earn it on the field.**

Multi-event web platform (Symfony 7 · Symfony UX · Mercure · PostgreSQL). First use case:
the [Olympiade de l'adresse](https://petite-olive-verte.github.io/betclash-event-olympiade-de-ladresse/),
2nd edition, October 10 & 11, 2026.

## Documentation

All the technical documentation lives in [`doc/`](doc/README.md):

| Document | Contents |
|---|---|
| [Architecture](doc/01-architecture.md) | Modular monolith, modules, layers, domain events |
| [Database](doc/02-base-de-donnees.md) | Full schema, append-only ledger, invariants |
| [Game flow](doc/03-flow-partie.md) | Event lifecycle, state machines, rounds, draft, titles |
| [User flow](doc/04-flow-utilisateurs.md) | Roles, anonymous sessions, accounts, screens |
| [Invitation flow](doc/05-flow-invitation.md) | Game code, QR, lobby, reconnection |
| [Bets & odds](doc/06-paris-et-cotes.md) | Pari-mutuel betting, odds calculation, settlement, refunds |
| [Real time](doc/07-temps-reel.md) | Mercure topics, authorization, broadcast strategy |
| [Opponent rotation](doc/08-appariement-suisse.md) | One round per game: who plays whom, and the joker |
| [CI/CD](doc/09-ci-cd.md) | GitHub Actions pipeline, environments, deployment |
| [Security & integrity](doc/10-securite.md) | Anti-cheat, authorization, audit |
| [Decisions](doc/11-decisions.md) | Architecture decision log (ADR) |
| [Glossary](doc/12-glossaire.md) | Shared vocabulary |
| [MVP plan](doc/13-tickets.md) | **What we're building now**: the Olympiade in 5–6 days, what's cut and why |
| [Design brief](doc/14-design-brief.md) | Standalone document to hand to Claude Design |
| [Mockups](doc/15-maquettes.md) | Where the Claude Design canvases live, and the design system rules |

## Running the app

```bash
make dev
```

One command on a fresh machine. It starts the Docker stack (FrankenPHP, PostgreSQL 16,
Mercure hub), installs the dependencies, runs the migrations, creates the test database and
loads the edition's data, then prints the URLs and the game code.

`make` on its own lists every target, grouped: the stack (`up`, `down`, `logs`, `shell`),
the database (`migrate`, `seed`, `db-reset`) and quality (see below).

The Makefile is only a **facade**. Each target calls the matching `composer`, `bin/console`
or `docker compose` command, and those commands still work fine by hand. `make dev` is the
same as:

```bash
docker compose up -d --wait                       # FrankenPHP, PostgreSQL 16, hub Mercure
composer install
bin/console doctrine:migrations:migrate           # le schéma
bin/console doctrine:database:create --env=test --if-not-exists
bin/console betclash:seed                         # l'évènement, son programme, ses 8 jeux
```

`betclash:seed` reads `config/betclash.yaml`, the edition's settings, and prints the game
code to put on the main screen. It is safe to rerun: if the event is already there, it
leaves it alone.

- the app: <http://localhost:8000>
- the Mercure hub: <http://localhost:3000/.well-known/mercure>
- PostgreSQL: `postgresql://betclash:betclash@127.0.0.1:5432/betclash`

The defaults in `.env` target this stack. To develop outside Docker, override
`DATABASE_URL` and `MERCURE_URL` in a `.env.local`.

**Where PHP commands run.** The Makefile decides on its own: on the host if its `php` is
8.3 or later, otherwise in the `app` container. `make` shows which at the bottom of its
help. To force it, use `make check RUNNER=host` or `RUNNER=docker`, and `PHP=<chemin>` to
point at a specific binary.

The front end goes through **AssetMapper**: no build, no `npm` on the app side. Turbo and
Stimulus are served from `assets/`.

## Testing a game with several players

```bash
make playtest                       # 5 fenêtres joueurs + la fenêtre du commissaire : 6 joueurs
make playtest joueurs=3 stade=tour1 # 3 fenêtres, partie lancée et tour 1 publié
make playtest-clean                 # supprime les profils Chrome de var/playtest/
```

The target sets up a **throwaway test game next to the Olympiade**, with the same schedule,
the same catalog and its own code. It registers an "Arbitre" who plays too, then opens the
Chrome windows: one per player, at phone size, plus the commissioner's window with
Arbitre's recovery tab and the main screen tab. Each window has **its own Chrome
profile**. Three tabs in the same Chrome share the session cookie, and you would see the
same player three times.

Two steps stay manual, because they are the ones we want to test: **registering the
players** in each window, and **taking the desk** by entering `BETCLASH_STAFF_PASSWORD` on
the Staff page. With `stade=lancee` or `stade=tour1`, the script waits for the players to
join ("4/6 joueurs…") before starting the game. Arbitre counts toward the headcount from
the start. A spectator doesn't, and the message says so.

Arbitre's recovery link is good for **ten minutes and a single use**, so confirm that tab
first. After that, rerun `make playtest`. A test game is disposable, and the previous one
stays in the database without getting in the way.

Under the hood there are two commands and a script. `betclash:playtest` creates the game
and prints the URLs, `betclash:playtest:avance` waits for the headcount and then starts the
game, and `bin/playtest` opens the windows. The script runs **on the Mac**, never in the
container. It gets the console to call through `PLAYTEST_CONSOLE`, which `make` fills in
with the detected runner. `PLAYTEST_DRY_RUN=1 bin/playtest` prints the `open` commands
instead of running them, without writing anything to disk, and `PLAYTEST_CHROME` says where
to find Chrome. Without it, the script says so and prints the URLs and the advance command
to run by hand.

### Starting from the organizer's sign-up

```bash
make playtest-organisateur            # la fenêtre de l'organisateur, puis 5 fenêtres joueurs
make playtest-organisateur joueurs=3
```

`make playtest` sets up the game for you. This one creates nothing. It opens a blank Chrome
window on `/connexion`, along with the Mailpit inbox (<http://localhost:8026>) where the
link lands, and waits. It's up to you to request the link, follow it, create the event and
go through the wizard up to "Ouvrir le lobby". The terminal shows which step the draft is
at. Once the lobby is open, the wall is added to the organizer's window and the player
windows open on the game code.

Under the hood, `betclash:playtest:attend` watches for a game created after it started,
with an organizer, and `bin/playtest-organisateur` opens the windows. The wait lasts half
an hour and can be changed with `PLAYTEST_ATTENTE` (in seconds). `PLAYTEST_DRY_RUN` and
`PLAYTEST_CHROME` work the same as for `bin/playtest`.

### The Christmas Olympiad

```bash
make playtest-noel joueurs=8              # the evening with 8 players, one window per player on their link
make console c="betclash:playtest --noel" # the evening with 20 players, no window
```

The command sets up the **Christmas Olympiad** next to the weekend Olympiad, dated today,
without opening any window:

- the four phases: Slogans, Matchs d'équipe, Vote du slogan, Cérémonie;
- the three games: Pong-œuf and Car-ton palet, played for points with bets, and the Bataille
  des ballons, last one standing, without bets;
- twenty players already placed in four named teams;
- the titles in ceremony order: Meilleur slogan, Meilleur parieur, Équipe championne,
  Gagnant des gagnants.

`--joueurs=N` sets the headcount: a multiple of 4, between 4 and 20, a quarter per team.

The test game uses the **Jeux de Noël Lyve** game mode (ADR-065). To set up the real evening,
create it in the organizer's assistant (`/evenements/nouveau`, or `bin/playtest-organisateur`)
and tick that mode: the programme, games and titles come ready, and neither the assistant, the
desk, the wall nor the phones mention duels.

It prints the URLs (wall, desk, Staff, landing page) and, for each player, their team, their
**recovery link** (ten minutes, single use: once opened, a click on « Reprendre ma place »
signs the window in) and their **recovery code**: once the link is gone, open the landing
page, type the nickname, then the code.

`make playtest-noel` (`bin/playtest-noel`) also opens the windows: the commissioner's on the
Arbitre link, the wall and Direction, then one phone window per player, opened on their link:
one click on « Reprendre ma place » in each, within ten minutes. This path doesn't print the
recovery codes; an expired link is renewed in the commissioner space, Direction, « Nouveau
lien ». `PLAYTEST_DRY_RUN`, `PLAYTEST_CHROME` and `PLAYTEST_LARGEUR` work as for
`bin/playtest`. A browser holds only one player: one private window or Chrome profile per
simulated phone. Arbitre joins as a **spectator**: they run the desk, don't vote for a slogan
and don't bet, otherwise they would enter the bettors' ranking. The wall opens on the welcome
screen and its QR code. Each run sets up a new evening; the previous one stays in the database.

### The dress rehearsal, with five real phones

`tests/Functional/RehearsalTest.php` replays the whole weekend on every `make test`:
joining, rounds, bets, score entry, closing Saturday, votes, teams, match, ceremony. It
shows that no step is missing between two phases. What it can't tell you is whether the
game **actually plays**: the lobby filling up before your eyes, the odds moving on the phone
next to yours, the screen freezing when the hub goes quiet. That takes five phones, a
projector and a real Mercure hub. That's what this checklist is for, and it's done by hand.

Before you start: `make playtest`, the wall open on the projector, the five phones on the
venue's network. Allow an hour.

| # | Who | Screen | Action | What to check |
|---|---|---|---|---|
| 1 | all 5 | phone | scan the QR on the wall, nickname + avatar, join | the wall adds each newcomer **without a reload** |
| 2 | commissioner | their phone | Staff page, password, "Entrer comme commissaire" | they keep their game: the button back to the game is there |
| 3 | commissioner | desk · Les jeux | add a game brought by a player | the sponsor sees +10 on their balance |
| 4 | commissioner | desk · Direction | "Lancer la partie" | all five phones switch to Saturday |
| 5 | commissioner | desk · Les tours | generate round 1, read the preview, publish | the wall switches to the grid on its own; "tour 1 sur 5" |
| 6 | all 5 | phone | read "ton duel" | everyone has their opponent and their place in the order; only one is the joker |
| 7 | the 4 not playing | phone | bet 10 on a duel | you can't bet on your own; the odds move **on the other phones** |
| 8 | scorekeeper | desk · Saisie | enter the legs of the current duel | the wall follows the score; the market closes at kickoff |
| 9 | all 5 | phone | check the balance and "Moi" | winnings credited at the verdict, leaderboard up to date |
| 10 | commissioner | desk · Les tours | generate and publish round 2 | same game, no list to pick again; the joker has moved to another player |
| 11 | scorekeeper | desk · Saisie | play round 2 through to the end | — |
| 12 | commissioner | desk · Les tours | publish round 3, and **don't play it** | the room bets on it |
| 13 | commissioner | desk · Direction | read the warning, then close Saturday | "2 rencontres non jouées, 2 marchés remboursés"; every bet comes back, down to the last token |
| 14 | all 5 | phone | rank three games | you can't vote for your own |
| 15 | commissioner | desk · Direction | close the vote | the count comes in; the winning game's sponsor gets +50 |
| 16 | commissioner | desk · Équipes | "Former les équipes", then place the rest | captains come from the leaderboard; "0 joueur encore sans équipe" |
| 17 | commissioner | desk · Direction, then Les tours | open the match phase, then generate and publish round 1 | nothing is set up at opening; the preview names the matches, no market opens yet |
| 18 | commissioner, then the non-players | desk · Matchs, then phone | « Ouvrir les paris au mur », then bet on the match | the wall switches to the match, « Pariez sur vos téléphones ! »; members of both sides aren't invited to |
| 19 | scorekeeper | desk · Matchs | « Fermer les paris et lancer le match », then enter the legs | the betting window closes in one tap; same screen as for duels; each winner gets their bonus |
| 20 | all 5 | phone | second vote, then close it | the sponsor of Sunday's winning game gets paid |
| 21 | commissioner | desk · Direction | open the prize-giving | the wall switches to the ceremony on its own; the winning game isn't named anywhere except in the commissioner's Cérémonie tab |
| 22 | commissioner | desk · Cérémonie | "Révéler le titre suivant", five times | one title per tap, large on the wall, with the honours list below |
| 23 | a player | phone | clear their cookies, ask the desk for a new link | they get back their duel, their bets and their tokens |

Keep an eye out the whole time for what the automated run-through can't see: **a screen
that stops moving**. Live updates go through Mercure. If a phone drops off, note when and
reload it. That's what #29 (the fallback reload) is supposed to catch.

One caveat to know before setting up Sunday: `teams.size` is 4 in
`config/betclash.yaml`, meaning **four players per team**, and the number of teams follows
from the headcount (ADR-028). With five players that makes **two teams**, one of three and
one of two. So there's only one match, and at best one person outside both sides to keep
the market going. That's enough to check the sequence, not the balance. To rehearse Sunday
for real you need eight phones. The commissioner can also change the team size from the
Les équipes section, before forming teams, without touching the file.

And with fewer than **five players**, no team forms. The section says so, and the game
stops after the duels.

## Quality

Three tools, in this order. It's also the order the CI uses (`.github/workflows/ci.yml`):

```bash
make cs        # php-cs-fixer, en lecture seule (make cs-fix pour corriger)
make stan      # phpstan niveau max — le cache:warmup préalable est fait pour vous
make test      # phpunit (make test-unit pour le domaine pur, sans base)
make check     # les trois à la suite : ce que la CI dira, avant de pousser
```

The underlying `composer cs|stan|test|check` scripts remain the source of truth for these
commands. The `make` targets only call them in the right order, with what they expect
already in place.

The `unit` suite touches neither the kernel nor the database. The `functional` suite needs
Postgres, on the `betclash_test` database. `compose.yaml` only creates `betclash`, hence
the `make db-test` that `make dev` and `make test` run for you.

## Deploying to production

The target is **a single machine**. FrankenPHP serves the app there, gets its TLS
certificate and runs the Mercure hub in the same process, next to PostgreSQL 16 and a
service that backs up the database every 15 minutes ([ADR-009](doc/11-decisions.md)). The
image is built for **arm64**, an Oracle Cloud Always Free Ampere A1 VM, and for amd64 in
case a regular VPS has to take over.

### Before the first deploy, by hand

1. A VM with a fixed public IP and **ports 80 and 443 open**. On Oracle that means the
   security list *and* the `iptables` of the Ubuntu image, which only lets 22 through.
2. The QR code's domain name (`betclash.app`, [doc/05](doc/05-flow-invitation.md) §2)
   pointed at that IP. If DNS doesn't resolve, Let's Encrypt refuses the certificate.
3. Docker and the Compose plugin installed, and the repository cloned on the machine.

### Deploying

```bash
mkdir -p backups
cp compose.prod.env.dist prod.env && $EDITOR prod.env   # tous les secrets, aucun vide
docker compose -f compose.prod.yaml --env-file prod.env up -d --build
```

`prod.env` is read by **Docker Compose**, not by Symfony. Caddy picks up `SERVER_NAME`
before PHP even starts, and a `.env.prod.local` would be baked into the image, so you
couldn't edit it on the machine. Compose refuses to start while any variable is empty.

On startup, the container runs `betclash:prod:check` and then the Doctrine migrations. It
serves **nothing** if a secret still has the repository's example value, if `APP_ENV` isn't
`prod`, if the three Mercure keys don't match, or if the assets weren't compiled into the
image. You can rerun the check at any time:

```bash
docker compose -f compose.prod.yaml --env-file prod.env exec app php bin/console betclash:prod:check
```

Updating means rebuilding: `up -d --build` rebuilds the image and reruns the migrations.
During an event, migrations must stay **additive** ([doc/09](doc/09-ci-cd.md) §3), and
deploys are frozen 48 h beforehand.

### If the certificate doesn't come through

`docker compose logs app` shows Caddy looping while trying to get the certificate. The
fallback takes two lines in `prod.env`, **without rebuilding the image**:

```
SERVER_NAME=:80
PUBLIC_ORIGIN=http://<l-ip-publique>
```

then `up -d`. The app is then served over plain HTTP. `betclash:prod:check` flags it, the
session cookie goes out without `Secure` ([doc/10](doc/10-securite.md) §1), and it needs
fixing as soon as DNS catches up.

### Backups

The `backup` service writes a `pg_dump -Fc` to `./backups` every 15 minutes and keeps only
the last 192 files, which is 48 h. A failed dump leaves **no** file and complains loudly in
`docker compose logs backup`. The service turns `unhealthy` as soon as the newest file is
more than 20 minutes old, and `docker compose ps` is enough to see it.

The files belong to `BACKUP_UID:BACKUP_GID` (1000:1000 by default, the first user on an
Ubuntu VM), so you can copy them without `sudo`. **Taking a copy off the machine is still a
step you have to do yourself** ([doc/09](doc/09-ci-cd.md) §4). An `scp` from a laptop in
the venue is enough, and it's the only protection against losing the VM itself.

### Restoring

Run this sequence as is, with the app stopped first. Otherwise `dropdb` trips over the open
connections:

```bash
docker compose -f compose.prod.yaml --env-file prod.env stop app backup
docker compose -f compose.prod.yaml --env-file prod.env exec -T database \
    dropdb -U betclash --force betclash
docker compose -f compose.prod.yaml --env-file prod.env exec -T database \
    createdb -U betclash betclash
docker compose -f compose.prod.yaml --env-file prod.env exec -T database \
    pg_restore -U betclash -d betclash < backups/<le-dump-choisi>.dump
docker compose -f compose.prod.yaml --env-file prod.env start app backup
```

You recreate the database. You do **not** restore on top of it: `pg_restore --data-only`
trips over the primary keys, and emptying the tables first is impossible because the
ledger's append-only trigger refuses `TRUNCATE` ([doc/02](doc/02-base-de-donnees.md) §7).

What a restore costs: phones keep their cookie and get their session back, **except** the
ones that joined during the lost quarter hour. Those will have to join again, which
creates a new participant credited with another 100 tokens. Linking one account to the
other doesn't exist in the MVP. What does exist is `betclash:ledger:adjust`, which lets you
set both wallets straight by hand (see below).

### Emergency commands

Four commands for what no screen can undo (MVP-26). They are meant for whoever has access
to the server, not for the desk. These are rare operations, and they don't belong behind a
button on a phone left lying on a bar.

```bash
# Annuler un duel — même réglé : reprend les gains des parieurs, rend les mises,
# reprend le gain de terrain du vainqueur, sort le duel du classement.
bin/console betclash:duel:cancel <code> <id-du-duel> --motif="Match arrangé." [--rejouer]

# Sanctionner : −3 points par défaut (la sanction de référence de l'édition),
# et des jetons si besoin. Motif et signature obligatoires.
bin/console betclash:penalty <code> <pseudo> --motif="…" --par=<pseudo> [--points=3] [--jetons=25]

# Corriger une cagnotte : une ligne de plus au livre, jamais une ligne réécrite.
bin/console betclash:ledger:adjust <code> <pseudo> <montant> --motif="…" --par=<pseudo>

# Emporter la partie : JSON complet, sans les sessions. Quel que soit son statut.
bin/console betclash:export <code> [--sortie=partie.json]
```

To prepare a game for an organizer without a browser, `betclash:event:create` makes the same
draft as the assistant's first step, for an account created if needed (#302). The organizer
picks it up in « Mes évènements »:

```bash
bin/console betclash:event:create <email> "<nom>" --debut=2026-12-15T18:00 --fin=2026-12-15T23:00 --mode=christmas_lyve [--lieu="…"]
```

The duel ID is the one in the desk URL. `betclash:duel:cancel` is **safe to rerun**: if it
stops between the cancellation and the refund, running it again finishes the job without
taking anything back twice.

## Development

The tickets in the [MVP plan](doc/13-tickets.md) are open as
[issues](https://github.com/petite-olive-verte/betclash/issues?q=is%3Aissue+is%3Aopen+label%3Amvp),
under the milestone "MVP — Olympiade de l'adresse".

[sandcastle](https://github.com/mattpocock/sandcastle) agents can pick them up one at a
time, in an isolated container (PHP 8.3 · Composer · Postgres 16 · gh):

```bash
npm install
npm run sandcastle
```

The configuration lives in `.sandcastle/`. See [`.sandcastle/README.md`](.sandcastle/README.md).
The `package.json` at the root is **only for this tooling**. The app is Symfony +
AssetMapper, and there is no front-end build.

## Status

The foundation is in place (Symfony 7.4, Postgres, Mercure, AssetMapper), and the screens
are arriving ticket by ticket. Documents 01 → 12 describe the target. The
[MVP plan](doc/13-tickets.md) describes what we build first, in a few days, to run the
Olympiade. Where the two disagree, the MVP wins until October 11, 2026.
