# 08 — La rotation des adversaires

> Le nom du fichier reste `08-appariement-suisse.md` : des dizaines de docblocks et deux README le citent, et renommer coûterait plus que ça ne dirait. Le système suisse, lui, a quitté le module Duels (#123).

## 1. Le problème

**Un tour = un jeu** (#99), et **un jeu = un tour** (#133). Le desk choisit un jeu parmi ceux que personne n'a encore joués, chaque joueur y joue **un seul duel**, et le tour publié consomme son jeu : le suivant se joue sur une autre épreuve. Les duels d'un tour s'enchaînent sur le terrain, l'un après l'autre (ADR-018).

D'un jeu au suivant, on **préfère** donner à chaque joueur un adversaire qu'il n'a pas encore rencontré. C'est une préférence, pas une interdiction, et elle se sert par la **rotation** du cercle : le cran avance d'un tour à l'autre, et le cercle finit par revenir à son point de départ si le catalogue est plus long que lui.

L'appariement n'a donc rien à trancher : la liste des tours est entièrement déterminée par l'effectif et par le rang du tour. Il n'y a pas de contrainte de niveau, pas d'historique à consulter pour choisir, pas d'échec possible.

1. **Nombre de tours** : autant que le catalogue compte de jeux de duel. Moins de deux joueurs : aucun tour.
2. **Un adversaire nouveau à chaque jeu**, tant que le catalogue ne dépasse pas le cercle — N−1 tours à effectif pair, N à effectif impair. Au-delà, la rotation boucle et la revanche est **déclarée**.
3. Effectif impair → le joueur sans adversaire affronte un **joker** : un duel qui prend sa place dans la file et ne compte pour rien.

Le rang ne pilote rien. C'est un gain : le commissaire qui recharge sa page ne voit pas les duels bouger parce qu'un verdict vient de tomber ailleurs.

## 2. Entrées

```php
PlayerRoundRobin::of(array $playerIds): list<Pairing>
PlayerRoundRobin::round(array $playerIds, int $index, array $pastOpponents = [], array $pastJokers = []): Pairing
PlayerRoundRobin::circleLength(int $players): int
```

`$playerIds` est l'**ordre d'arrivée** des joueurs actifs, celui que `ParticipantRepository::players()` rend déjà (`joinedAt`, puis identifiant). Pas de seed, pas de classement, pas de tirage : même effectif, même ordre, même rotation.

`$index` est le rang du tour dans la **partie**, à partir de 0 : c'est le nombre de tours déjà publiés, tous jeux et tous statuts confondus. Il n'est pas borné — au-delà de la longueur du cercle, la rotation **boucle**, et c'est le domaine qui porte ce modulo parce qu'il est seul à connaître cette longueur.

`$pastOpponents` dit qui s'est déjà rencontré **dans la partie**, et `$pastJokers` qui a déjà tenu un joker. Ni l'un ni l'autre ne sert à choisir : ils servent à **déclarer** (§4).

Ce que la rotation **ne** reçoit pas : le catalogue, ni le classement. Le jeu du tour arrive par `GenerateRound`, qui le tient d'`UnplayedGames` — le jeu que le desk vient de choisir, sinon le premier de ceux qui restent — et `PublishRound` le copie sur chaque duel.

## 3. Algorithme — la méthode du cercle

C'est celle que `Teams\Domain\RoundRobin` déroule déjà pour les équipes le dimanche (doc/03-flow-partie.md §6), appliquée aux joueurs.

```
of(players):
    if |players| < 2: return []
    circle ← players
    if |circle| impair: circle ← circle + [place vide]
    for round in 0 .. |circle| − 2:
        for seat in 0 .. |circle| / 2 − 1:
            duel(circle[seat], circle[|circle| − 1 − seat], position = seat + 1)
        circle ← [circle[0], dernier(circle), …reste(circle)]   # la première place est figée

round(players, index):
    rounds ← of(players)
    return rounds[index mod |rounds|]        # le cercle boucle : le catalogue peut le dépasser
```

- La **position** d'un duel est son rang dans le cercle, de 1 à n, **joker compris**. Elle n'est pas opposable — le greffier saisit dans l'ordre qu'il veut — c'est l'ordre annoncé à la salle, et celui de la grille.
- La place vide d'un effectif impair **n'omet pas** le match, contrairement au round-robin des équipes : elle donne un joker. Divergence délibérée (#123) — les deux implémentations ne se fusionnent pas sans y repenser.
- Un produit croisé naïf servirait « chaque paire une fois » en enchaînant trois duels au premier joueur. Le cercle fait jouer tout le monde à intervalles réguliers : c'est pour ça qu'il est déroulé **à la main** dans le premier test.
- Aucun retour arrière, aucun échec : la rotation aboutit toujours. `PairingImpossible` a disparu avec le système suisse.
- Trois refus lisibles seulement : un rang négatif, un effectif de moins de deux joueurs — c'est cette garde qui évite le modulo par zéro — et un effectif qui nomme deux fois le même joueur.

## 4. Relaxation

L'échelle a deux crans, et on **les dit** au commissaire :

1. Autoriser un **rematch** — deux joueurs qui se sont déjà rencontrés dans la partie (`rematch`).
2. Autoriser un **joker repris** — un joueur qui tient le joker une deuxième fois (`repeated_joker`).

Les deux naissent de la même cause : un catalogue plus long que le cercle, ou un cercle qui change de taille. Quand le catalogue boucle, le tour suivant rejoue un appariement déjà vu ; quand un forfait ou un retardataire change l'effectif, le cran retombe ailleurs et une paire peut revenir. `PlayerRoundRobin::round()` compare à `$pastOpponents` et `$pastJokers`, marque le duel, et l'aperçu liste ce qui a été relâché (« 2 duels entre joueurs qui se sont déjà rencontrés », « 1 joueur reprend le joker »). Chaque duel garde la liste de ses relaxations en base, dans `duel_duel.relaxations` : une liste, et non un drapeau, et c'est ce qui a permis au second cran d'arriver sans migration.

Un duel ne porte jamais les deux : un joker n'a pas d'adversaire.

## 5. Sorties

```php
final readonly class Pairing
{
    /** @var list<PairedDuel{a, b: ?string, position, relaxations: list<Relaxation>}> */
    public array $duels;
    /** @var list<string> avertissements lisibles */
    public array $warnings;
}
```

Le joker n'est pas à part : c'est un duel de la liste, à camp B nul, avec sa position. L'ancien exempt, lui, vivait hors de la file.

`Duels\Service\GenerateRound` demande son tour à `PlayerRoundRobin` et rend un `RoundPreview` qui porte **le jeu du tour** et l'appariement ; l'aperçu vit dans la session du desk. Il n'annonce pas de rang : un jeu donnant un tour, « tour 1 sur 1 » n'apprendrait rien. `PublishRound` écrit le tour — son jeu — et ses duels — le même jeu, copié, leur position et leurs relaxations. Entre les deux, le commissaire relit.

## 6. Points de décision

- **Le tour courant.** Le tour n de la partie est l'index `n−1 mod |cercle|` du cercle recalculé sur l'effectif **du moment**. Un tour publié consomme son jeu, définitivement, même si tous ses duels finissent annulés (ADR-018) : à un tour par jeu, le samedi n'a **aucune marge**, et un tour vidé par une clôture de phase ou par un forfait coûte un jeu que rien ne rend.
- **Le catalogue plus long que le cercle.** À l'Olympiade — 24 joueurs, 8 jeux — le cercle compte 23 tours et ne boucle jamais. Sur une petite partie, il boucle, et chaque duel du tour bouclé porte sa revanche. C'est permis par la règle, jamais silencieux.
- **Les jokers ne se répartissent pas également.** À effectif impair N et G jeux, la charge n'est égale que si G est un multiple de N. Si `G < N`, G joueurs tiennent un joker et les `N − G` autres n'en tiennent aucun — ces derniers jouent un duel **compté** de plus. Si `G > N` sans être multiple, `G mod N` joueurs en reprennent un second, et le duel le déclare. L'équilibrer demanderait de choisir qui saute son tour de joker, ce que personne n'a tranché : la conséquence est assumée, pas corrigée (ADR-025).
- **Le choix du jeu.** Le desk le choisit à chaque tour, parmi ceux qu'aucun tour ne porte. Un formulaire qui ne nomme pas de jeu demande le premier de la liste. Un jeu déjà joué est refusé avec sa raison, et l'unique `(event_id, game_id)` tient la course en base.
- **Publication tour par tour.** La rotation est connue d'avance, mais on ne la publie pas d'un bloc : la fenêtre de paris est la file des duels d'**un** tour (doc/03-flow-partie.md §4), le mur et l'écran « ton duel » élisent sur le tour le plus récent (ADR-020 §3), et l'effectif du moment s'absorbe au lieu d'être figé dans un calendrier que le premier forfait périmerait. Le chevauchement qu'ADR-018 autorise reste autorisé : le commissaire peut publier le tour n+1 pendant que le n se joue.
- **Le joker.** Un duel à camp B nul, avec sa position et le jeu du tour, dans l'état terminal `joker`. Aucune manche ne s'y saisit, donc aucun verdict, aucun point, aucune prime, aucune écriture au livre ; aucun marché, puisque la publication n'annonce qu'un duel à deux camps ; aucun Buchholz, le joker n'étant pas un adversaire. Le tour se clôt quand même : l'état compte comme joué dans « plus rien à jouer ». Le **mur ne projette pas** un joker — sans adversaire, sans score, sans cote, la grande carte n'a rien à montrer — mais il reste dans la grille, à son passage.
- **Départage du classement** : points → Buchholz (somme des points des adversaires rencontrés) → différence de manches → confrontation directe. Inchangé : le classement individuel n'est pas le sujet de #133.
- **Forfaits** : un participant `withdrawn` n'est plus apparié, et son duel en cours est `cancelled` (remboursement). On ne lui fabrique pas de joker : l'adversaire se retrouve simplement sans duel ce tour-ci, et le tour suivant se recompose sans lui.
- **Retardataires** promus joueurs : ils entrent au cercle du tour suivant, qui change alors de taille.

## 7. Tests

Unitaires, sans base, sur `Duels\Domain\PlayerRoundRobin` :

| Test | Propriété |
|---|---|
| Quatre joueurs | Trois tours de deux duels, le cercle déroulé **à la main** |
| Neuf joueurs | Chaque paire une fois, tout le monde servi à chaque tour, positions 1..n sans trou |
| Effectif impair | Un joker par tour, et un par joueur sur un cercle entier |
| Deux joueurs, puis moins | Un tour d'un duel ; en dessous, aucun tour |
| Catalogue plus long que le cercle | La rotation boucle, et le tour bouclé est celui du début |
| Adversaire déjà rencontré | Le rematch est relâché **et** déclaré, jamais silencieux |
| Joker déjà tenu | La reprise est relâchée **et** déclarée ; un premier joker ne relâche rien |
| Même effectif, même ordre | Reproductibilité, sans seed |
| Rang négatif, effectif trop court, joueur nommé deux fois | Refus lisible |

Un **simulateur** (`bin/console betclash:simulate --players=10 --games=8`) pose la journée sur le papier avant le jour J : un tour par jeu, leurs passages, leurs jokers, les revanches que le bouclage produit, et l'arithmétique du samedi. Il ne connaît ni base ni catalogue réel — il déroule la même rotation que `GenerateRound`, en accumulant l'histoire d'un tour au suivant.
