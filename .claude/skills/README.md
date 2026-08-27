# Les skills du dépôt

Quatre skills, lues par l'agent Claude Code **dans le conteneur sandcastle**. Elles
sont commitées à dessein : le conteneur bind-monte un worktree git, qui ne contient
que les fichiers suivis. Une skill non commitée n'existe pas pour l'agent.

Elles ne servent pas qu'à lui — un `claude` lancé sur ce dépôt les voit aussi.

## Le pipeline

Une itération enchaîne les quatre, dans cet ordre. C'est `.sandcastle/prompt.md`
qui l'impose ; les skills disent *comment*, le prompt dit *quand*.

| # | Skill | Ce qu'elle produit |
|---|---|---|
| 1 | [`griller-le-ticket`](griller-le-ticket/SKILL.md) | des décisions tranchées, et des angles morts déclarés |
| 2 | [`rediger-la-spec`](rediger-la-spec/SKILL.md) | la spec en commentaire d'issue, seams nommés |
| 3 | [`tdd`](tdd/SKILL.md) | le code, une tranche verticale à la fois |
| 4 | [`revue-de-code`](revue-de-code/SKILL.md) | deux rapports, dont un qui peut renvoyer au 3 |

## D'où elles viennent

Elles sont adaptées des [skills de Matt
Pocock](https://github.com/mattpocock/skills) — `grilling`, `to-spec`, `tdd`,
`code-review` — sous licence MIT. Le texte de la licence est dans
[`NOTICE`](NOTICE).

Trois des quatre originales **supposent un humain en face**, et le conteneur n'en a
pas. C'est là que portent les adaptations :

| Skill | Ce que l'originale exige | Ce qu'on en a fait |
|---|---|---|
| `grilling` | pose une question, attend la réponse de l'utilisateur | un **sous-agent adversarial** pose les questions, l'agent y répond, ancré dans `doc/` |
| `to-spec` | crée une issue neuve ; fait valider les seams par l'utilisateur | publie en **commentaire** de l'issue existante ; les seams sont arrêtés par écrit, et c'est ça, l'accord |
| `tdd` | « aucun test à un seam non confirmé » par l'utilisateur | le seam confirmé est celui que la spec a nommé |
| `code-review` | — | marche telle quelle ; re-pointée sur `origin/develop`, sur `doc/`, et rendue **bloquante sur l'axe Spec** |

L'idée qui tient l'ensemble : **la spec remplace l'accord parlé**. Elle est écrite
avant le premier test, publiée dans l'issue, et c'est elle que la revue finale
oppose au code. Ce qu'aucune spec ne peut couvrir — ce que seul le porteur du projet
sait — ne se dissimule pas : ça part dans un commentaire « À trancher par un
humain », séparé de la spec exprès.

## Ce que ça coûte

Deux sous-agents pour le grill, deux pour la revue, plus les allers-retours
éventuels. Une itération est nettement plus longue et plus chère qu'avant. Si un
run doit être court, c'est `maxIterations` dans `.sandcastle/main.mts` qu'on baisse,
pas le pipeline qu'on rogne — un ticket à moitié relu ne vaut pas deux tickets.

## Les modifier

Comme le prompt : **c'est ici qu'on corrige quand l'agent dérive**, pas dans le
code. Une skill qui décrit mal ce qu'on attend produit un agent qui fait bien la
mauvaise chose.
