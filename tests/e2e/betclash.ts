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
