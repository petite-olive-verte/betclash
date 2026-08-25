# 08 — Appariement suisse à double contrainte

## 1. Le problème

À chaque tour, apparier tous les joueurs actifs de sorte que :

1. **Niveau** : deux adversaires ont des points proches (esprit du système suisse).
2. **Jamais le même adversaire** (`constraints.no_rematch`).
3. **Jamais le même jeu** pour un joueur (`constraints.no_same_game`) — le jeu est attribué au duel, donc il doit être nouveau **pour les deux**.
4. Chaque jeu du catalogue a une **capacité** (nombre de terrains / kits de matériel : `game.tables`, défaut 1) — un jeu ne peut accueillir plus de duels simultanés que de terrains.
5. Effectif impair → un **bye** (le joueur non apparié marque comme une victoire 2–0 : `config.bye_points`, défaut 4, et les jetons `duel_won`). Jamais deux byes pour le même joueur.

C'est un problème de couplage sous contraintes ; à l'échelle de l'Olympiade (≤ 40 joueurs, 5 tours, ~8 jeux) une **heuristique gloutonne avec retour arrière** suffit et reste explicable au commissaire.

## 2. Entrées

```php
final readonly class PairingInput
{
    /** @param list<Standing> $standings  triés : points desc, buchholz desc, legs diff desc, aléa seedé */
    public array $standings;
    /** @var array<participantId, list<participantId>> */
    public array $pastOpponents;
    /** @var array<participantId, list<gameId>> */
    public array $pastGames;
    /** @var array<gameId, int> capacité par jeu */
    public array $gameCapacity;
    /** @var list<participantId> */
    public array $pastByes;
    public int $seed;     // pour la reproductibilité : le tirage aléatoire des égalités
}
```

Tour 1 : les standings sont tous à 0 → ordre aléatoire seedé (ou par `participant.seed` si l'organisateur veut un classement initial).

## 3. Algorithme

```
pair(input):
    players ← standings triés
    if |players| impair:
        bye ← dernier joueur sans bye passé (en remontant depuis le bas)
        retirer bye de players
    groups ← découper players en groupes de score (même nombre de points)
    return solve(players, [], gameUsage = {})

solve(remaining, duels, gameUsage):
    if remaining vide: return duels                           # succès
    a ← remaining[0]
    candidates ← remaining[1..] triés par distance de rang à a   # les plus proches d'abord
    for b in candidates:
        if b ∈ pastOpponents[a]: continue
        games ← catalogue − pastGames[a] − pastGames[b],
                 filtré par gameUsage[g] < capacity[g],
                 trié par usage croissant puis aléa seedé   # répartir les terrains
        for g in games:
            result ← solve(remaining − {a, b}, duels + (a, b, g), gameUsage + g)
            if result: return result
    return failure                                            # retour arrière
```

- Profondeur de récursion = nombre de duels (≤ 20). Le retour arrière ne se déclenche que quand les contraintes sont serrées (tour 5, catalogue court) ; borner à `max_backtracks` (10 000) et remonter une **erreur explicite** plutôt que tourner.
- Les **groupes de score** ne sont pas une contrainte dure : on préfère un adversaire du même groupe, on accepte de descendre (« flottement » du système suisse). C'est ce que fait le tri par distance de rang.
- Le tri des jeux par usage croissant répartit naturellement les duels sur les terrains.

## 4. Relaxation

Si `solve` échoue, on relâche dans l'ordre, et on **le dit** au commissaire :

1. Autoriser un jeu déjà joué par **un** des deux (pas les deux).
2. Autoriser un jeu déjà joué par les deux.
3. Autoriser un rematch (jamais silencieusement : le duel est marqué `rematch: true`).

L'écran de génération liste les relaxations utilisées (« Tour 5 : 2 duels sur un jeu déjà joué par un des joueurs »). Le commissaire peut aussi **corriger à la main** avant publication (échanger deux adversaires, changer un jeu) — l'app revérifie les contraintes et signale celles qui cassent.

Prévention : au lancement, la check-list vérifie que le catalogue permet `rounds` tours sans répétition : il faut au moins `rounds` jeux `approved` de format duel/both, et `Σ capacités ≥ ⌊n/2⌋`.

## 5. Sorties

```php
final readonly class Pairing
{
    /** @var list<PairedDuel{a, b, gameId, tableLabel, relaxations: list<string>}> */
    public array $duels;
    public ?string $bye;
    /** @var list<string> avertissements lisibles */
    public array $warnings;
}
```

`Duels\Service\GenerateRound` appelle `SwissPairing::pair()`, stocke le résultat en **brouillon** (duels `announced` mais round `pending`) ; `PublishRound` bascule le round en `published` et émet les évènements. Entre les deux, le commissaire relit.

## 6. Points de décision

- **Classement provisoire.** Si le tour n+1 est généré alors que des duels du tour n sont encore en cours, l'appariement se fait sur les points acquis à ce moment. C'est accepté : l'alternative (attendre) tue le rythme et le marché. Le commissaire voit « 3 duels du tour 4 non terminés » avant de générer. Recommandation par défaut : générer quand tous les duels du tour sont `running` ou terminés.
- **Départage** : points → Buchholz (somme des points des adversaires rencontrés ; le bye compte comme un adversaire à la moyenne) → différence de manches → confrontation directe → aléa seedé. Le seed est stocké sur le round pour reproductibilité.
- **Forfaits** : un participant `withdrawn` n'est plus apparié ; son duel en cours est `cancelled` (remboursement), son adversaire reçoit un bye pour ce tour.
- **Retardataires** promus joueurs après le tour 1 : entrent avec 0 point et tous les jeux disponibles ; ils flottent vers le bas naturellement.

## 7. Tests

Unitaires, sans base, sur `Duels\Domain\SwissPairing` :

| Test | Propriété |
|---|---|
| 8, 9, 24, 25, 40 joueurs × 5 tours, catalogue de 6 à 10 jeux, 200 seeds | Aucun rematch, aucun jeu répété, un bye max par joueur, capacité respectée — ou relaxation **déclarée** |
| Distribution des rangs | Adversaires à distance ≤ 3 rangs dans 90 % des duels (tours 2+) |
| Catalogue trop court (4 jeux, 5 tours) | Échec propre au tour 5 avec relaxation 1 ou 2, jamais silencieux |
| Même seed → même résultat | Reproductibilité |
| Temps | < 200 ms pour 40 joueurs (garde-fou de performance) |

Un **simulateur** (`bin/console betclash:simulate:swiss --players=24 --rounds=5 --games=8`) sert à explorer les paramètres d'une édition avant le jour J.
