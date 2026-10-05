import { test as base, expect, type Page } from '@playwright/test'
import { readFileSync } from 'node:fs'

import { runConsole, STATE_FILE, type State } from './global-setup'

/**
 * Le décor commun des cas : le code de partie semé par `globalSetup`, et les
 * gestes qu'ils répètent — remplir le formulaire d'entrée, entrer.
 */

type Role = 'player' | 'spectator'

type Fixtures = {
  joinCode: string
  /** Un pseudo à soi, qui change à la reprise d'un cas. */
  nickname: (base: string) => string
  join: (nickname: string, role?: Role) => Promise<void>
}

export const test = base.extend<Fixtures>({
  joinCode: async ({}, use) => {
    const state = JSON.parse(readFileSync(STATE_FILE, 'utf8')) as State
    await use(state.joinCode)
  },

  nickname: async ({}, use, testInfo) => {
    // Une reprise rejoue le cas sur la même partie : le pseudo doit changer,
    // sinon il se heurte à celui qu'a laissé la tentative précédente.
    await use((name: string) => (0 === testInfo.retry ? name : `${name}-${testInfo.retry + 1}`))
  },

  join: async ({ page, joinCode }, use) => {
    await use(async (name: string, role: Role = 'player') => {
      await page.goto(`/j/${joinCode}`)
      await fillJoinForm(page, name, role)
      await page.getByRole('button', { name: 'Entrer dans la partie' }).click()
      await dismissTheRecoveryCode(page)
    })
  },
})

/**
 * Le formulaire d'entrée sans le bouton : pseudo, avatar, camp. Les radios
 * sont invisibles à l'écran (`opacity:0`), on clique donc les étiquettes —
 * exactement ce que fait un doigt, et ce qu'un test fonctionnel ne voit pas.
 */
export async function fillJoinForm(page: Page, nickname: string, role: Role = 'player'): Promise<void> {
  await page.fill('#nickname', nickname)
  await page.click('label[for="avatar-hibou"]')
  await page.click(`label[for="role-${role}"]`)
}

/**
 * Juste après l'entrée, le code de reprise s'affiche en plein écran (#192) :
 * il recouvre la page, et le geste suivant du cas toucherait l'écran du code.
 * On le ferme comme un joueur, d'un « C'est noté ».
 */
export async function dismissTheRecoveryCode(page: Page): Promise<void> {
  await page.waitForURL(/\/e\/[^/]+$/)

  const noted = page.getByRole('button', { name: 'C\'est noté' })

  if (0 < (await noted.count())) {
    await noted.click()
  }
}

/**
 * Le commissaire lance la partie depuis la direction — le geste sans lequel
 * aucun tour ne se génère depuis #96.
 *
 * Idempotent : la suite partage une seule partie, et le projet `partie` en
 * enchaîne plusieurs cas. Le premier lance, les suivants trouvent le bouton
 * « Passer à la phase suivante » à sa place et ne touchent à rien — passer à
 * la phase suivante fermerait le samedi.
 *
 * Il faut tenir le desk pour y arriver : à appeler après « Entrer comme commissaire ».
 * Le navigateur en revient sur la liste des tours, là où le cas reprend.
 *
 * Deux appuis depuis #147 : le lancement passe par l'écran qui dit ce qu'il
 * engage. Le premier est un **lien** — c'est cet écran-là qui porte le seul
 * formulaire qui écrit.
 */
export async function startTheGame(page: Page, joinCode: string): Promise<void> {
  await page.goto(`/e/${joinCode}/desk/direction`)

  // `exact` : « Relancer la partie » vit sur la même page depuis #147, et le
  // nom accessible s'apparie par sous-chaîne.
  const start = page.getByRole('link', { name: 'Lancer la partie', exact: true })

  if (0 < (await start.count())) {
    await start.click()
    await page.getByRole('button', { name: 'Confirmer le lancement' }).click()
  }

  await page.goto(`/e/${joinCode}/desk`)
}

/**
 * Les essais comptés par adresse IP survivent au cas de test : tous les
 * navigateurs de la suite partagent 127.0.0.1, et le limiteur garde ses jetons
 * cinq minutes. On repart de zéro, pour que l'ordre des cas ne décide de rien.
 *
 * Le limiteur par appareil, lui, se remet à zéro tout seul : chaque contexte de
 * navigateur arrive sans le cookie d'appareil.
 */
export function resetRateLimits(): void {
  runConsole('cache:pool:clear', 'cache.rate_limiter')
}

export { expect }
