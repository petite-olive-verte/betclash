import { expect, fillJoinForm, resetRateLimits, startTheGame, test } from './betclash'

/**
 * Le desk du greffier : trouver son duel dans la liste, taper les manches,
 * relire le verdict et le confirmer (MVP-14, artboards « Desk · Liste
 * greffier », « Desk · Saisie duel », « Desk · Confirmation »).
 *
 * `tests/Functional/DeskScoringTest.php` couvre déjà ce que chaque geste
 * écrit. Ce qui se joue ici, c'est l'enchaînement tel qu'un pouce le vit :
 * quatre écrans, deux redirections suivies, et l'écran de confirmation qui
 * s'intercale entre l'appui et le verdict — précisément ce qu'un test
 * fonctionnel rend mal.
 */

// Le mot de passe du desk, tel que `.env` le pose pour le développement.
const PASSWORD = 'change-moi'

test('Le greffier saisit les manches et confirme le verdict', async ({
  page,
  browser,
  join,
  joinCode,
  nickname,
}) => {
  // Un tour a besoin d'au moins deux joueurs : le second arrive sur son propre
  // téléphone, donc dans son propre contexte.
  const second = await browser.newContext()
  const otherPhone = await second.newPage()
  await otherPhone.goto(`/j/${joinCode}`)
  await fillJoinForm(otherPhone, nickname('Roxane'))
  await otherPhone.getByRole('button', { name: 'Entrer dans la partie' }).click()
  await expect(otherPhone).toHaveURL(`/e/${joinCode}`)
  await second.close()

  resetRateLimits()

  await join(nickname('Sacha'))
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()
  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()
  await page.getByRole('link', { name: "Ouvrir l'espace commissaire" }).click()

  // La partie est peut-être déjà lancée par un cas précédent : le geste est
  // idempotent, et sans lui il n'y aurait pas de tour à générer (#96).
  await startTheGame(page, joinCode)

  // Un tour à saisir, d'abord : c'est le geste du commissaire (MVP-13).
  const generate = page.getByRole('button', { name: /Générer le tour \d+/ })
  const number = Number(/\d+/.exec((await generate.textContent()) ?? '')?.[0])
  await generate.click()
  await page.getByRole('button', { name: `Publier le tour ${number}` }).click()

  await page.getByRole('link', { name: /^Les duels/ }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/desk/scoring`)

  // Le duel du tour qu'on vient de publier, avec son rang de passage sous les
  // pseudos.
  const duel = page.locator('.row--tap', { hasText: `Tour ${number}` }).first()
  await expect(duel).toContainText('passage')

  const pair = (await duel.locator('.row__nickname').textContent()) ?? ''
  const [left] = pair.split(' — ').map((name) => name.trim())
  await duel.click()

  await expect(page.locator('.tally__score')).toHaveText('0 – 0')

  // Première manche : le score bouge, et la reprise s'offre.
  await page.getByRole('button', { name: `Manche pour ${left}` }).click()
  await expect(page.locator('.tally__score')).toHaveText('1 – 0')
  await expect(page.getByRole('button', { name: 'Annuler la dernière manche' })).toBeVisible()

  // Le doigt a glissé : on reprend, le score revient.
  await page.getByRole('button', { name: 'Annuler la dernière manche' }).click()
  await expect(page.locator('.tally__score')).toHaveText('0 – 0')

  // Le duel se gagne en 3 manches (#134) : deux passent au pouce, la
  // troisième est celle qui engage.
  await page.getByRole('button', { name: `Manche pour ${left}` }).click()
  await expect(page.locator('.tally__score')).toHaveText('1 – 0')
  await page.getByRole('button', { name: `Manche pour ${left}` }).click()
  await expect(page.locator('.tally__score')).toHaveText('2 – 0')

  // La manche décisive n'est pas un bouton mais un lien : elle mène d'abord à
  // l'écran qui dit ce qu'elle engage, et rien n'est écrit tant qu'on est là.
  await page.getByRole('link', { name: `Manche pour ${left}` }).click()
  await expect(page.locator('.verdict__who')).toHaveText(`${left} gagne`)
  await expect(page.locator('.verdict__score')).toHaveText('3 – 0')
  await expect(page.locator('.verdict__meta')).toContainText('le marché se règle')

  // On peut encore reculer, et l'écran de saisie retrouve son 2 – 0.
  await page.getByRole('link', { name: 'Revenir à la saisie' }).click()
  await expect(page.locator('.tally__score')).toHaveText('2 – 0')

  await page.getByRole('link', { name: `Manche pour ${left}` }).click()
  await page.getByRole('button', { name: 'Confirmer le résultat' }).click()

  // Le verdict est posé : plus de boutons de manche, un duel de plus terminé.
  await expect(page.locator('.card__title')).toHaveText(`${left} gagne`)
  await expect(page.locator('.card__text')).toContainText('Le marché est réglé')
  await expect(page.getByRole('button', { name: `Manche pour ${left}` })).toHaveCount(0)
  await expect(page.getByRole('link', { name: `Manche pour ${left}` })).toHaveCount(0)

  // « Duel suivant » est un geste depuis #146 : c'est lui qui rend le mur à
  // la file, donc un bouton et plus un lien.
  await page.getByRole('button', { name: 'Duel suivant' }).click()
  await page.getByRole('link', { name: /^Terminés/ }).click()
  await expect(page.locator('.row__state--settled').first()).toBeVisible()
  // La vue du mur vit sur la partie, que toute la suite partage : depuis
  // MVP-18b, saisir la première manche l'emmène ailleurs sans qu'on le demande. On
  // la repose sur le lobby, comme `master-screen` le fait déjà, sinon le cas du
  // lobby maître trouverait un mur qu'il n'a pas réglé.
  await page.goto(`/e/${joinCode}/desk/screen`)
  await page.getByRole('button', { name: 'Le lobby' }).click()
})
