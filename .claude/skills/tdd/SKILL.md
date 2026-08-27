---
name: tdd
description: Développement piloté par les tests — la boucle rouge → vert, et ce qui fait un test qui mérite d'être gardé. Utiliser pour implémenter un ticket une fois la spec publiée, ou pour corriger un bug test d'abord.
---

# Développement piloté par les tests

Adapté de la skill `tdd` de Matt Pocock (MIT — voir `.claude/skills/NOTICE`).
Un seul écart : l'originale fait confirmer les seams par l'utilisateur avant
d'écrire le premier test. Ici, **les seams sont ceux que la spec a nommés** dans
son commentaire d'issue — c'est là qu'ils ont été arrêtés, et c'est là que tu les
lis.

Le TDD, c'est la boucle rouge → vert. Cette skill est la référence qui fait que la
boucle produit des tests qu'on garde : ce qu'est un bon test, où il vit, les
pièges, les règles. Tout s'applique à chaque tour — à consulter avant et pendant la
boucle, pas après.

Lis `doc/12-glossaire.md` avant de nommer quoi que ce soit : les noms de tests et le
vocabulaire des interfaces en découlent. Respecte les décisions déjà prises dans
`doc/11-decisions.md` pour la zone que tu touches.

## Ce qu'est un bon test

Un test vérifie un **comportement** à travers une interface publique, jamais un
détail d'implémentation. Le code peut changer entièrement ; les tests, non. Un bon
test se lit comme une spécification — « une mise ne peut pas être posée sur un
marché fermé » dit exactement quelle capacité existe — et survit à un refactor
parce qu'il se moque de la structure interne.

Voir [tests.md](tests.md) pour les exemples, [mocking.md](mocking.md) pour les
doublures.

## Les seams — où vivent les tests

Un **seam** est la frontière publique où tu observes le comportement sans aller
fouiller dedans. Les tests vivent aux seams, jamais contre les internes.

**Tu ne testes qu'aux seams que la spec a nommés.** Aucun test ne s'écrit à un seam
qui n'y figure pas. On ne peut pas tout tester : c'est en arrêtant les seams à
l'avance que l'effort de test tombe sur les chemins critiques et la logique
complexe, plutôt que sur chaque cas limite.

Si l'implémentation révèle qu'il manque un seam, **retourne éditer la spec** avant
d'écrire le test. La spec est l'accord ; un test à un seam non déclaré est un test
que personne n'a accepté.

Sur BetClash, trois familles :

| Seam | Ce qui s'y teste | Avec quoi |
|---|---|---|
| Domaine pur | cotes, règlement, appariement suisse | PHPUnit, **sans base** |
| Service applicatif | orchestration, évènements de domaine | PHPUnit + Postgres du conteneur |
| Contrôleur HTTP | routes, autorisations, réponses | `WebTestCase` + Postgres |

```
DATABASE_URL="postgresql://agent@127.0.0.1:5432/betclash_test?serverVersion=16&charset=utf8"
```

## Les pièges

- **Couplé à l'implémentation** — le test double des collaborateurs internes, teste
  des méthodes privées, ou vérifie par un canal détourné (il interroge la base au
  lieu de passer par l'interface). Le signe : le test casse quand tu refactores
  alors que le comportement n'a pas bougé.
- **Tautologique** — l'assertion recalcule la valeur attendue comme le code la
  calcule (`$this->assertSame($a + $b, addition($a, $b))`), donc elle passe par
  construction et ne pourra jamais contredire le code. La valeur attendue doit
  venir d'une source indépendante : un littéral connu, un exemple travaillé à la
  main, la spec.
- **Tranches horizontales** — écrire tous les tests, puis toute l'implémentation.
  Des tests en bloc vérifient un comportement *imaginé* : on teste la *forme* des
  choses plutôt que ce que vit l'utilisateur, les tests deviennent insensibles aux
  vrais changements, et on s'engage sur une structure de tests avant d'avoir
  compris l'implémentation. Travaille en **tranches verticales** : un test → une
  implémentation → on recommence, chaque test étant une **balle traçante** qui tient
  compte de ce que le tour précédent a appris.

## Les règles de la boucle

- **Rouge avant vert.** Le test qui échoue d'abord, puis juste assez de code pour
  le faire passer. N'anticipe pas les tests suivants, n'ajoute rien de spéculatif.
- **Une tranche à la fois.** Un seam, un test, une implémentation minimale par tour.
- **Le refactor n'est pas dans la boucle.** Il appartient à l'étape de revue
  (`revue-de-code`), pas au cycle rouge → vert.
- **Ne baisse jamais la barre pour passer au vert.** Ni niveau PHPStan abaissé, ni
  test marqué `skipped`, ni assertion affaiblie. Un test qui résiste dit quelque
  chose ; écoute-le.

## Vérifier

Dans cet ordre, en ignorant ce qui n'existe pas encore :

```bash
[ -x vendor/bin/php-cs-fixer ] && vendor/bin/php-cs-fixer fix --dry-run --diff
[ -x vendor/bin/phpstan ]      && vendor/bin/phpstan analyse --memory-limit=-1
[ -x vendor/bin/phpunit ]      && vendor/bin/phpunit
```

Pendant la boucle, joue le fichier de test seul (`vendor/bin/phpunit path/to/Test.php`).
La suite complète, une fois, à la fin.

Ensuite : `revue-de-code`.
