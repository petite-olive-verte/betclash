import { expect, startTheGame, test } from './betclash'

/**
 * La relance de la partie depuis le desk (#147).
 *
 * `tests/Functional/RestartEventTest.php` et `DeskEngagementTest.php` couvrent
 * déjà ce que la base en fait et ce que chaque route répond. Ce qui se joue ici
 * est ce qu'eux rendent mal : un formulaire en deux temps dont le second écran
 * réclame une saisie, une redirection suivie, et surtout **la session qui
 * survit** — le même navigateur, le même cookie, et le desk encore ouvert sur
 * une autre partie.
 *
 * Ce cas passe en dernier, dans son propre projet : il remet la partie à zéro,
 * et tout cas qui suivrait sur une partie lancée trouverait un lobby.
 */

// Le mot de passe du desk, tel que `.env` le pose pour le développement.
const PASSWORD = 'change-moi'

test('Le commissaire relance la partie, et son desk lui reste', async ({
  page,
  join,
  joinCode,
  nickname,
}) => {
  const commissaire = nickname('Hortense')

  await join(commissaire)
  await page.getByRole('link', { name: 'Je suis commissaire' }).click()
  await page.fill('#password', PASSWORD)
  await page.getByRole('button', { name: 'Entrer comme commissaire' }).click()
  await page.getByRole('link', { name: "Ouvrir l'espace commissaire" }).click()

  await startTheGame(page, joinCode)
  await page.goto(`/e/${joinCode}/desk/direction`)

  await page.getByRole('link', { name: 'Relancer la partie' }).click()

  // L'écran dit ce qu'il engage, et ne relance rien tant qu'on n'a pas retapé
  // le code de partie.
  await expect(page.locator('.header__title')).toHaveText('Relancer la partie')
  await expect(page.locator('.engage')).toContainText('Tout repart de zéro')
  await expect(page.locator('.engage')).toContainText('personne ne retape rien')

  // Un code qui n'est pas le bon ne relance rien, et le dit.
  await page.fill('input[name="code"]', 'ZZZZZZ')
  await page.getByRole('button', { name: 'Confirmer la relance' }).click()
  await expect(page.locator('.field__error')).toContainText('code de partie')

  // Le bon code, en minuscules : la saisie est tolérante comme celle du lobby.
  await page.fill('input[name="code"]', joinCode.toLowerCase())
  await page.getByRole('button', { name: 'Confirmer la relance' }).click()

  // Même adresse, donc même code de partie : c'est toute la promesse du geste.
  await expect(page).toHaveURL(`/e/${joinCode}/desk/direction`)

  // Le desk n'a pas été perdu — aucun mot de passe redemandé — et la partie
  // neuve attend d'être lancée.
  await expect(page.locator('.list__empty')).toContainText("n'est pas lancée")
  await expect(page.getByRole('link', { name: 'Lancer la partie', exact: true })).toBeVisible()

  // Le joueur est toujours là, sous son pseudo, sans avoir rien retapé.
  await expect(page.locator('.roster__row').filter({ hasText: commissaire })).toHaveCount(1)

  // Et le code de l'archive reste lisible, pour l'exporter plus tard.
  await expect(page.locator('.lineage .row').first()).toContainText('Code ')

  // Son téléphone de joueur retrouve la partie neuve à la même adresse, et il y
  // trouve le lobby : la partie neuve attend d'être lancée.
  await page.goto(`/e/${joinCode}`)
  await expect(page).toHaveURL(`/e/${joinCode}`)
  await expect(page.locator('#lobby-list')).toBeVisible()
})
