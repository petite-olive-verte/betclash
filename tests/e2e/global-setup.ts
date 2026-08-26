import { execFileSync } from 'node:child_process'
import { mkdirSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'

/**
 * L'état de départ de la suite, écrit une fois puis relu par chaque cas.
 *
 * Le code de partie n'est pas fixe : `OlympiadeFixtures` en tire un au hasard,
 * et c'est très bien — un code figé dans les tests serait un code figé tout
 * court. On sème donc ici, et on note ce que la commande annonce.
 */
export const STATE_FILE = resolve(__dirname, '../../var/e2e/partie.json')

export type State = { joinCode: string }

const PROJECT_DIR = resolve(__dirname, '../..')

/**
 * Une commande console, en environnement `test`, avec la sortie rendue lisible
 * — ni couleurs, ni retour à la ligne au milieu du code de partie.
 */
export function runConsole(...args: string[]): string {
  return execFileSync('php', ['bin/console', '--no-ansi', '--no-interaction', ...args], {
    cwd: PROJECT_DIR,
    encoding: 'utf8',
    env: { ...process.env, APP_ENV: 'test', COLUMNS: '200' },
  })
}

export default function globalSetup(): void {
  // La base de bout en bout est celle de la suite fonctionnelle : on en refait
  // le schéma, sinon on hériterait des participants du run précédent — et les
  // pseudos sont uniques par partie.
  runConsole('doctrine:database:create', '--if-not-exists')
  runConsole('doctrine:schema:drop', '--force', '--full-database')
  runConsole('doctrine:schema:create')

  const seeded = runConsole('betclash:seed')
  const found = /Code de partie\s+([A-Z2-9]{6})/.exec(seeded)

  if (null === found) {
    throw new Error(`« betclash:seed » n'a pas annoncé de code de partie :\n${seeded}`)
  }

  mkdirSync(dirname(STATE_FILE), { recursive: true })
  writeFileSync(STATE_FILE, `${JSON.stringify({ joinCode: found[1] } satisfies State, null, 2)}\n`)
}
