---
name: rediger-la-spec
description: Transforme le grill en spécification publiée dans l'issue GitHub, seams de test nommés, plus un commentaire séparé pour ce qu'un humain doit trancher. Utiliser après `griller-le-ticket` et avant `tdd`.
---

# Rédiger la spec

Adapté de la skill `to-spec` de Matt Pocock (MIT — voir `.claude/skills/NOTICE`).

Deux écarts avec l'originale, tous deux imposés par le conteneur :

- elle publie une **issue neuve** dans un tracker décrit par
  `docs/agents/issue-tracker.md` ; ici l'issue existe déjà, et la spec part en
  **commentaire** sur elle, via `gh` ;
- elle demande à l'utilisateur de valider les seams de test. Personne ne validera.
  **Alors la spec devient l'accord** : tu nommes les seams noir sur blanc, et la
  skill `tdd` les lit là. « Pre-agreed seam » redevient vrai — l'accord est écrit
  au lieu d'être parlé.

Tu n'interroges personne ici. Tu synthétises ce que `griller-le-ticket` vient de
produire.

## Avant d'écrire

Nomme les seams. Un **seam**, c'est la frontière publique où le comportement
s'observe sans aller fouiller dedans.

- Préfère un seam **existant** à un seam neuf.
- Prends le seam **le plus haut** possible — le moins nombreux est le meilleur,
  l'idéal étant un seul.
- Sur BetClash, ça tombe presque toujours dans l'une de ces trois familles :
  domaine pur (cotes, règlement, appariement) testable sans base ; service
  applicatif ; contrôleur HTTP. `doc/01-architecture.md` dit où chacun vit.

Emploie le vocabulaire de `doc/12-glossaire.md`. Les noms de classes, de tables et
de routes en découlent, et une spec qui invente son propre vocabulaire produit du
code qui jure avec le reste.

## Le premier commentaire — la spec

```bash
gh issue comment <numéro> --body-file <fichier>
```

Passe par `--body-file` : le corps est long et contient des backticks.

<gabarit-spec>

## Problème

Le problème, du point de vue de la personne qui joue. Pas du point de vue du code.

## Solution

Ce qu'elle pourra faire une fois le ticket fini. Toujours de son point de vue.

## Récits utilisateur

Une liste numérotée, **longue**, au format :

1. En tant que `<rôle>`, je veux `<capacité>`, afin de `<bénéfice>`.

Couvre tous les aspects de la fonctionnalité, y compris les chemins qui échouent.
Les rôles sont ceux de `doc/04-flow-utilisateurs.md`.

## Décisions d'implémentation

Ce que le grill a tranché, et pourquoi :

- les modules construits ou modifiés, et leurs interfaces ;
- les changements de schéma, les contraintes, les triggers ;
- les évènements de domaine émis ;
- les topics Mercure touchés, s'il y en a ;
- les arbitrages du grill, avec la ligne de `doc/` qui les fonde.

**Pas de chemin de fichier, pas d'extrait de code.** Ça vieillit en une itération.
Seule exception : un schéma, une machine à états ou une forme de type qui encode la
décision plus précisément que la prose ne le ferait.

## Décisions de test

- Les **seams** retenus, nommés un par un, et pourquoi ceux-là.
- Ce qui se teste en unitaire sans base (domaine pur) et ce qui exige le Postgres
  du conteneur (Doctrine, contrôleurs).
- L'art antérieur : les tests existants les plus proches, à imiter.
- Rappel : on teste le comportement observable, jamais la structure interne.

## Hors périmètre

Ce que ce ticket ne fait pas, et à quel ticket ultérieur ça revient. Cite
`doc/13-tickets.md` quand c'est le MVP qui a coupé.

## Notes

Le reste, s'il y a un reste.

</gabarit-spec>

## Le second commentaire — ce qu'un humain doit trancher

Un commentaire **séparé**, et seulement s'il y a matière. C'est celui que le
porteur du projet lira en premier : il ne doit contenir que ce qui mérite son œil.

```markdown
## À trancher par un humain

- **<la question>** — j'ai supposé `<X>`, parce que `<raison>`. Ni l'issue ni
  `doc/` ne le disent. Si c'est faux, ce qui bouge : `<conséquence>`.
- **<la question>** — `doc/06-paris-et-cotes.md` et `doc/13-tickets.md` divergent
  ici. J'ai suivi le MVP, comme le prompt l'impose.
```

Sépare-le de la spec pour une raison précise : dans un seul commentaire, une
hypothèse non vérifiée se fond dans les décisions assumées, et on ne sait plus
laquelle relire. Ici, la spec dit ce qui est décidé ; ce commentaire dit ce qui est
supposé.

S'il n'y a aucun angle mort — ça arrive sur un ticket bien écrit — ne poste pas ce
commentaire. Un commentaire vide fait du bruit.

## Les règles

- **La spec est écrite avant le premier test**, jamais reconstituée après coup.
- **Elle ne ferme pas l'issue** et ne touche pas à la carte du tableau. La carte
  est déjà en `In Progress` depuis que tu as pris le ticket.
- **Elle ne réécrit pas `doc/`.** Un écart à la documentation se signale ici ; il
  ne se corrige dans `doc/` que si l'issue le demande.
- **Si le ticket change de forme en cours d'implémentation**, reviens éditer la
  spec (`gh issue comment --edit-last`, ou un commentaire de rectification). La
  revue finale compare le code à ce commentaire : une spec périmée fait échouer la
  revue pour de mauvaises raisons.

Ensuite : `tdd`, qui lira ses seams dans cette spec.
