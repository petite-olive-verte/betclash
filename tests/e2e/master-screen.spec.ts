import { expect, fillJoinForm, resetRateLimits, startTheGame, test } from './betclash'

/**
 * L'écran maître au-delà du lobby (MVP-18) : le commissaire choisit une vue
 * depuis son desk, et le mur la montre.
 *
 * `tests/Functional/MasterScreenTest.php` couvre déjà ce que chaque vue rend.
 * Ce qui se joue ici, c'est le passage d'un appareil à l'autre : le choix est
 * fait sur un téléphone, et il doit être là sur un navigateur qui n'a ni
 * session, ni cookie de partie, ni participant — c'est la propriété que le
 * vidéoprojecteur rallumé à 15 h vient chercher.
 *
 * Le direct est hors de portée : pas de hub Mercure dans le conteneur. Ce
 * qu'on vérifie est le rendu au chargement.
 */

const PASSWORD = 'change-moi'

// L'écran maître n'ouvre qu'avec le jeton de `.env.test`.
const TOKEN = 'jeton-de-l-ecran-maitre'

test("Le commissaire pose la grille au mur, et le mur la montre", async ({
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
  await fillJoinForm(otherPhone, nickname('Ursule'))
  await otherPhone.getByRole('button', { name: 'Entrer dans la partie' }).click()
  await expect(otherPhone).toHaveURL(`/e/${joinCode}`)
  await second.close()

  resetRateLimits()

  const commissaire = nickname('Victor')
  await join(commissaire)
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()
  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()
  await page.getByRole('link', { name: "Ouvrir l'espace commissaire" }).click()

  // La partie est peut-être déjà lancée par un cas précédent : le geste est
  // idempotent, et sans lui il n'y aurait pas de tour à générer (#96).
  await startTheGame(page, joinCode)

  const generate = page.getByRole('button', { name: /Générer le tour \d+/ })
  const number = Number(/\d+/.exec((await generate.textContent()) ?? '')?.[0])
  await generate.click()
  await page.getByRole('button', { name: `Publier le tour ${number}` }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/desk`)

  await page.getByRole('link', { name: "L'écran" }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/desk/screen`)
  await page.getByRole('button', { name: 'La grille du tour' }).click()

  // La salle, c'est un autre écran : ni cookie de session, ni participant. Le
  // choix vit sur la partie, donc il l'y trouve en arrivant.
  const room = await browser.newContext()
  const wall = await room.newPage()
  await wall.goto(`/e/${joinCode}/master?t=${TOKEN}`)

  // Le titre porte le jeu du tour : tout le monde y joue, chacun son tour (#99).
  await expect(wall.locator('.master-grid__title')).toContainText(`Tour ${number} · `)
  await expect(wall.locator('.master-card').first()).toBeVisible()

  // Le mur suit le desk d'une vue à l'autre, sans qu'on le touche.
  await page.getByRole('button', { name: 'Le classement' }).click()
  await wall.reload()
  await expect(wall.locator('#master-ranking')).toBeVisible()
  await expect(wall.locator('.master-grid__title')).toHaveText('Classement')

  // L'enveloppe `master-view` doit être là après chaque rendu : c'est la cible
  // que Mercure remplace, et un fragment qui ne la reposerait pas figerait le
  // mur dès la deuxième publication.
  await expect(wall.locator('#master-view')).toBeVisible()
  await page.getByRole('button', { name: 'Le duel en cours' }).click()
  await wall.reload()
  await expect(wall.locator('#master-view .master-duel__score')).toBeVisible()

  // La vue vit sur la partie, que toute la suite partage : on la repose sur le
  // lobby, sinon le cas voisin trouverait un mur qu'il n'a pas réglé.
  await page.getByRole('button', { name: 'Le lobby' }).click()

  await room.close()
})
