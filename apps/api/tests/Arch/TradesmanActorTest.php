<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Událost řemeslníka bez stropu verdiktu je v logu jeho úkon v aplikaci (`domain_events.direct`, #2196, ADR 0049) a Bára
 * se o ní dozví jako „udělal v aplikaci“. Řemeslníka bez stropu proto skládá jen požadavek uživatele z aplikace
 * (`app/Http`). Kdo jedná za něj bez jeho požadavku, bere `Actor::onBehalfOfTradesman()` (#2201). Příkaz karty ho smí
 * jen vrátit z `actor()`, tomu dá strop `ProposalExecutor`; jinde v jeho složce by Bára úkon dostala dvakrát.
 */

/** Složky, kde řemeslníka bez stropu složit jde, a proč. */
const TRADESMAN_BUILDERS = [
    'app/Http/' => 'požadavek přihlášeného uživatele z aplikace',
    'app/Domain/Evals/' => 'svět evalů: předehra řemeslníka v aplikaci záměrně simuluje',
    'app/Domain/Actions/Actor.php' => 'továrna sama',
];

/** Příkazy karet: řemeslníka bez stropu smí složit jen metoda `actor()`, strop jejímu výsledku nastaví ProposalExecutor. */
const CARD_COMMANDS = 'app/Domain/Proposals/Commands/';

function buildsTradesman(string $code): bool
{
    return preg_match('/\bActor::tradesman\s*\(|\bnew\s+Actor\s*\(\s*(?:kind:\s*)?ActorKind::Tradesman\b/', PhpFiles::withoutComments($code)) === 1;
}

/** Kód příkazu karty bez metody `actor()`. Volání `actor()` v něm zůstane, `buildsOutsideActor` ho odmítne také. */
function withoutActorMethod(string $code): string
{
    $kept = '';
    $depth = null;
    $tokens = PhpToken::tokenize(PhpFiles::withoutComments($code));
    foreach ($tokens as $index => $token) {
        if ($depth === null && $token->is(T_FUNCTION) && ($tokens[$index + 2] ?? null)?->text === 'actor') {
            $depth = 0;
        }
        if ($depth === null) {
            $kept .= $token->text;

            continue;
        }
        // `{$x}` a `${x}` v řetězci končí stejnou závorkou jako blok, proto se počítají také.
        $depth += match ($token->text) {
            '{', '${' => 1,
            '}' => -1,
            default => 0,
        };
        if ($depth === 0 && in_array($token->text, ['}', ';'], true)) {
            $depth = null;
        }
    }

    return $kept;
}

/** Příkaz karty si řemeslníka bez stropu složí nebo vezme z vlastní `actor()` mimo exekutor. */
function buildsOutsideActor(string $code): bool
{
    $rest = withoutActorMethod($code);

    return buildsTradesman($rest) || preg_match('/(?:->|::)actor\s*\(/', $rest) === 1;
}

test('řemeslníka bez stropu skládá jen požadavek uživatele z aplikace', function () {
    $violations = [];
    foreach (PhpFiles::under('app') as $path => $code) {
        if (str_starts_with($path, CARD_COMMANDS)) {
            if (buildsOutsideActor($code)) {
                $violations[] = $path;
            }

            continue;
        }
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
    'konstruktor s pojmenovaným druhem' => ['new Actor(kind: ActorKind::Tradesman, companyId: $company, id: $user);', true],
    'za řemeslníka' => ['Actor::onBehalfOfTradesman($company, $user);', false],
    'komentář' => ['/** Actor::tradesman($company, $user) */', false],
]);

it('příkaz karty smí řemeslníka bez stropu jen vrátit z actor()', function (string $method, bool $builds) {
    $actor = 'public function actor(ApprovedCommand $command): Actor { if ($command->x) { $this->log("{$command->id}"); } return Actor::tradesman($command->companyId, $command->approvedBy); }';

    expect(buildsOutsideActor("<?php class SomeCommand { {$actor} {$method} }"))->toBe($builds);
})->with([
    'jen actor()' => ['public function execute(Actor $actor, ApprovedCommand $command): Result { return $this->actions->run($actor, $action); }', false],
    'řemeslník složený v execute()' => ['public function execute(Actor $actor, ApprovedCommand $command): Result { return $this->actions->run(Actor::tradesman($c, $u), $action); }', true],
    'vlastní actor() zavolaná v execute()' => ['public function execute(Actor $actor, ApprovedCommand $command): Result { return $this->actions->run($this->actor($command), $action); }', true],
    'za řemeslníka v execute()' => ['public function execute(Actor $actor, ApprovedCommand $command): Result { return $this->actions->run(Actor::onBehalfOfTradesman($c, $u), $action); }', false],
]);
