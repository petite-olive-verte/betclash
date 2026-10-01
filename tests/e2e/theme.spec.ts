import { expect, test } from './betclash'

/**
 * Le joueur choisit son mode depuis ses paramètres (#139, #188), et le choix
 * le suit.
 *
 * `tests/Functional/ThemeTest.php` couvre déjà la résolution côté serveur —
 * qui décide, ce que le cookie garde, ce que le mur ignore. Ce qui se joue ici
 * ne se voit que dans un vrai navigateur : l'attribut vit sur `<body>`, et
 * c'est **Turbo** qui doit le faire suivre. Posé sur `<html>`, il survivrait à
 * la redirection du réglage sans jamais changer, et le choix ne prendrait qu'au
 * prochain rechargement dur — un test fonctionnel, qui ne rejoue pas Turbo, ne
 * verrait rien.
 */

test('Le joueur pose son mode, et il tient au fil des pages', async ({ page, join, joinCode, nickname }) => {
  await join(nickname('Séraphine'))

  // L'entrée redirige vers le lobby : partir avant qu'elle aboutisse fait
  // courir les deux navigations, et c'est le lobby qui gagne.
  await expect(page).toHaveURL(`/e/${joinCode}`)

  await page.goto(`/e/${joinCode}/settings`)

  const mode = page.locator('#settings-display')
  await expect(mode).toBeVisible()

  // La partie de la suite se joue de jour comme de nuit selon l'heure réelle :
  // on ne présume pas du défaut, on vérifie qu'un choix le remplace.
  await mode.getByRole('button', { name: 'Sombre' }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/settings`)
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'dark')
  await expect(mode.getByRole('button', { name: 'Sombre' })).toHaveAttribute('aria-pressed', 'true')

  // Le passage d'une page à l'autre est une visite Turbo : c'est elle qui doit
  // reposer l'attribut du nouveau document.
  await page.getByRole('link', { name: 'Classements' }).click()
  await expect(page).toHaveURL(`/e/${joinCode}/rankings`)
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'dark')

  // Et le clair se pose de la même façon, depuis la page où le réglage vit :
  // « Moi », puis ses paramètres.
  await page.getByRole('link', { name: 'Moi' }).click()
  await page.getByRole('link', { name: 'Paramètres' }).click()
  await mode.getByRole('button', { name: 'Clair' }).click()
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'light')

  await page.getByRole('link', { name: 'Grille' }).click()
  await expect(page.locator('body')).toHaveAttribute('data-theme', 'light')
})
