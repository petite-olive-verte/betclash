import { expect, resetRateLimits, test } from './betclash'

/**
 * Les deux impasses du code de partie (doc/05-flow-invitation.md §2) : un code
 * qui ne mène nulle part, et trop de codes faux d'affilée. Ce sont des écrans
 * — on vérifie qu'on les voit, et non qu'une exception passe par là.
 */

test.beforeEach(() => {
  resetRateLimits()
})

test('Un code inconnu affiche un écran, pas une erreur', async ({ page }) => {
  const response = await page.goto('/j/ZZZZZZ')

  expect(response?.status()).toBe(404)
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Code inconnu')
})

test("Quatre codes faux d'affilée ferment la porte", async ({ page }) => {
  for (const wrong of ['ZZZZZZ', 'YYYYYY', 'XXXXXX']) {
    const refused = await page.goto(`/j/${wrong}`)
    expect(refused?.status()).toBe(404)
  }

  const closed = await page.goto('/j/WWWWWW')

  expect(closed?.status()).toBe(429)
  await expect(page.getByRole('heading', { level: 1 })).toHaveText("Trop d'essais")
})
