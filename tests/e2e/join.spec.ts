import { expect, fillJoinForm, test } from './betclash'

/**
 * Entrer dans la partie depuis un vrai navigateur (doc/05-flow-invitation.md
 * §3). `tests/Functional/JoinTest.php` couvre déjà ce que devient la base ;
 * ce qui se joue ici, c'est l'écran : des radios qu'on ne peut atteindre que
 * par leur étiquette, une redirection suivie, un formulaire qui revient garni.
 */

test('On entre en joueur, et la cagnotte de départ est là', async ({ page, join, joinCode, nickname }) => {
  const me = nickname('Bob')
  await join(me)

  await expect(page).toHaveURL(`/e/${joinCode}`)
  await expect(page.locator('.identity__nickname')).toHaveText(me)
  await expect(page.locator('.identity__avatar')).toHaveText('🦉')
  await expect(page.locator('.wallet')).toContainText('100')
})

test('« Je regarde » mène au même écran', async ({ page, join, joinCode, nickname }) => {
  const me = nickname('Alice')
  await join(me, 'spectator')

  await expect(page).toHaveURL(`/e/${joinCode}`)
  await expect(page.locator('.identity__nickname')).toHaveText(me)
  // Le spectateur parie : il reçoit la même cagnotte que le joueur
  // (`OnParticipantJoined`, doc/13-tickets.md MVP-07).
  await expect(page.locator('.wallet')).toContainText('100')
})

test('Un pseudo vide ne quitte pas le formulaire', async ({ page, joinCode }) => {
  await page.goto(`/j/${joinCode}`)
  await page.click('label[for="avatar-hibou"]')
  await page.getByRole('button', { name: 'Entrer dans la partie' }).click()

  // Le navigateur bloque avant l'envoi : rien ne part, on ne bouge pas.
  await expect(page).toHaveURL(`/j/${joinCode}`)
  await expect(page.locator('#nickname')).toHaveJSProperty('validity.valueMissing', true)
})

test('Un pseudo déjà pris revient dans un formulaire garni', async ({ page, browser, join, joinCode, nickname }) => {
  const taken = nickname('Bébé')
  await join(taken)
  await expect(page).toHaveURL(`/e/${joinCode}`)

  // Un autre téléphone, donc un autre cookie : le même pseudo, écrit autrement.
  const other = await browser.newContext()
  const second = await other.newPage()
  await second.goto(`/j/${joinCode}`)
  await fillJoinForm(second, taken.toUpperCase())
  await second.getByRole('button', { name: 'Entrer dans la partie' }).click()

  await expect(second).toHaveURL(`/j/${joinCode}`)
  await expect(second.locator('.field__error')).toContainText('déjà dans la partie')
  // Ce qu'on avait tapé est toujours là : on corrige, on ne recommence pas.
  await expect(second.locator('#nickname')).toHaveValue(taken.toUpperCase())

  await other.close()
})
