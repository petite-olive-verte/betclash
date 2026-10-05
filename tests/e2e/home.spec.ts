import { expect, test } from './betclash'

test("L'accueil mène à la connexion de l'organisateur", async ({ page }) => {
  const response = await page.goto('/')

  expect(response?.status()).toBe(200)
  await expect(page).toHaveURL(/\/connexion$/)
})
