import { expect, test } from './betclash'

/**
 * L'écran maître, celui qu'on projette au mur (doc/05-flow-invitation.md §6).
 * Le direct — la tuile qui apparaît toute seule — est hors de portée ici : il
 * n'y a pas de hub Mercure. Ce qu'on vérifie, c'est le rendu au chargement :
 * le code lisible du fond de la salle, le QR réellement dessiné, et la salle
 * telle qu'elle est déjà.
 */

// L'écran maître n'ouvre qu'avec le jeton de `.env.test`.
const TOKEN = 'jeton-de-l-ecran-maitre'

test('Le lobby maître porte le code, son QR et qui vient de rejoindre', async ({
  page,
  browser,
  join,
  joinCode,
  nickname,
}) => {
  const arrival = nickname('Charlie')
  await join(arrival)
  await expect(page).toHaveURL(`/e/${joinCode}`)

  // La salle, c'est un autre écran : ni cookie de session, ni participant.
  const room = await browser.newContext()
  const wall = await room.newPage()
  await wall.goto(`/e/${joinCode}/master?t=${TOKEN}`)

  await expect(wall.locator('.invitation__code')).toHaveText(joinCode)
  await expect(wall.locator('.invitation__qr svg')).toBeVisible()
  await expect(wall.locator('.lobby__grid .tile__nickname', { hasText: arrival })).toBeVisible()

  await room.close()
})
