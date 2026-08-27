# Bons et mauvais tests

Adapté de `tdd/tests.md` de Matt Pocock (MIT — voir `.claude/skills/NOTICE`). Les
exemples TypeScript de l'original ont été remplacés par le PHPUnit du dépôt.

## La forme d'un test, ici

Le dépôt a déjà sa manière. Imite-la plutôt que d'en inventer une :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Odds;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les cotes du pari mutuel (doc/06-paris-et-cotes.md §3). Personne ne les
 * fixe : elles tombent de la cagnotte, et elles bougent à chaque mise.
 */
final class OddsTest extends TestCase
{
    #[TestDox('La cote est la cagnotte totale divisée par celle du camp')]
    public function testTheOddsAreTheTotalPoolDividedByTheOutcome(): void
    {
        // …
    }
}
```

Trois choses à retenir : le docblock **cite le document qui fait autorité**, le
`#[TestDox]` décrit le comportement **en français**, le nom de la méthode reste en
anglais. C'est la règle de `doc/12-glossaire.md` appliquée aux tests.

## Bons tests

**Passer par l'interface publique, pas par des doublures internes.**

```php
#[TestDox('Une mise ne peut pas être posée sur un marché fermé')]
public function testABetCannotBePlacedOnAClosedMarket(): void
{
    $market = $this->openMarketOnDuel();
    $this->closeMarket->__invoke($market->getId());

    $this->expectException(BetRefused::class);

    $this->placeBet->__invoke($market->getId(), $alice, 'bob', 10, $key);
}
```

Ce qui le rend bon :

- il vérifie un comportement dont le joueur se soucie ;
- il n'emploie que l'interface publique du service ;
- il survit à un refactor de `PlaceBet` ;
- il dit **quoi**, pas **comment** ;
- une assertion logique, une seule.

**La valeur attendue vient d'ailleurs que du code.**

```php
#[TestDox('La cote suit l’exemple de la page évènement')]
public function testTheOddsFollowTheWorkedExample(): void
{
    // doc/06-paris-et-cotes.md §3 : Alice 65, Bob 25, total 90.
    $odds = Odds::fromPools(['alice' => 65, 'bob' => 25]);

    self::assertSame(1.38, \round($odds->decimal('alice'), 2));
}
```

`1.38` est lu dans la documentation, pas recalculé. Le test peut donc contredire le
code — c'est tout l'intérêt.

## Mauvais tests

**Couplé à l'implémentation.**

```php
// MAUVAIS : vérifie un appel, pas un comportement
public function testPlaceBetCallsTheLedger(): void
{
    $ledger = $this->createMock(Ledger::class);
    $ledger->expects(self::once())->method('append');

    (new PlaceBet($ledger, /* … */))->__invoke(/* … */);
}
```

Signaux d'alarme :

- doubler un collaborateur interne (`Ledger` est à nous) ;
- tester une méthode privée ;
- compter les appels, ou vérifier leur ordre ;
- le test casse au refactor alors que le comportement n'a pas bougé ;
- le nom du test décrit le **comment**.

**Vérifier par un canal détourné.**

```php
// MAUVAIS : contourne l'interface pour aller lire la base
public function testPlacingABetDebitsTheWallet(): void
{
    $this->placeBet->__invoke(/* … */);

    $row = $this->connection->fetchAssociative(
        'SELECT SUM(amount) FROM bet_ledger_entry WHERE participant_id = ?',
        [$alice],
    );
    self::assertSame(-10, $row['sum']);
}
```

Le solde a une interface — `Wallet` / `BalanceReaderInterface`. Passe par elle :

```php
// BON
self::assertSame(90, $this->wallet->balanceOf($alice));
```

Un test qui va lire la table sait comment la donnée est rangée. Le jour où le
schéma bouge, il casse sans qu'aucun comportement ait changé.

**Tautologique.**

```php
// MAUVAIS : recalcule l'attendu comme le code le calcule
public function testTheTotalPoolIsTheSum(): void
{
    $pools = ['alice' => 65, 'bob' => 25];

    self::assertSame(\array_sum($pools), Odds::fromPools($pools)->total());
}
```

Il passe par construction. Écris `90`.

## Le cas du ledger

Le journal est append-only, avec clé d'idempotence (`doc/02-base-de-donnees.md`).
Deux comportements méritent chacun leur test, et ils se testent **par l'interface**,
pas en interrogeant la table :

- rejouer la même clé d'idempotence ne crée pas de seconde écriture ;
- un `UPDATE` ou un `DELETE` sur le journal est refusé par le trigger.

Le second est le seul cas où descendre au SQL est légitime : c'est la garde
elle-même qui est le comportement sous test, et elle n'a pas d'autre interface.
