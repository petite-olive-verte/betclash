import { defineConfig, devices } from '@playwright/test'

/**
 * La suite de bout en bout tourne **chez le développeur et chez l'agent**,
 * avant le push — jamais en CI : `ci.yml` garde ses quatre jobs
 * (doc/09-ci-cd.md §1.1). Un test qui casse doit bloquer celui qui code, pas
 * une pull request déjà ouverte.
 *
 * Ce qu'elle couvre : ce qui a besoin d'un vrai navigateur — un formulaire en
 * plusieurs temps, une redirection suivie, un écran d'erreur, un choix qui ne
 * se fait qu'en cliquant un label. Ce qu'elle ne couvre pas : le temps réel.
 * Il n'y a pas de hub Mercure ici (voir `MERCURE_PUBLIC_URL` plus bas), et la
 * couverture du direct reste celle des tests fonctionnels et de `SpyHub`.
 *
 * Une exception depuis MVP-28 : le filet de secours est le comportement **hors**
 * hub — l'écran qui ne reçoit plus rien se recharge tout seul. L'absence de hub
 * le rend observable sans rien simuler, donc c'est le seul morceau du temps réel
 * que cette suite puisse voir.
 */

// Le port de la suite n'est pas celui de `make up` : les deux doivent pouvoir
// tourner côte à côte sur la même machine.
const port = Number(process.env.E2E_PORT ?? 8001)
const baseURL = `http://127.0.0.1:${port}`

/**
 * L'application sert la suite en environnement `test`, et c'est délibéré :
 * c'est le seul environnement où `SpyHub` remplace le hub Mercure
 * (`config/services_test.yaml`). Sans lui, la moindre entrée dans la partie
 * publierait vers un hub absent et répondrait 500.
 *
 * `MERCURE_PUBLIC_URL` est ramenée sur l'origine de l'application : le bundle
 * Mercure refuse de poser son cookie d'abonnement pour un hub d'un autre
 * domaine que celui de la requête. L'URL ne mène à rien — c'est le point : les
 * écrans se rendent, l'`EventSource` ne reçoit jamais rien.
 *
 * `DATABASE_URL` n'est pas forcée : la suite prend celle de l'environnement,
 * comme `phpunit`. En environnement `test`, Doctrine y ajoute le suffixe
 * `_test` (`config/packages/doctrine.yaml`), donc la base de bout en bout est
 * celle de la suite fonctionnelle — dont `globalSetup` refait le schéma.
 */
const serverEnv = {
  APP_ENV: 'test',
  MERCURE_PUBLIC_URL: `${baseURL}/.well-known/mercure`,
}

/** Les cas qui ont besoin d'une partie lancée, et eux seuls. */
const LAUNCHED = [
  'desk-round.spec.ts',
  'desk-scoring.spec.ts',
  'fallback-refresh.spec.ts',
  'master-screen.spec.ts',
]

/**
 * Le cas qui remet la partie à zéro (#147). Il passe **après** tous les
 * autres : il archive la partie lancée et rend un lobby sous le même code, donc
 * tout cas qui le suivrait sur une partie lancée deviendrait faux sans le dire.
 */
const RESTART = ['desk-restart.spec.ts']

export default defineConfig({
  testDir: 'tests/e2e',
  globalSetup: './tests/e2e/global-setup.ts',

  // Une seule base, un seul serveur, des limiteurs de débit partagés : les cas
  // se marchent dessus dès qu'ils sont concurrents.
  workers: 1,
  fullyParallel: false,
  retries: 1,

  reporter: [['list']],

  use: {
    baseURL,
    locale: 'fr-FR',
    timezoneId: 'Europe/Paris',
    // Traces et vidéos gardées sur échec, pour relire ce qui s'est passé
    // (doc/09-ci-cd.md §5).
    trace: 'retain-on-failure',
    video: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },

  /**
   * Deux projets, et un seul navigateur : Chromium, le seul de l'image. Ce
   * qui les sépare, c'est le **moment** de la partie qu'ils décrivent.
   *
   * La suite partage une seule base et une seule partie, semée par
   * `globalSetup`. Depuis #96 elle a donc un avant et un après : une partie
   * lancée fait entrer tout arrivant comme spectateur
   * (doc/05-flow-invitation.md §4), donc un cas qui la lance rendrait faux,
   * sans le dire, « on entre en joueur » et le lobby maître. `salle` passe
   * d'abord, `partie` en dépend et suit.
   *
   * Seul `partie` est énuméré, et `salle` prend tout le reste : un cas neuf
   * tombe donc dans la salle plutôt que dans aucun projet — il tournerait
   * sinon nulle part, sans que rien ne le dise.
   *
   * `relance` ferme la marche, pour la même raison poussée d'un cran : il
   * archive la partie et rend un lobby, donc rien ne peut passer après lui
   * (#147).
   */
  projects: [
    {
      name: 'salle',
      testIgnore: [...LAUNCHED, ...RESTART],
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'partie',
      testMatch: LAUNCHED,
      dependencies: ['salle'],
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'relance',
      testMatch: RESTART,
      dependencies: ['partie'],
      use: { ...devices['Desktop Chrome'] },
    },
  ],

  webServer: {
    // Symfony CLI garde trace du dernier serveur lancé pour ce dossier : sans
    // ce `stop`, un run interrompu empêche le suivant de démarrer.
    command: `symfony server:stop >/dev/null 2>&1; symfony server:start --port=${port} --no-tls --allow-http --no-workers`,
    url: baseURL,
    // On ne réutilise jamais un serveur déjà là : il servirait l'environnement
    // de développement, donc la mauvaise base et un vrai hub.
    reuseExistingServer: false,
    timeout: 60_000,
    // Le serveur bavarde à chaque requête : ses journaux sont dans
    // `var/log/test.log`, pas au milieu du rapport de tests.
    stdout: 'ignore',
    stderr: 'ignore',
    env: serverEnv,
  },
})
