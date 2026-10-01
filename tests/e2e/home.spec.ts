import { expect, test } from './betclash'

test("L'accueil répond", async ({ page }) => {
  const response = await page.goto('/')

  expect(response?.status()).toBe(200)
  await expect(page).toHaveTitle('BetClash')
  // Le logo 1d (#213) : BET et CLASH à l'écran, « BetClash » pour le lecteur d'écran.
  await expect(page.getByRole('heading', { level: 1 })).toHaveAccessibleName('BetClash')
})
