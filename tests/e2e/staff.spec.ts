import { expect, test } from './betclash'

/**
 * Le desk répond à qui donne le mot de passe, et à personne d'autre
 * (doc/10-securite.md). Le parcours tient en trois écrans enchaînés — c'est
 * précisément ce qu'un test fonctionnel rend mal.
 */

// Le mot de passe du desk, tel que `.env` le pose pour le développement.
const PASSWORD = 'change-moi'

test("Sans session, le desk renvoie à l'entrée", async ({ page, joinCode }) => {
  await page.goto(`/e/${joinCode}/staff`)

  await expect(page).toHaveURL(`/j/${joinCode}`)
  await expect(page.locator('#nickname')).toBeVisible()
})

test('Le bon mot de passe promeut la session, le mauvais non', async ({ page, join, joinCode, nickname }) => {
  await join(nickname('Denise'))
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()

  await expect(page).toHaveURL(`/e/${joinCode}/staff`)

  await page.fill('#password', 'au hasard')
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()
  await expect(page.locator('.field__error')).toContainText('bon mot de passe')

  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()

  await expect(page).toHaveURL(`/e/${joinCode}`)
  await expect(page.locator('.identity__role')).toHaveText('Staff')
  // Promu, on ne se voit plus proposer le desk.
  await expect(page.getByRole('link', { name: 'Je suis commissaire' })).toHaveCount(0)
})
