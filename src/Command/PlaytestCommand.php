<?php

declare(strict_types=1);

namespace App\Command;

use App\DataFixtures\ChristmasFixtures;
use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Service\JoinEvent;
use App\Module\Core\Service\RecoveryLink;
use App\Shared\Config\BetclashConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Monter une partie de test, jetable, à côté de l'Olympiade (MVP-27b, #118).
 *
 * Elle porte le même programme et le même catalogue que l'édition, sous son
 * propre slug daté : rien n'est effacé, et deux répétitions cohabitent en base.
 *
 * Le commissaire de la répétition entre ici en **joueur**, comme celui de
 * l'Olympiade, qui joue lui aussi (doc/04-flow-utilisateurs.md §2) : il est
 * apparié, il parie et il vote. Il reçoit un lien de reprise : sa fenêtre
 * s'ouvre dessus et le voilà connecté en un clic (ADR-014). La session ainsi
 * ouverte n'est pas staff : le desk se gagne toujours par le mot de passe, et
 * c'est voulu.
 *
 * ADR-014 veut ce lien montré en QR, sans lien cliquable : c'est une règle du
 * **desk**, où le QR se photographie par-dessus une épaule. Ici la salle est un
 * terminal sur la machine du testeur, et l'URL est justement ce qu'un script
 * doit pouvoir ouvrir. Elle garde ses deux verrous : dix minutes, un seul usage.
 *
 * `--format=shell` rend la même chose en `CLE=valeur`, une par ligne : c'est
 * ce que lit `bin/playtest` pour ouvrir les fenêtres.
 *
 * `--noel` monte à la place l'Olympiade de Noël (#282) : ses quatre phases,
 * ses trois jeux, ses vingt joueurs déjà placés en quatre équipes, et ses
 * titres dans l'ordre de la cérémonie. L'Arbitre y entre en **spectateur** :
 * il tient le desk et ne vote pas pour un slogan ; s'il ne parie pas, il ne
 * fausse aucun classement.
 *
 * `--joueurs=N` y règle l'effectif (#292) : N joueurs, un quart par équipe.
 * Hors `--noel`, l'option est refusée : la partie ordinaire n'a pas d'équipes
 * à remplir.
 *
 * Le résumé donne, pour chaque joueur, son lien de reprise : ouvert, il montre
 * « Tu reprends la place de … », et un clic connecte la fenêtre (dix minutes,
 * un seul usage). Il donne aussi son code de reprise, pour reprendre sa place
 * plus tard, pseudo tapé sur la page d'arrivée. ADR-044 veut ce code montré
 * une fois, à son seul porteur ; ici les joueurs sont fictifs et le testeur
 * tient tous les téléphones. `--format=shell` ne l'imprime pas, et rien ne
 * l'écrit sur le disque : chaque joueur y ajoute seulement une ligne
 * `PLAYER=équipe|pseudo|lien` après les clés, où `bin/playtest-noel` ouvre une
 * fenêtre par joueur.
 */
#[AsCommand(
    name: 'betclash:playtest',
    description: 'Crée une partie de test jetable, avec son Arbitre et ses URL',
)]
final class PlaytestCommand extends Command
{
    /**
     * Le contrat de `--format=shell`, dans l'ordre d'impression. Il vit ici et
     * nulle part ailleurs : `bin/playtest` lit ces clés, et son test s'en sert
     * pour fabriquer sa doublure de console.
     *
     * @var list<string>
     */
    public const array SHELL_KEYS = ['CODE', 'JOIN_URL', 'ARBITRE_URL', 'MASTER_URL', 'STAFF_URL', 'DESK_URL', 'DIRECTION_URL'];

    /** Le commissaire de la répétition, tel que la salle le lit. */
    private const string REFEREE_NICKNAME = 'Arbitre';

    /** Son avatar n'a pas à être choisi, il a juste à exister. */
    private const string REFEREE_AVATAR = 'hibou';

    public function __construct(
        private readonly OlympiadeFixtures $fixtures,
        private readonly ChristmasFixtures $christmas,
        private readonly JoinEvent $join,
        private readonly RecoveryLink $links,
        private readonly UrlGeneratorInterface $urls,
        private readonly BetclashConfig $config,
        #[Autowire('%env(BETCLASH_MASTER_TOKEN)%')]
        private readonly string $masterToken,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'humain ou shell', 'humain');
        $this->addOption('noel', null, InputOption::VALUE_NONE, 'l\'Olympiade de Noël : slogans, matchs d\'équipe, vote du slogan, cérémonie');
        $this->addOption('joueurs', null, InputOption::VALUE_REQUIRED, 'avec --noel seulement : l\'effectif, un multiple de 4 entre 4 et 20 (20 par défaut)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Une partie jetable n'a rien à faire dans la base du week-end : le
        // garde-fou regarde l'environnement, le seul signal dont la commande
        // dispose depuis la console.
        if ('prod' === $this->environment) {
            $io->error('Cette commande monte une partie de test : elle ne tourne pas en production.');

            return Command::FAILURE;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone($this->config->event->timezone));
        $players = [];

        if (true !== $input->getOption('noel') && null !== $input->getOption('joueurs')) {
            $io->error('--joueurs règle l\'effectif de l\'Olympiade de Noël : il ne vaut qu\'avec --noel.');

            return Command::FAILURE;
        }

        if (true === $input->getOption('noel')) {
            $perTeam = $this->perTeam($input->getOption('joueurs') ?? (string) (4 * ChristmasFixtures::PER_TEAM));

            if (null === $perTeam) {
                $io->error(\sprintf('L\'Olympiade de Noël se joue à 4 équipes égales : un effectif multiple de 4, entre 4 et %d.', 4 * ChristmasFixtures::PER_TEAM));

                return Command::FAILURE;
            }

            ['event' => $event, 'players' => $players] = $this->christmas->load($this->slug($now), $this->name($now, 'Olympiade de Noël · test'), $perTeam);
            $role = ParticipantRole::Spectator;
        } else {
            $event = $this->fixtures->load($this->slug($now), $this->name($now));
            $role = ParticipantRole::Player;
        }

        $referee = ($this->join)($event, Nickname::fromString(self::REFEREE_NICKNAME), self::REFEREE_AVATAR, $role);

        $values = $this->values($event, $this->links->issue($referee->participant));
        $phones = \array_map(
            fn (array $player): array => [...$player, 'link' => $this->links->issue($player['participant'])],
            $players,
        );

        if ('shell' === $input->getOption('format')) {
            foreach (self::SHELL_KEYS as $key) {
                $output->writeln($key.'='.$values[$key]);
            }

            foreach ($phones as $phone) {
                $output->writeln(\sprintf('PLAYER=%s|%s|%s', $phone['team'], $phone['participant']->getNickname(), $phone['link']));
            }

            return Command::SUCCESS;
        }

        $this->summary($io, $event, $values);

        if ([] !== $phones) {
            $this->teams($io, $phones);
        }

        return Command::SUCCESS;
    }

    /**
     * Toutes les URL passent par le générateur, jamais par concaténation : le
     * jeton du mur est un paramètre de route, donc encodé. Concaténé, une
     * espace ou un `&` casserait la requête et `hash_equals` refuserait l'écran.
     *
     * @return array<string, string>
     */
    private function values(Event $event, string $recovery): array
    {
        $code = $event->getJoinCode()->value;

        return [
            'CODE' => $code,
            'JOIN_URL' => $this->url('join', ['code' => $code]),
            'ARBITRE_URL' => $recovery,
            'MASTER_URL' => $this->url('master', ['code' => $code, 't' => $this->masterToken]),
            'STAFF_URL' => $this->url('staff', ['code' => $code]),
            'DESK_URL' => $this->url('desk', ['code' => $code]),
            'DIRECTION_URL' => $this->url('desk_direction', ['code' => $code]),
        ];
    }

    /**
     * @param array<string, string> $values
     */
    private function summary(SymfonyStyle $io, Event $event, array $values): void
    {
        $io->success(\sprintf('« %s » est prête — code %s.', $event->getName(), $values['CODE']));
        $io->definitionList(
            ['Code de partie' => $values['CODE']],
            ['Joueurs' => $values['JOIN_URL']],
            ['Arbitre' => $values['ARBITRE_URL']],
            ['Écran maître' => $values['MASTER_URL']],
            ['Staff' => $values['STAFF_URL']],
            ['Espace commissaire' => $values['DESK_URL']],
            ['Direction' => $values['DIRECTION_URL']],
        );
        $io->writeln([
            ' Le lien Arbitre vaut dix minutes et ne sert qu\'une fois : ouvre-le en premier.',
            ' L\'espace commissaire s\'ouvre ensuite sur la page Staff, avec le mot de passe de BETCLASH_STAFF_PASSWORD.',
            '',
        ]);
    }

    /**
     * L'effectif demandé, en joueurs par équipe ; nul s'il ne se partage pas
     * en quatre équipes égales.
     */
    private function perTeam(mixed $players): ?int
    {
        if (!\is_string($players) || 1 !== \preg_match('/^\d+$/', $players)) {
            return null;
        }

        $players = (int) $players;

        return 0 === $players % 4 && $players >= 4 && $players <= 4 * ChristmasFixtures::PER_TEAM ? \intdiv($players, 4) : null;
    }

    /**
     * Les joueurs de l'Olympiade de Noël, par équipe, avec de quoi prendre leur
     * téléphone : leur lien de reprise tout de suite, leur code ensuite.
     *
     * @param list<array{team: string, participant: Participant, code: string, link: string}> $phones
     */
    private function teams(SymfonyStyle $io, array $phones): void
    {
        $io->section('Les joueurs');
        $io->table(
            ['Équipe', 'Pseudo', 'Code de reprise'],
            \array_map(static fn (array $phone): array => [$phone['team'], $phone['participant']->getNickname(), $phone['code']], $phones),
        );

        $io->section('Leurs liens de reprise');

        foreach ($phones as $phone) {
            $io->writeln(\sprintf(' %s · %s', $phone['participant']->getNickname(), $phone['link']));
        }

        $io->writeln([
            '',
            ' Un lien ouvert montre « Tu reprends la place de … » : un clic sur « Reprendre ma place » connecte la fenêtre, dans les dix minutes, une seule fois.',
            ' Ensuite, pour reprendre un téléphone : la page Joueurs, son pseudo, puis son code et « Reprendre ma place ».',
            ' L\'Arbitre est spectateur : il tient l\'espace commissaire, ne vote pas pour un slogan, et ne parie pas pour ne pas fausser le classement des parieurs.',
            ' Un navigateur ne tient qu\'un joueur : une fenêtre privée ou un profil par téléphone simulé.',
            '',
        ]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters): string
    {
        return $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Daté dans le fuseau de l'évènement, et non en UTC : c'est une étiquette
     * que le testeur relit dans `var/playtest/`, pas un instant stocké.
     *
     * Le suffixe aléatoire tient `uniq_core_event_slug` quand deux lancements
     * tombent dans la même seconde — deux tests à la suite, par exemple.
     */
    private function slug(\DateTimeImmutable $now): string
    {
        return \sprintf('playtest-%s-%s', $now->format('Ymd-His'), \bin2hex(\random_bytes(2)));
    }

    private function name(\DateTimeImmutable $now, string $prefix = 'Partie de test'): string
    {
        return \sprintf('%s · %s', $prefix, $now->format('d/m H:i'));
    }
}
