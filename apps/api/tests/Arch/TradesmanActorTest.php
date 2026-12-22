<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Událost řemeslníka bez stropu verdiktu je v logu jeho úkon v aplikaci (`domain_events.direct`, #2196, ADR 0049) a Bára
 * se o ní dozví jako „udělal v aplikaci“. Řemeslníka bez stropu proto skládá jen požadavek uživatele z aplikace
 * (`app/Http`). Kdo jedná za něj bez jeho požadavku, bere `Actor::onBehalfOfTradesman()` (#2201).
 */

/** Složky, kde řemeslníka bez stropu složit jde, a proč. */
const TRADESMAN_BUILDERS = [
    'app/Http/' => 'požadavek přihlášeného uživatele z aplikace',
    'app/Domain/Proposals/Commands/' => 'příkaz karty: strop nastaví ProposalExecutor',
    'app/Domain/Evals/' => 'svět evalů: předehra řemeslníka v aplikaci záměrně simuluje',
    'app/Domain/Actions/Actor.php' => 'továrna sama',
];

function buildsTradesman(string $code): bool
{
    return preg_match('/\bActor::tradesman\s*\(|\bnew\s+Actor\s*\(\s*(?:kind:\s*)?ActorKind::Tradesman\b|\bself::tradesman\s*\(/', PhpFiles::withoutComments($code)) === 1;
}

test('řemeslníka bez stropu skládá jen požadavek uživatele z aplikace', function () {
    $violations = [];
    foreach (PhpFiles::under('app') as $path => $code) {
        if (buildsTradesman($code) && ! array_any(array_keys(TRADESMAN_BUILDERS), fn (string $allowed) => str_starts_with($path, $allowed))) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('pozná složeného řemeslníka, ne jednání za něj ani komentář', function (string $code, bool $builds) {
    expect(buildsTradesman('<?php '.$code))->toBe($builds);
})->with([
    'továrna' => ['Actor::tradesman($company, $user);', true],
    'odkaz na továrnu' => ['Actor::tradesman(...);', true],
    'konstruktor' => ['new Actor(ActorKind::Tradesman, $company, $user);', true],
    'za řemeslníka' => ['Actor::onBehalfOfTradesman($company, $user);', false],
    'komentář' => ['/** Actor::tradesman($company, $user) */', false],
]);
