<?php

declare(strict_types=1);

/*
 * Style du dépôt, tel que fixé par doc/09-ci-cd.md §5 : le préréglage Symfony,
 * sa variante « risky », le typage strict partout, les classes finales et
 * l'appel natif des fonctions internes.
 *
 * `final_class` laisse volontairement de côté les classes abstraites et les
 * entités Doctrine : le fixer les reconnaît lui-même, rien à exclure ici.
 */

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude([
        'var',
        'vendor',
        'assets/vendor',
    ])
    ->notPath([
        'config/bundles.php',
        'config/preload.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        'final_class' => true,
        'native_function_invocation' => ['include' => ['@internal'], 'scope' => 'namespaced'],
    ])
    ->setFinder($finder)
;
