# BetClash

**BetClash transforme n'importe quelle rencontre entre amis en un vrai tournoi : des duels,
des équipes, des cotes en direct — et une monnaie qui ne s'achète pas, elle se gagne sur le
terrain.**

Plateforme web multi-évènements (Symfony 7 · Symfony UX · Mercure · PostgreSQL). Premier cas
d'usage : l'[Olympiade de l'adresse](https://petite-olive-verte.github.io/betclash-event-olympiade-de-ladresse/),
édition 2, 10 & 11 octobre 2026.

## Documentation

Toute la documentation technique vit dans [`doc/`](doc/README.md) :

| Document | Contenu |
|---|---|
| [Architecture](doc/01-architecture.md) | Monolithe modulaire, modules, couches, évènements de domaine |
| [Base de données](doc/02-base-de-donnees.md) | Schéma complet, ledger append-only, invariants |
| [Flow d'une partie](doc/03-flow-partie.md) | Cycle de vie d'un évènement, machines à états, tours, draft, titres |
| [Flow des utilisateurs](doc/04-flow-utilisateurs.md) | Rôles, sessions anonymes, comptes, écrans |
| [Flow d'invitation](doc/05-flow-invitation.md) | Code de partie, QR, lobby, reconnexion |
| [Paris & cotes](doc/06-paris-et-cotes.md) | Pari mutuel, calcul des cotes, règlement, remboursement |
| [Temps réel](doc/07-temps-reel.md) | Topics Mercure, autorisation, stratégie de diffusion |
| [Rotation des adversaires](doc/08-appariement-suisse.md) | Un tour par jeu : qui affronte qui, et le joker |
| [CI/CD](doc/09-ci-cd.md) | Pipeline GitHub Actions, environnements, déploiement |
| [Sécurité & intégrité](doc/10-securite.md) | Anti-triche, autorisations, audit |
| [Décisions](doc/11-decisions.md) | Journal des décisions d'architecture (ADR) |
| [Glossaire](doc/12-glossaire.md) | Vocabulaire partagé |
| [Plan MVP](doc/13-tickets.md) | **Ce qu'on construit maintenant** : l'Olympiade en 5–6 jours, ce qui est coupé et pourquoi |
| [Brief de design](doc/14-design-brief.md) | Document autonome à donner à Claude Design |
| [Maquettes](doc/15-maquettes.md) | Où vivent les canvas Claude Design, et les règles du design system |

## Lancer l'application

```bash
make dev
```

Une seule commande sur une machine neuve : elle démarre la pile Docker (FrankenPHP,
PostgreSQL 16, hub Mercure), installe les dépendances, applique les migrations, crée la
base de test et pose les données de l'édition — puis affiche les URL et le code de partie.

`make` seul liste toutes les cibles, groupées : la pile (`up`, `down`, `logs`, `shell`),
la base (`migrate`, `seed`, `db-reset`) et la qualité (voir plus bas).

Le Makefile n'est qu'une **façade** : chaque cible appelle le `composer`, le `bin/console`
ou le `docker compose` correspondant, et ces commandes restent parfaitement valables à la
main. `make dev` équivaut à :

```bash
docker compose up -d --wait                       # FrankenPHP, PostgreSQL 16, hub Mercure
composer install
bin/console doctrine:migrations:migrate           # le schéma
bin/console doctrine:database:create --env=test --if-not-exists
bin/console betclash:seed                         # l'évènement, son programme, ses 8 jeux
```

`betclash:seed` lit `config/betclash.yaml` — les paramètres de l'édition — et affiche le
code de partie à mettre sur l'écran maître. Elle est rejouable : si l'évènement est déjà
là, elle n'y touche pas.

- l'application : <http://localhost:8000>
- le hub Mercure : <http://localhost:3000/.well-known/mercure>
- PostgreSQL : `postgresql://betclash:betclash@127.0.0.1:5432/betclash`

Les valeurs par défaut de `.env` visent cette pile. Pour développer hors Docker, surchargez
`DATABASE_URL` et `MERCURE_URL` dans un `.env.local`.

**Où tournent les commandes PHP.** Le Makefile le décide seul : sur la machine si son `php`
est en 8.3 ou plus, dans le conteneur `app` sinon. `make` l'affiche en bas de son aide.
Pour forcer : `make check RUNNER=host` ou `RUNNER=docker`, et `PHP=<chemin>` pour désigner
un binaire précis.

Le front passe par **AssetMapper** : pas de build, pas de `npm` côté application. Turbo et
Stimulus sont servis depuis `assets/`.

## Tester une partie à plusieurs

```bash
make playtest                       # 5 fenêtres joueurs + la fenêtre du commissaire : 6 joueurs
make playtest joueurs=3 stade=tour1 # 3 fenêtres, partie lancée et tour 1 publié
make playtest-clean                 # supprime les profils Chrome de var/playtest/
```

La cible monte une **partie de test jetable, à côté de l'Olympiade** — même programme,
même catalogue, son propre code — inscrit un « Arbitre » qui joue lui aussi, puis ouvre les
fenêtres Chrome : une par joueur, au format téléphone, plus celle du commissaire avec
l'onglet de reprise d'Arbitre et l'onglet écran maître. Chaque fenêtre a **son propre
profil Chrome** : trois onglets d'un même Chrome partagent le cookie de session, et on y
verrait trois fois le même joueur.

Deux gestes restent à la main, parce que ce sont eux qu'on veut tester : **inscrire les
joueurs** dans chaque fenêtre, et **prendre le desk** en donnant `BETCLASH_STAFF_PASSWORD`
sur la page Staff. Avec `stade=lancee` ou `stade=tour1`, le script attend que les joueurs
soient entrés (« 4/6 joueurs… ») avant de lancer la partie. Arbitre compte dans
l'effectif dès la création ; un spectateur n'y compte pas, et le message le rappelle.

Le lien de reprise d'Arbitre vaut **dix minutes et un seul usage** : c'est l'onglet à
confirmer en premier. Passé ce délai, relancez `make playtest` — une partie de test est
jetable, et la précédente reste en base sans gêner.

Sous le capot, deux commandes et un script : `betclash:playtest` crée la partie et imprime
les URL, `betclash:playtest:avance` attend l'effectif puis lance, et `bin/playtest` ouvre
les fenêtres. Le script tourne **sur le Mac**, jamais dans le conteneur : il reçoit la
console à appeler par `PLAYTEST_CONSOLE`, que `make` remplit avec le runner détecté.
`PLAYTEST_DRY_RUN=1 bin/playtest` imprime les commandes `open` au lieu de les lancer, sans
rien écrire sur le disque, et `PLAYTEST_CHROME` dit où trouver Chrome — sans lui, le script
l'annonce, imprime les URL et la commande d'avancée à lancer à la main.

### Depuis l'inscription de l'organisateur

```bash
make playtest-organisateur            # la fenêtre de l'organisateur, puis 5 fenêtres joueurs
make playtest-organisateur joueurs=3
```

`make playtest` monte la partie à ta place. Celle-ci ne crée rien : elle ouvre une fenêtre
Chrome vierge sur `/connexion`, avec la boîte Mailpit (<http://localhost:8026>) où tombe le
lien, et attend. À toi de demander le lien, de le suivre, de créer l'évènement et de
dérouler l'assistant jusqu'à « Ouvrir le lobby » — le terminal dit à quelle étape en est le
brouillon. Le lobby ouvert, le mur s'ajoute à la fenêtre de l'organisateur et les fenêtres
des joueurs s'ouvrent sur le code de la partie.

Sous le capot, `betclash:playtest:attend` guette une partie née après son lancement, avec
un organisateur, et `bin/playtest-organisateur` ouvre les fenêtres. L'attente dure une
demi-heure, réglable par `PLAYTEST_ATTENTE` (en secondes) ; `PLAYTEST_DRY_RUN` et
`PLAYTEST_CHROME` valent comme pour `bin/playtest`.

### L'Olympiade de Noël

```bash
make playtest-noel joueurs=8              # la soirée à 8, une fenêtre par joueur sur son lien
make console c="betclash:playtest --noel" # la soirée à 20, sans fenêtre
```

La commande monte l'**Olympiade de Noël** à côté de l'Olympiade du week-end, datée du jour,
sans ouvrir de fenêtre :

- les quatre phases : Slogans, Matchs d'équipe, Vote du slogan, Cérémonie ;
- les trois jeux : Pong-œuf et Car-ton palet aux points avec paris, la Bataille des ballons
  au dernier survivant sans paris ;
- vingt joueurs déjà placés en quatre équipes nommées ;
- les titres dans l'ordre de la cérémonie : Meilleur slogan, Meilleur parieur, Équipe
  championne, Gagnant des gagnants.

`--joueurs=N` règle l'effectif : un multiple de 4, entre 4 et 20, un quart par équipe.

La partie de test est en mode **Jeux de Noël Lyve** (ADR-065). Pour monter la vraie soirée,
on la crée dans l'assistant (`/evenements/nouveau`, ou `bin/playtest-organisateur`) en
cochant ce mode : programme, jeux et titres arrivent réglés, et ni l'assistant, ni le desk, ni le
mur, ni les téléphones ne parlent de duels.

Elle imprime les URL (mur, desk, Staff, page d'arrivée) et, pour chaque joueur, son équipe,
son **lien de reprise** (dix minutes, une fois : ouvert, un clic sur « Reprendre ma place »
connecte la fenêtre) et son **code de reprise** : passé le lien, on ouvre la page d'arrivée,
on tape son pseudo, puis son code.

`make playtest-noel` (`bin/playtest-noel`) ouvre en plus les fenêtres : celle du commissaire
sur le lien Arbitre, le mur et la direction, puis une fenêtre téléphone par joueur, ouverte
sur son lien : un clic sur « Reprendre ma place » dans chacune, dans les dix minutes. Ce
chemin n'imprime pas les codes de reprise ; un lien expiré se refait dans l'espace
commissaire, Direction, « Nouveau lien ». `PLAYTEST_DRY_RUN`, `PLAYTEST_CHROME` et
`PLAYTEST_LARGEUR` valent comme pour `bin/playtest`. Un navigateur ne tient qu'un joueur : une fenêtre privée ou un
profil Chrome par téléphone simulé. Arbitre entre en **spectateur** : il tient le desk, ne
vote pas pour un slogan, et ne parie pas, sinon il entre au classement des parieurs. Le mur
s'ouvre sur l'accueil et son QR. Chaque lancement monte une nouvelle soirée, la précédente
reste en base.

### La répétition générale, à cinq vrais téléphones

`tests/Functional/RehearsalTest.php` rejoue le week-end entier à chaque `make test` :
entrée, tours, mises, saisie, clôture du samedi, votes, équipes, match, cérémonie. Il dit
qu'aucun geste ne manque entre deux phases. Ce qu'il ne peut pas dire, c'est si ça **se
joue** : le lobby qui se remplit sous les yeux, la cote qui bouge sur le téléphone d'à
côté, l'écran qui se fige quand le hub se tait. Ça demande cinq téléphones, un
vidéoprojecteur et un vrai hub Mercure — c'est cette check-list, et elle se tient à la
main.

Avant de commencer : `make playtest`, le mur ouvert sur le vidéoprojecteur, les
cinq téléphones sur le réseau de la salle. Comptez une heure.

| # | Qui | Écran | Le geste | Ce qu'on regarde |
|---|---|---|---|---|
| 1 | les 5 | téléphone | scanner le QR du mur, pseudo + avatar, entrer | le mur ajoute chaque arrivant **sans qu'on recharge** |
| 2 | commissaire | son téléphone | page Staff, mot de passe, « Entrer comme commissaire » | il garde sa partie : le bouton de retour vers le jeu est là |
| 3 | commissaire | desk · Les jeux | ajouter un jeu apporté par un joueur | le parrain voit +10 sur son solde |
| 4 | commissaire | desk · Direction | « Lancer la partie » | les cinq téléphones basculent sur le samedi |
| 5 | commissaire | desk · Les tours | générer le tour 1, lire l'aperçu, publier | le mur passe à la grille tout seul ; « tour 1 sur 5 » |
| 6 | les 5 | téléphone | lire « ton duel » | chacun a son adversaire et son rang de passage ; un seul est joker |
| 7 | les 4 non-joueurs | téléphone | miser 10 sur un duel | on ne peut pas miser sur le sien ; la cote bouge **sur les autres téléphones** |
| 8 | greffier | desk · Saisie | saisir les manches du duel qui passe | le mur suit le score ; le marché se ferme au coup d'envoi |
| 9 | les 5 | téléphone | regarder le solde et « Moi » | gains crédités au verdict, classement à jour |
| 10 | commissaire | desk · Les tours | générer et publier le tour 2 | même jeu, pas de liste à rechoisir ; le joker a changé de joueur |
| 11 | greffier | desk · Saisie | mener le tour 2 au bout | — |
| 12 | commissaire | desk · Les tours | publier le tour 3, et **ne pas le jouer** | la salle mise dessus |
| 13 | commissaire | desk · Direction | lire l'avertissement, puis clôturer le samedi | « 2 rencontres non jouées, 2 marchés remboursés » ; les mises reviennent au jeton près |
| 14 | les 5 | téléphone | classer trois jeux | on ne vote pas pour le sien |
| 15 | commissaire | desk · Direction | clôturer le scrutin | le dépouillement tombe ; le parrain élu touche +50 |
| 16 | commissaire | desk · Équipes | « Former les équipes », puis placer les restants | les capitaines viennent du classement ; « 0 joueur encore sans équipe » |
| 17 | commissaire | desk · Direction, puis Les tours | ouvrir la phase des matchs, puis générer et publier le tour 1 | rien ne se pose à l'ouverture ; l'aperçu nomme les matchs, aucun marché n'ouvre encore |
| 18 | commissaire, puis les non-joueurs | desk · Matchs, puis téléphone | « Ouvrir les paris au mur », puis miser sur le match | le mur passe sur le match, « Pariez sur vos téléphones ! » ; les membres des deux camps ne sont pas invités |
| 19 | greffier | desk · Matchs | « Fermer les paris et lancer le match », puis saisir les manches | le guichet ferme d'un appui ; même écran que les duels ; chaque vainqueur touche sa prime |
| 20 | les 5 | téléphone | second scrutin, puis clôture | le parrain du jeu élu du dimanche est payé |
| 21 | commissaire | desk · Direction | ouvrir la remise des prix | le mur passe seul sur la cérémonie ; le jeu élu n'est nommé nulle part, sauf dans l'onglet Cérémonie du commissaire |
| 22 | commissaire | desk · Cérémonie | « Révéler le titre suivant », cinq fois | un titre par appui, en grand sur le mur, et le palmarès dessous |
| 23 | un joueur | téléphone | vider ses cookies, redemander un lien au desk | il retrouve son duel, ses mises et ses jetons |

À surveiller pendant tout ça, et c'est ce que la traversée automatisée ne voit pas :
**un écran qui cesse de bouger**. Le direct passe par Mercure ; si un téléphone décroche,
notez à quel moment et rechargez-le — c'est ce que #29 (le rechargement de secours) doit
rattraper.

Une réserve, à connaître avant de monter le dimanche : `teams.size` vaut 4 dans
`config/betclash.yaml`, c'est-à-dire **quatre joueurs par équipe**, et le nombre d'équipes
s'en déduit de l'effectif (ADR-028). À cinq joueurs, ça fait **deux équipes**, l'une de
trois et l'autre de deux — donc un seul match, et au mieux une personne hors des deux camps
pour tenir le marché. Ça suffit à vérifier l'enchaînement, pas l'équilibre. Pour répéter le
dimanche pour de vrai, il faut huit téléphones ; le commissaire peut aussi changer la taille
depuis la section Les équipes, avant de former, sans toucher au fichier.

Et sous **cinq joueurs**, aucune équipe ne se forme : la section le dit, et la partie
s'arrête aux duels.

## Qualité

Trois outils, dans cet ordre — c'est aussi celui de la CI (`.github/workflows/ci.yml`) :

```bash
make cs        # php-cs-fixer, en lecture seule (make cs-fix pour corriger)
make stan      # phpstan niveau max — le cache:warmup préalable est fait pour vous
make test      # phpunit (make test-unit pour le domaine pur, sans base)
make check     # les trois à la suite : ce que la CI dira, avant de pousser
```

Les scripts `composer cs|stan|test|check` sous-jacents restent la source de vérité de ces
commandes ; les cibles `make` ne font que les appeler dans le bon ordre, avec ce qu'ils
supposent en place.

La suite `unit` ne touche ni au noyau ni à la base ; la suite `functional` a besoin de
Postgres, sur la base `betclash_test` — `compose.yaml` ne crée que `betclash`, d'où le
`make db-test` que `make dev` et `make test` déclenchent pour vous.

## Mise en production

La cible est **une seule machine** : FrankenPHP y sert l'application, obtient son
certificat TLS et fait tourner le hub Mercure dans le même processus, à côté d'un
PostgreSQL 16 et d'un service qui sauvegarde la base toutes les 15 minutes
([ADR-009](doc/11-decisions.md)). L'image est construite pour **arm64** — une VM Oracle
Cloud Always Free, Ampere A1 — et pour amd64, si un VPS classique doit prendre le relais.

### Avant le premier déploiement, à la main

1. Une VM avec une IP publique fixe, et **les ports 80 et 443 ouverts** — sur Oracle, la
   security list *et* l'`iptables` de l'image Ubuntu, qui ne laisse passer que 22.
2. Le nom de domaine du QR (`betclash.app`, [doc/05](doc/05-flow-invitation.md) §2) pointé
   sur cette IP. Sans DNS résolu, Let's Encrypt refuse le certificat.
3. Docker et le plugin Compose installés, et le dépôt cloné sur la machine.

### Déployer

```bash
mkdir -p backups
cp compose.prod.env.dist prod.env && $EDITOR prod.env   # tous les secrets, aucun vide
docker compose -f compose.prod.yaml --env-file prod.env up -d --build
```

`prod.env` est lu par **Docker Compose**, pas par Symfony : `SERVER_NAME` est prise par
Caddy avant même que PHP ne démarre, et un `.env.prod.local` serait cuit dans l'image, donc
inéditable depuis la machine. Compose refuse de démarrer tant qu'une variable est vide.

Au démarrage, le conteneur lance `betclash:prod:check` puis les migrations Doctrine, et ne
sert **rien** si un secret vaut encore la valeur d'exemple du dépôt, si `APP_ENV` n'est pas
`prod`, si les trois clés Mercure divergent ou si les assets n'ont pas été compilés dans
l'image. La vérification est rejouable à tout moment :

```bash
docker compose -f compose.prod.yaml --env-file prod.env exec app php bin/console betclash:prod:check
```

Mettre à jour, c'est reconstruire : `up -d --build` refait l'image et rejoue les migrations.
Pendant un évènement, les migrations doivent rester **additives** ([doc/09](doc/09-ci-cd.md)
§3), et les déploiements sont gelés 48 h avant.

### Si le certificat n'arrive pas

`docker compose logs app` montre Caddy boucler sur l'obtention du certificat. Le repli tient
en deux lignes de `prod.env`, **sans reconstruire l'image** :

```
SERVER_NAME=:80
PUBLIC_ORIGIN=http://<l-ip-publique>
```

puis `up -d`. On sert alors en clair : `betclash:prod:check` le signale, le cookie de session
part sans `Secure` ([doc/10](doc/10-securite.md) §1), et c'est à corriger dès que le DNS suit.

### Sauvegardes

Le service `backup` écrit un `pg_dump -Fc` dans `./backups` toutes les 15 minutes et ne garde
que les 192 derniers fichiers, soit 48 h. Un dump qui échoue ne laisse **aucun** fichier, crie
dans `docker compose logs backup`, et le service passe `unhealthy` dès que le plus récent a
plus de 20 minutes — `docker compose ps` suffit à le voir.

Les fichiers appartiennent à `BACKUP_UID:BACKUP_GID` (1000:1000 par défaut, le premier
utilisateur d'une VM Ubuntu) : ils se copient sans `sudo`. **Emporter une copie hors de la
machine reste un geste à faire** ([doc/09](doc/09-ci-cd.md) §4) — un `scp` depuis un poste de
la salle suffit, et c'est la seule protection contre la perte de la VM elle-même.

### Restaurer

Séquence jouée telle quelle, l'application arrêtée d'abord — sinon `dropdb` bute sur les
connexions ouvertes :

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

On recrée la base, on ne restaure **pas** par-dessus : `pg_restore --data-only` bute sur les
clés primaires, et vider d'abord est impossible — le trigger append-only du ledger refuse
`TRUNCATE` ([doc/02](doc/02-base-de-donnees.md) §7).

Ce que la restauration coûte : les téléphones gardent leur cookie et retrouvent leur session,
**sauf** ceux entrés dans le quart d'heure perdu. Ceux-là devront rejoindre à nouveau, ce qui
crée un nouveau participant recrédité de 100 jetons. Le rattachement d'un compte à l'autre
n'existe pas dans le MVP ; ce qui existe, c'est `betclash:ledger:adjust`, de quoi remettre
les deux cagnottes d'aplomb à la main (voir ci-dessous).

### Commandes de secours

Quatre commandes pour ce qu'aucun écran ne sait défaire (MVP-26). Elles s'adressent à qui a
accès au serveur, pas au desk : ce sont des manœuvres rares, et on ne les met pas au bout
d'un bouton posé sur un bar.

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

L'identifiant du duel est celui que porte l'URL du desk. `betclash:duel:cancel` est
**relançable** : si elle s'arrête entre l'annulation et le remboursement, la rejouer finit le
travail sans rien reprendre deux fois.

## Développement

Les tickets du [plan MVP](doc/13-tickets.md) sont ouverts en
[issues](https://github.com/petite-olive-verte/betclash/issues?q=is%3Aissue+is%3Aopen+label%3Amvp),
jalonnées « MVP — Olympiade de l'adresse ».

Des agents [sandcastle](https://github.com/mattpocock/sandcastle) peuvent les prendre en
charge un par un, dans un conteneur isolé (PHP 8.3 · Composer · Postgres 16 · gh) :

```bash
npm install
npm run sandcastle
```

La configuration vit dans `.sandcastle/` — voir [`.sandcastle/README.md`](.sandcastle/README.md).
Le `package.json` à la racine ne sert **qu'à cet outillage** : l'app est en Symfony +
AssetMapper, il n'y a pas de build front.

## Statut

Socle en place (Symfony 7.4, Postgres, Mercure, AssetMapper) ; les écrans arrivent ticket par
ticket. Les documents 01 → 12 décrivent la cible ; le [plan MVP](doc/13-tickets.md) décrit ce
qu'on construit d'abord, en quelques jours, pour faire tourner l'Olympiade. En cas de
divergence, le MVP gagne jusqu'au 11 octobre 2026.
