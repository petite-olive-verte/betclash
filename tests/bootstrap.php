<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

// bootEnv() normalise APP_DEBUG en '1' ou '0' : on compare donc à la chaîne.
if ('1' === ($_SERVER['APP_DEBUG'] ?? '0')) {
    umask(0000);
}
