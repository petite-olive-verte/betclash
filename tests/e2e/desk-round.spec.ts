import { expect, fillJoinForm, resetRateLimits, startTheGame, test } from './betclash'

/**
 * Le desk du commissaire : choisir le jeu du tour, le générer, le relire, le
 * publier (MVP-13, MVP-13b, artboard « Desk · Générer le tour »).
 *
 * `tests/Functional/DeskRoundTest.php` couvre déjà ce que la base en fait. Ce
 * qui se joue ici, c'est l'enchaînement : trois écrans, deux redirections
 * suivies, et un aperçu qui doit survivre au passage de l'un à l'autre —
 * précisément ce qu'un test fonctionnel rend mal.
 */

// Le mot de passe du desk, tel que `.env` le pose pour le développement.
const PASSWORD = 'change-moi'

test('Le commissaire génère un tour, le relit, puis le publie', async ({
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
  await fillJoinForm(otherPhone, nickname('Ophélie'))
  await otherPhone.getByRole('button', { name: 'Entrer dans la partie' }).click()
  await expect(otherPhone).toHaveURL(`/e/${joinCode}`)
  await second.close()

  resetRateLimits()

  await join(nickname('Prosper'))
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()
  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()

  // Promu, le lien du lobby mène désormais au desk.
  await page.getByRole('link', { name: "Ouvrir l'espace commissaire" }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/desk`)

  // Sans partie lancée, le desk ne génère rien (#96). Ce qu'il affiche alors se
  // vérifie dans `BeforeTheStartTest` : ici on ne fait que le geste, et il est
  // idempotent — un réessai retrouve la partie déjà lancée.
  await startTheGame(page, joinCode)

  // Le numéro n'est pas figé : une reprise du cas repart du tour suivant.
  const generate = page.getByRole('button', { name: /Générer le tour \d+/ })
  const number = Number(/\d+/.exec((await generate.textContent()) ?? '')?.[0])

  // Un tour = un jeu : le commissaire le choisit avant de générer (#99).
  const games = page.locator('select[name="game"]')
  const game = ((await games.locator('option').first().textContent()) ?? '').trim()
  await games.selectOption({ label: game })
  await generate.click()

  await expect(page).toHaveURL(`/e/${joinCode}/desk/round/preview`)
  await expect(page.locator('.header__title')).toHaveText(`Tour ${number} — aperçu`)
  await expect(page.locator('.header__meta')).toContainText(game)
  await expect(page.locator('.row--duel').first()).toContainText('Passage')

  // L'aperçu vit dans la session : le quitter ne le perd pas.
  await page.getByRole('link', { name: '‹ Les tours' }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/desk`)
  await page.getByRole('link', { name: `Reprendre l'aperçu du tour ${number}` }).click()

  await page.getByRole('button', { name: `Publier le tour ${number}` }).click()

  await expect(page).toHaveURL(`/e/${joinCode}/desk`)
  await expect(page.locator('.row', { hasText: `Tour ${number}` })).toContainText('Publié')
  // L'aperçu consommé, le desk propose le suivant.
  await expect(page.getByRole('button', { name: `Générer le tour ${number + 1}` })).toBeVisible()
  // La vue du mur vit sur la partie, que toute la suite partage : depuis
  // MVP-18b, publier un tour l'emmène ailleurs sans qu'on le demande. On
  // la repose sur le lobby, comme `master-screen` le fait déjà, sinon le cas du
  // lobby maître trouverait un mur qu'il n'a pas réglé.
  await page.goto(`/e/${joinCode}/desk/screen`)
  await page.getByRole('button', { name: 'Le lobby' }).click()
})
