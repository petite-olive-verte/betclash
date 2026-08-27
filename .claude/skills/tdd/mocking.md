# Quand doubler

Adapté de `tdd/mocking.md` de Matt Pocock (MIT — voir `.claude/skills/NOTICE`).
Exemples portés en PHP.

On double **aux frontières du système**, et nulle part ailleurs :

- les API externes ;
- l'horloge et le hasard ;
- le hub temps réel, quand la chaîne complète n'est pas le sujet du test ;
- le système de fichiers, parfois.

On ne double **pas** :

- nos propres classes et services (`Ledger`, `Wallet`, `PlaceBet`…) ;
- les collaborateurs internes ;
- **la base**. Le conteneur en a une vraie, et les triggers du ledger comme les
  contraintes font partie du comportement à vérifier. Une base doublée ne peut
  pas refuser un `UPDATE` sur le journal — donc elle ne peut pas prouver que la
  garde marche.

## L'horloge et le hasard

Ce sont les deux vraies frontières du domaine BetClash. La fermeture d'un marché,
la première manche saisie, le départage : tout ça se raconte dans le temps.

```php
// Injecté, donc pilotable
final readonly class CloseMarket
{
    public function __construct(private ClockInterface $clock) {}
}
```

En test, une horloge fixe. Sans elle, le test est bavard un jour sur mille.

L'appariement suisse tire au sort à niveau égal : le tirage se pilote par une
graine, jamais en doublant l'algorithme.

## Le temps réel

Il n'y a **pas de hub Mercure dans le conteneur** — c'est écrit dans
`.sandcastle/README.md`. Les tickets temps réel se vérifient en fonctionnel avec le
hub espion du dépôt (`tests/Support/SpyHub.php`), qui capture ce qui aurait été
publié. La chaîne complète se teste à la main avec `compose.yaml`.

C'est une doublure de frontière, pas une doublure interne : le hub est un système
externe, et le comportement sous test est « le bon topic a reçu le bon message ».

De même, `tests/Support/SpyBus.php` capture les évènements de domaine émis. Un
évènement émis **est** un comportement public — il vaut la peine d'être asserté.

## Concevoir pour la doublure

Injecte la dépendance externe plutôt que de la construire dedans :

```php
// Facile à doubler
final readonly class SettleMarket
{
    public function __construct(
        private LedgerEntryRepository $ledger,
        private ClockInterface $clock,
    ) {}
}

// Difficile à doubler : l'horloge est enfermée
final class SettleMarket
{
    public function settle(): void
    {
        $now = new \DateTimeImmutable();  // ← rien ne peut le remplacer
    }
}
```

## Le test de la doublure

Avant d'en écrire une, pose-toi la question : **est-ce que je double parce que la
chose est dehors, ou parce que la faire marcher m'ennuie ?** Le second cas est un
test qui va mentir. Si un service interne est pénible à instancier en test, c'est
le service qu'il faut reprendre, pas le test qu'il faut doubler.
