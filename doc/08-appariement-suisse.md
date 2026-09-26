# 08 — Appariement suisse

## 1. Le problème

**Un tour = un jeu.** À chaque tour, tout le monde joue au même jeu — celui que le desk a choisi — chacun une fois, contre un adversaire. Au tour suivant, on passe à un autre jeu, et il y a autant de tours que de jeux de duel au catalogue (doc/03-flow-partie.md §4).

L'appariement n'a donc qu'une question à trancher : **qui contre qui**, de sorte que

1. **Niveau** : deux adversaires ont des points proches (esprit du système suisse).
2. **Jamais le même adversaire** (`constraints.no_rematch`).
3. Effectif impair → un **bye** (le joueur non apparié marque comme une victoire 2–0 : le barème de l'édition, et les jetons `duel_won`). Jamais deux byes pour le même joueur.

Le jeu ne fait plus partie du problème : c'est un choix du commissaire au niveau du tour, et un jeu ne se rejoue pas parce que le desk ne le propose plus (`Duels\Service\UnplayedGames`). La capacité d'un jeu en terrains a disparu avec lui : les duels d'un tour **s'enchaînent** sur le terrain du jeu, ils ne se jouent plus en même temps (ADR-018).

C'est un problème de couplage sous contraintes ; à l'échelle de l'Olympiade (≤ 40 joueurs, 8 tours) une **heuristique gloutonne avec retour arrière** suffit et reste explicable au commissaire.

## 2. Entrées

```php
final readonly class PairingInput
{
    /** @param list<Standing> $standings  triés : points desc, buchholz desc, legs diff desc, aléa seedé */
    public array $standings;
    /** @var array<participantId, list<participantId>> */
    public array $pastOpponents;
    /** @var list<participantId> */
    public array $pastByes;
    public int $seed;     // pour la reproductibilité : le tirage aléatoire des égalités
}
```

Tour 1 : les standings sont tous à 0 → ordre aléatoire seedé (ou par `participant.seed` si l'organisateur veut un classement initial).

Ce que l'appariement **ne** reçoit pas : le catalogue. Le jeu du tour arrive par `GenerateRound`, qui le tient du formulaire du desk, et `PublishRound` le copie sur chaque duel.

## 3. Algorithme

```
pair(input):
    players ← standings triés
    if |players| impair:
        bye ← dernier joueur sans bye passé (en remontant depuis le bas)
        retirer bye de players
    return solve(players, [])

solve(remaining, duels):
    if remaining vide: return duels                           # succès
    a ← remaining[0]
    candidates ← remaining[1..] triés par distance de rang à a   # les plus proches d'abord
    for b in candidates:
        if b ∈ pastOpponents[a] et la revanche n'est pas encore permise: continue
        result ← solve(remaining − {a, b}, duels + (a, b, position = |duels| + 1))
        if result: return result
    return failure                                            # retour arrière
```

- La **position** d'un duel est son rang dans la file du tour : les mieux classés passent d'abord. Elle n'est pas opposable — le greffier saisit dans l'ordre qu'il veut — c'est l'ordre annoncé à la salle, et celui de la grille.
- Profondeur de récursion = nombre de duels (≤ 20). Le retour arrière ne se déclenche que quand les contraintes sont serrées (petit effectif, beaucoup de tours) ; borner à `max_backtracks` (10 000) et passer au cran de relaxation suivant plutôt que de tourner.
- Les **groupes de score** ne sont pas une contrainte dure : on préfère un adversaire du même groupe, on accepte de descendre (« flottement » du système suisse). C'est ce que fait le tri par distance de rang.

## 4. Relaxation

L'échelle n'a plus qu'un cran, et on **le dit** au commissaire :

1. Autoriser un **rematch** (jamais silencieusement : le duel est marqué `rematch`).

C'est le petit effectif qui l'appelle, et non plus le catalogue : à trois joueurs il n'existe que trois paires, donc le quatrième tour rejoue forcément une paire. L'appariement fait donc **deux passes** — la première refuse toute revanche, la seconde les accepte en les déclarant — et l'écran de génération liste ce qui a été relâché (« Tour 4 : 1 duel entre joueurs qui se sont déjà rencontrés »). Chaque duel garde la liste de ses relaxations, en base, dans `duel_duel.relaxations` : une liste, et non un drapeau, pour que le jour où un second cran arrive rien ne bouge autour.

Si même toutes contraintes relâchées rien ne tient, `PairingImpossible` remonte un message lisible au desk plutôt qu'un tour à moitié composé.

## 5. Sorties

```php
final readonly class Pairing
{
    /** @var list<PairedDuel{a, b, position, relaxations: list<Relaxation>}> */
    public array $duels;
    public ?string $bye;
    /** @var list<string> avertissements lisibles */
    public array $warnings;
}
```

`Duels\Service\GenerateRound` appelle `SwissPairing::pair()` avec le classement et l'historique, et rend un `RoundPreview` qui porte **le jeu du tour** et l'appariement ; l'aperçu vit dans la session du desk. `PublishRound` écrit le tour — son jeu — et ses duels — le même jeu, copié, et leur position — puis émet les évènements. Entre les deux, le commissaire relit.

## 6. Points de décision

- **Classement provisoire.** Si le tour n+1 est généré alors que des duels du tour n sont encore en cours, l'appariement se fait sur les points acquis à ce moment. C'est accepté : l'alternative (attendre) tue le rythme et le marché. Recommandation par défaut : générer le tour suivant **quand le tour est clos, ou que son dernier duel est en cours** — les duels d'un tour s'enchaînant, « tous les duels du tour sont en route » ne se produit qu'à la fin. Rien ne l'impose (ADR-018) : le commissaire peut prendre de l'avance, et deux tours ouverts restent permis.
- **Départage** : points → Buchholz (somme des points des adversaires rencontrés ; le bye compte comme un adversaire à la moyenne) → différence de manches → confrontation directe → aléa seedé. Le seed est le numéro du tour, pour que deux générations du même tour rendent le même appariement.
- **Forfaits** : un participant `withdrawn` n'est plus apparié ; son duel en cours est `cancelled` (remboursement), son adversaire reçoit un bye pour ce tour.
- **Retardataires** promus joueurs après le tour 1 : entrent avec 0 point, et flottent vers le bas naturellement.

## 7. Tests

Unitaires, sans base, sur `Duels\Domain\SwissPairing` :

| Test | Propriété |
|---|---|
| 24 et 40 joueurs × 8 tours, 50 seeds | Aucun rematch, un bye max par joueur, tout le monde servi — ou relaxation **déclarée** |
| Positions d'un tour | 1..n, sans trou ni doublon ; l'exempt n'en a pas |
| Distribution des rangs | Adversaires à distance ≤ 3 rangs dans 90 % des duels (tours 2+) |
| Plus de tours que d'adversaires possibles (8 joueurs × 8 tours) | Le rematch est relâché **et** déclaré, jamais silencieux |
| Même seed → même résultat | Reproductibilité |
| Temps | < 200 ms pour 40 joueurs (garde-fou de performance) |

Un **simulateur** (`bin/console betclash:simulate --players=24 --rounds=8 --runs=50`) sert à explorer les paramètres d'une édition avant le jour J. Il ne connaît ni base ni catalogue : un tour vaut un jeu, donc `--rounds` dit tout.
