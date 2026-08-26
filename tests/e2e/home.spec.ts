import { expect, test } from './betclash'

test("L'accueil répond", async ({ page }) => {
  const response = await page.goto('/')

  expect(response?.status()).toBe(200)
  await expect(page).toHaveTitle('BetClash')
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('BetClash')
})
