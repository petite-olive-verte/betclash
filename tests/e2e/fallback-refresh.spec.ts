import { expect, fillJoinForm, resetRateLimits, startTheGame, test } from './betclash'

/**
 * Le filet de secours au temps qui passe (MVP-28, #29).
 *
 * `tests/Functional/FallbackRefreshTest.php` couvre déjà **où** le filet est
 * émis. Ce qui se joue ici, c'est ce qu'il fait : un écran d'une partie lancée
 * qui ne reçoit plus rien se recharge au bout de 60 s, puis toutes les 30 s
 * tant que le silence dure, et le mur le dit à la salle.
 *
 * La suite tourne **sans hub Mercure** : le silence y est garanti par
 * construction, et c'est ce qui rend ce comportement observable sans rien
 * simuler. L'horloge du navigateur, elle, est truquée — les seuils restent des
 * constantes du contrôleur, jamais des valeurs qu'un test aurait posées.
 */

const PASSWORD = 'change-moi'

// L'écran maître n'ouvre qu'avec le jeton de `.env.test`.
const TOKEN = 'jeton-de-l-ecran-maitre'

test('Le mur silencieux se recharge tout seul, et le dit à la salle', async ({
  page,
  browser,
  join,
  joinCode,
  nickname,
}) => {
  // Une partie ne se lance pas à moins de deux : le second joueur arrive sur
  // son propre téléphone, donc dans son propre contexte.
  const second = await browser.newContext()
  const otherPhone = await second.newPage()
  await otherPhone.goto(`/j/${joinCode}`)
  await fillJoinForm(otherPhone, nickname('Wanda'))
  await otherPhone.getByRole('button', { name: 'Entrer dans la partie' }).click()
  await expect(otherPhone).toHaveURL(`/e/${joinCode}`)
  await second.close()

  resetRateLimits()

  await join(nickname('Xavier'))
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()
  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()
  await page.getByRole('link', { name: "Ouvrir l'espace commissaire" }).click()

  // Sans partie lancée, le filet n'est pas émis. Le geste est idempotent : un
  // cas précédent a pu la lancer.
  await startTheGame(page, joinCode)

  // La salle, c'est un autre écran : ni cookie de session, ni participant.
  const room = await browser.newContext()
  const wall = await room.newPage()

  // L'horloge est truquée avant la première navigation, sinon le minuteur du
  // contrôleur partirait sur la vraie.
  await wall.clock.install()

  let loads = 0
  wall.on('load', () => (loads += 1))

  await wall.goto(`/e/${joinCode}/master?t=${TOKEN}`)
  // Les modules de l'importmap sont chargés : le contrôleur a pris son poste.
  await wall.waitForLoadState('networkidle')

  const offline = wall.locator('.offline')

  // Hub vivant ou pas, tant que le seuil n'est pas franchi la salle ne voit
  // rien : le filet est invisible quand tout va bien.
  await expect(offline).toBeHidden()

  await wall.clock.fastForward(59_000)
  expect(loads).toBe(1)
  await expect(offline).toBeHidden()

  // 61 s de silence : le mur se recharge, et le point s'allume.
  await wall.clock.fastForward(2_000)
  await expect.poll(() => loads).toBe(2)
  await expect(offline).toBeVisible()

  // Le rechargement est un rechargement de document : le mur garde son adresse,
  // jeton compris — sans quoi il rendrait « code inconnu » à la salle.
  await expect(wall).toHaveURL(`/e/${joinCode}/master?t=${TOKEN}`)

  // Puis toutes les 30 s tant que le silence dure : la cadence survit au
  // rechargement, qui autrement repartirait pour 60 s.
  await wall.clock.fastForward(31_000)
  await expect.poll(() => loads).toBe(3)
  await expect(offline).toBeVisible()

  await room.close()
})

test("Le filet ne recharge pas sous les doigts de qui saisit une mise", async ({
  page,
  browser,
  join,
  joinCode,
  nickname,
}) => {
  // Un parieur qui ne joue pas le duel : un spectateur, qui peut miser sur
  // tout ce qui s'ouvre (#95).
  const stands = await browser.newContext()
  const bettor = await stands.newPage()
  await bettor.goto(`/j/${joinCode}`)
  await fillJoinForm(bettor, nickname('Yvonne'), 'spectator')
  await bettor.getByRole('button', { name: 'Entrer dans la partie' }).click()
  await expect(bettor).toHaveURL(`/e/${joinCode}`)

  resetRateLimits()

  // Sans tour publié, il n'y a pas de marché ouvert, donc pas de mise à
  // protéger.
  await join(nickname('Zoé'))
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()
  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()
  await page.getByRole('link', { name: "Ouvrir l'espace commissaire" }).click()
  await startTheGame(page, joinCode)

  const generate = page.getByRole('button', { name: /Générer le tour \d+/ })
  const number = Number(/\d+/.exec((await generate.textContent()) ?? '')?.[0])
  await generate.click()
  await page.getByRole('button', { name: `Publier le tour ${number}` }).click()

  await bettor.goto(`/e/${joinCode}/round`)

  const market = await bettor.locator('a.grid-duel').first().getAttribute('href')
  expect(market).not.toBeNull()

  // L'horloge se truque avant la navigation qui compte : le minuteur du
  // contrôleur doit naître sur la fausse.
  await bettor.clock.install()
  await bettor.goto(`${market}`)
  await bettor.waitForLoadState('networkidle')

  let loads = 0
  bettor.on('load', () => (loads += 1))

  const amount = bettor.locator('input[name="amount"]')
  await amount.click()

  // 61 s de silence, mais le montant est en cours de saisie : rien ne bouge.
  await bettor.clock.fastForward(61_000)
  expect(loads).toBe(0)

  // Le doigt quitte le champ : le tour suivant recharge.
  await amount.blur()
  await bettor.clock.fastForward(31_000)
  await expect.poll(() => loads).toBe(1)

  await stands.close()
})
