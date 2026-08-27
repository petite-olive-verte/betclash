---
name: revue-de-code
description: Relit le travail sur deux axes — Standards (le code respecte-t-il les conventions du dépôt ?) et Spec (fait-il ce que la spec de l'issue demandait ?) — via deux sous-agents parallèles. Utiliser après le TDD, avant de committer.
---

# Revue de code

Adapté de la skill `code-review` de Matt Pocock (MIT — voir `.claude/skills/NOTICE`).

Deux axes, deux sous-agents **parallèles** pour qu'ils ne se polluent pas :

- **Standards** — le code suit-il les conventions écrites du dépôt ?
- **Spec** — fait-il fidèlement ce que la spec publiée dans l'issue demandait ?

Un changement peut passer un axe et rater l'autre : du code impeccable qui
implémente la mauvaise chose passe Standards et rate Spec ; du code qui fait
exactement ce qu'on demandait mais jure avec le dépôt fait l'inverse. Les rapporter
séparément empêche l'un de masquer l'autre.

## Quand, exactement

**Avant le commit**, pas après. Le dépôt impose un seul commit par pull request, et
une revue qui renvoie au TDD produirait sinon des commits de rattrapage. On relit
donc l'arbre de travail.

## 1. Fixe le point de comparaison

Le point fixe est **`origin/develop`** — la base de ta branche d'issue.

```bash
git fetch origin
git diff origin/develop --stat     # de quoi on parle
git diff origin/develop            # le diff que liront les sous-agents
```

Vérifie que la référence résout et que le diff n'est pas vide avant d'aller plus
loin. Une référence morte ou un diff vide doit échouer ici, pas dans deux
sous-agents.

## 2. Retrouve la spec

C'est le commentaire que `rediger-la-spec` a publié sur l'issue de ta branche. Le
numéro de l'issue est en tête du nom de branche.

```bash
gh issue view <numéro> --comments
```

Prends le corps du commentaire de spec. S'il n'y en a pas — un ticket repris en
route, par exemple — l'axe Spec est **sauté** et la revue le dit franchement.
Ne fabrique pas une spec après coup pour avoir quelque chose à comparer.

## 3. Rassemble les sources de standards

Dans ce dépôt :

| Fichier | Ce qu'il impose |
|---|---|
| `doc/09-ci-cd.md` | outils, versions, conventions de commit |
| `doc/12-glossaire.md` | le vocabulaire — noms de classes, tables, routes |
| `doc/01-architecture.md` | où vit une classe, quel namespace, quel évènement |
| `doc/11-decisions.md` | les décisions déjà prises sur la zone touchée |
| `doc/02-base-de-donnees.md` | entités, migrations, contraintes, triggers |

**Ne relève rien que l'outillage attrape déjà.** `php-cs-fixer` et `phpstan` sont
passés juste avant ; un commentaire sur le formatage ou un type manquant est du
bruit.

Par-dessus, l'axe Standards porte toujours la **base de sentinelles** ci-dessous —
les odeurs de Fowler (*Refactoring*, ch. 3). Deux règles la bornent : **le dépôt
l'emporte** (un standard écrit qui autorise quelque chose que la base signalerait
éteint la sentinelle), et **c'est toujours une appréciation** — « possible envie de
fonctionnalité », jamais une violation dure.

## 4. Lance les deux sous-agents, en parallèle

Un seul message, deux appels `Agent`, sous-agent `general-purpose` pour les deux.

**Brief Standards** — inclus le diff, la liste des fichiers de standards ci-dessus,
et la base de sentinelles **collée en entier** (le sous-agent n'y a pas accès
autrement) :

> Relève, par fichier ou par hunk : (a) chaque endroit où le diff enfreint un
> standard écrit — cite le standard, fichier et règle ; (b) chaque sentinelle
> repérée — nomme-la et cite le hunk. Distingue les infractions dures des
> appréciations : une infraction à un standard écrit peut être dure, une
> sentinelle est toujours une appréciation, et un standard écrit du dépôt
> l'emporte sur la base. Ne relève rien que php-cs-fixer ou phpstan attrapent.
> Moins de 400 mots. En français.

Base de sentinelles, chacune *ce que c'est* → *comment on corrige* :

- **Nom mystérieux** — une fonction, une variable ou un type dont le nom ne dit pas
  ce qu'il fait ou contient. → renomme ; si aucun nom honnête ne vient, la
  conception est trouble.
- **Code dupliqué** — la même forme logique apparaît dans plus d'un hunk. → extrais
  la forme partagée, appelle-la des deux côtés.
- **Envie de fonctionnalité** — une méthode qui fouille les données d'un autre objet
  plus que les siennes. → déplace-la vers les données qu'elle envie.
- **Grappe de données** — les mêmes champs voyagent toujours ensemble (un type qui
  demande à naître). → regroupe-les en un type, passe celui-là.
- **Obsession du primitif** — un scalaire ou une chaîne à la place d'un concept du
  domaine. → donne au concept son petit type. Le dépôt le fait déjà : `Odds`,
  `IdempotencyKey`, `Nickname`.
- **Aiguillages répétés** — le même `match`/`switch` sur le même type revient à
  plusieurs endroits du diff. → polymorphisme, ou une table partagée.
- **Chirurgie au fusil** — un seul changement logique force des retouches éparpillées
  dans beaucoup de fichiers. → rassemble ce qui change ensemble.
- **Changement divergent** — un fichier modifié pour plusieurs raisons sans rapport.
  → sépare, pour que chaque module ne change que pour une raison.
- **Généralité spéculative** — abstraction, paramètre ou point d'extension ajouté
  pour un besoin que la spec n'a pas. → supprime. Le MVP coupe ; ce qui est coupé
  ne se pré-câble pas.
- **Chaîne de messages** — une longue navigation `$a->b()->c()->d()` dont l'appelant
  ne devrait pas dépendre. → cache le parcours derrière une méthode du premier objet.
- **Homme de paille** — une classe ou fonction qui ne fait que déléguer. → supprime,
  appelle la vraie cible.
- **Héritage refusé** — une sous-classe qui ignore ou réécrit l'essentiel de ce
  qu'elle hérite. → composition plutôt qu'héritage.

**Brief Spec** — inclus le diff et le corps du commentaire de spec :

> Relève : (a) les exigences que la spec demandait et qui manquent ou sont
> partielles ; (b) le comportement présent dans le diff que personne n'a demandé
> (dérive de périmètre) ; (c) les exigences qui semblent implémentées mais dont
> l'implémentation paraît fausse. Cite la ligne de spec pour chaque conclusion.
> Vérifie aussi que les tests écrits sont bien aux seams que la section
> « Décisions de test » a nommés. Moins de 400 mots. En français.

## 5. Agrège

Présente les deux rapports sous `## Standards` et `## Spec`, tels quels ou à peine
nettoyés. **Ne fusionne pas, ne reclasse pas** — la séparation des axes existe
précisément pour ça.

Termine par une ligne : le nombre de conclusions par axe, et la pire **dans chaque
axe**. Pas de gagnant toutes catégories.

## 6. Ce que la revue déclenche

**L'axe Spec bloque. L'axe Standards informe.**

| Conclusion | Ce que tu fais |
|---|---|
| Spec : exigence manquante, partielle, ou mal implémentée | retour à `tdd` sur cette exigence, puis rejoue la revue |
| Spec : dérive de périmètre | retire le code non demandé, puis rejoue la revue |
| Standards : infraction dure à un standard écrit | corrige, sans rejouer la revue |
| Standards : appréciation (sentinelle) | à toi de juger ; ce que tu ne corriges pas part dans le corps de la PR |

**Deux allers-retours au maximum.** Si un troisième tour serait nécessaire, arrête :
carte en `In pause`, commentaire d'issue disant ce que la revue reproche et ce que
tu as tenté, et l'itération se termine là. Une revue qui tourne en rond sur un
ticket coûte plus qu'elle ne rapporte, et un humain tranchera plus vite.

L'axe Standards ne bloque jamais : ses conclusions sont explicitement des
appréciations, et céder mécaniquement à une heuristique produit du code moins bon,
pas meilleur.

## 7. Ce qui reste dans la PR

Le corps de la pull request porte, comme d'habitude, ce qui a été fait, décidé, et
comment ç'a été vérifié. Ajoute-lui :

- le verdict des deux axes en une ligne chacun ;
- les appréciations Standards que tu as choisi de **ne pas** suivre, et pourquoi.

C'est ce que l'humain lira au moment de faire remonter `develop` vers `main`.
