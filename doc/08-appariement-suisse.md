# 08 — Le round-robin d'un jeu

> Le nom du fichier reste `08-appariement-suisse.md` : des dizaines de docblocks et deux README le citent, et renommer coûterait plus que ça ne dirait. Le système suisse, lui, a quitté le module Duels (#123).

## 1. Le problème

**Un tour = un jeu** (#99), et **un jeu = plusieurs tours** (#123). Le desk choisit un jeu parmi ceux que personne n'a encore joués ; on y reste jusqu'à ce que chaque joueur ait affronté tous les autres **sur ce jeu**, et c'est seulement là que le desk en annonce un autre. Les duels d'un tour s'enchaînent sur le terrain, l'un après l'autre (ADR-018).

L'appariement n'a donc plus rien à trancher : la liste des tours d'un jeu est entièrement déterminée par l'effectif. Il n'y a plus de contrainte de niveau, plus d'historique à consulter, plus d'échec possible.

1. **Nombre de tours** : N−1 à effectif pair, N à effectif impair. Moins de deux joueurs : aucun tour.
2. **Jamais le même adversaire sur un jeu** : garanti par construction, pas vérifié après coup.
3. Effectif impair → le joueur sans adversaire affronte un **joker** : un duel qui prend sa place dans la file et ne compte pour rien.

Le rang ne pilote plus rien. C'est un gain : le commissaire qui recharge sa page ne voit plus les duels bouger parce qu'un verdict vient de tomber ailleurs.

## 2. Entrées

```php
PlayerRoundRobin::of(array $playerIds): list<Pairing>
PlayerRoundRobin::round(array $playerIds, int $index, array $pastOpponents = []): Pairing
PlayerRoundRobin::rounds(int $players): int
```

`$playerIds` est l'**ordre d'arrivée** des joueurs actifs, celui que `ParticipantRepository::players()` rend déjà (`joinedAt`, puis identifiant). Plus de seed, plus de classement, plus de tirage : même effectif, même ordre, même round-robin.

`$index` est le rang du tour dans le round-robin du jeu, à partir de 0 : c'est le nombre de tours déjà publiés sur ce jeu. `$pastOpponents` dit qui s'est déjà rencontré **sur ce jeu** — il ne sert plus à choisir, seulement à **déclarer** une répétition quand l'effectif a changé (§4).

Ce que le round-robin **ne** reçoit pas : le catalogue, ni le classement. Le jeu du tour arrive par `GenerateRound`, qui le tient de `RoundRobinProgramme` — la continuation du round-robin en cours, ou le jeu que le desk vient de choisir — et `PublishRound` le copie sur chaque duel.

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
```

- La **position** d'un duel est son rang dans le cercle, de 1 à n, **joker compris**. Elle n'est pas opposable — le greffier saisit dans l'ordre qu'il veut — c'est l'ordre annoncé à la salle, et celui de la grille.
- La place vide d'un effectif impair **n'omet pas** le match, contrairement au round-robin des équipes : elle donne un joker. Divergence délibérée (#123) — les deux implémentations ne se fusionnent pas sans y repenser.
- Un produit croisé naïf passerait « chaque paire une fois » en enchaînant trois duels au premier joueur. Le cercle fait jouer tout le monde à intervalles réguliers : c'est pour ça qu'il est déroulé **à la main** dans le premier test.
- Aucun retour arrière, aucun échec : un round-robin aboutit toujours. `PairingImpossible` a disparu avec le système suisse.

## 4. Relaxation

L'échelle n'a qu'un cran, et on **le dit** au commissaire :

1. Autoriser un **rematch** (jamais silencieusement : le duel est marqué `rematch`).

Elle ne se déclenche plus à cause du petit effectif, mais à cause d'un effectif **qui a changé**. Le round-robin se recalcule à chaque tour sur l'effectif du moment : un forfait ou l'arrivée d'un retardataire change la taille du cercle, et une paire peut alors revenir dans le même jeu. `PlayerRoundRobin::round()` la compare à `$pastOpponents`, marque le duel, et l'aperçu liste ce qui a été relâché (« 1 duel entre joueurs qui se sont déjà rencontrés »). Chaque duel garde la liste de ses relaxations en base, dans `duel_duel.relaxations` : une liste, et non un drapeau, pour que le jour où un second cran arrive rien ne bouge autour.

D'un jeu au suivant, en revanche, tout le monde se rencontre de nouveau : ce n'est pas une revanche, c'est le modèle.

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

`Duels\Service\GenerateRound` demande son tour à `PlayerRoundRobin` et rend un `RoundPreview` qui porte **le jeu du round-robin en cours**, le rang de ce tour dedans (« tour 2 sur 3 ») et l'appariement ; l'aperçu vit dans la session du desk. `PublishRound` écrit le tour — son jeu — et ses duels — le même jeu, copié, et leur position. Entre les deux, le commissaire relit.

## 6. Points de décision

- **Le tour courant.** Le tour k d'un jeu est l'index k du cercle recalculé sur l'effectif **du moment**, k valant le nombre de tours déjà publiés sur ce jeu. Un jeu est terminé quand ses tours publiés atteignent le nombre que son effectif demande. Trois conséquences assumées : un forfait peut **terminer** un jeu par le bas (cinq joueurs et quatre tours publiés, un forfait : la cible tombe à trois) ; un retardataire promu joueur peut le **rouvrir** ; et une paire peut alors se répéter dans le même jeu, jamais en silence (§4).
- **La garde de changement de jeu.** Tant que le round-robin courant n'est pas **publié** jusqu'au bout, le desk n'a pas de jeu à choisir : le formulaire annonce la continuation, et un autre jeu est refusé avec sa raison. « Publié », et non « joué » : un duel resté annoncé — joueur sorti de la salle, joker — ne bloque donc jamais le catalogue. Le chevauchement qu'ADR-018 autorise reste autorisé : le commissaire peut publier le tour k+1 pendant que le k se joue. Ce qui est refusé, c'est d'**entrelacer deux jeux**.
- **Publication tour par tour.** Le round-robin est connu d'avance, mais on ne le publie pas d'un bloc : la fenêtre de paris est la file des duels d'**un** tour (doc/03-flow-partie.md §4), le mur et l'écran « ton duel » élisent sur le tour le plus récent (ADR-020 §3), et l'effectif du moment s'absorbe au lieu d'être figé dans un calendrier que le premier forfait périmerait.
- **Le joker.** Un duel à camp B nul, avec sa position et le jeu du tour, dans l'état terminal `joker`. Aucune manche ne s'y saisit, donc aucun verdict, aucun point, aucune prime, aucune écriture au livre ; aucun marché, puisque la publication n'annonce qu'un duel à deux camps ; aucun Buchholz, le joker n'étant pas un adversaire. Le tour se clôt quand même : l'état compte comme joué dans « plus rien à jouer ». Le **mur ne projette pas** un joker — sans adversaire, sans score, sans cote, la grande carte n'a rien à montrer — mais il reste dans la grille, à son passage.
- **Départage du classement** : points → Buchholz (somme des points des adversaires rencontrés) → différence de manches → confrontation directe. Le Buchholz départage moins quand tout le monde rencontre tout le monde ; il reste tel quel, le classement individuel n'étant pas le sujet de #123.
- **Forfaits** : un participant `withdrawn` n'est plus apparié, et son duel en cours est `cancelled` (remboursement). On ne lui fabrique pas de joker : l'adversaire se retrouve simplement sans duel ce tour-ci, et le round-robin suivant se recompose sans lui.
- **Retardataires** promus joueurs : ils entrent au cercle du tour suivant, et rouvrent le round-robin du jeu courant si sa cible remonte.

## 7. Tests

Unitaires, sans base, sur `Duels\Domain\PlayerRoundRobin` :

| Test | Propriété |
|---|---|
| Quatre joueurs | Trois tours de deux duels, le cercle déroulé **à la main** |
| Neuf joueurs | Chaque paire une fois, tout le monde servi à chaque tour, positions 1..n sans trou |
| Effectif impair | Un joker par tour, et exactement un par joueur |
| Deux joueurs, puis moins | Un tour d'un duel ; en dessous, aucun tour |
| Adversaire déjà rencontré sur ce jeu | Le rematch est relâché **et** déclaré, jamais silencieux |
| Même effectif, même ordre | Reproductibilité, sans seed |
| Tour hors du round-robin, effectif qui nomme deux fois le même joueur | Refus lisible |

Un **simulateur** (`bin/console betclash:simulate --players=10 --games=8`) pose la journée sur le papier avant le jour J : les tours d'un jeu, leurs passages, leurs jokers, et l'arithmétique du catalogue. Il ne connaît ni base ni catalogue réel — un jeu vaut N(N−1)/2 duels, et c'est ce chiffre-là qui dit combien de jeux la journée tient.
