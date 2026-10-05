<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Le retour n'est pas parti, et on le sait (#249) : GitHub l'a refusé, ou un
 * autre envoi occupait la place. Le message est destiné au joueur, tel quel.
 */
final class FeedbackNotFiled extends \RuntimeException
{
}
