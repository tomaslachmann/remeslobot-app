<?php

use App\Domain\Events\EventType;
use App\Domain\Events\TellsConversation;
use App\Domain\Jobs\Events\JobCreated;
use Illuminate\Database\Eloquent\Model;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Conversation\ToldTestEvent;

/*
 * Typy událostí, o kterých se Bára dozví v rozhovoru jako o úkonu řemeslníka v aplikaci (#2196, ADR 0049 zásada 10).
 * Kontrakt `TellsConversation::toldFacts` platí pro každý přihlášený typ, proto ho hlídá test, ne jen komentář.
 * Že je událost opravdu jeho úkon, ne registrace ani ukázka, drží `TradesmanActorTest` a `NotAppActionTest` (#2201).
 */

/** @return list<class-string<TellsConversation>> přihlášené typy pod složkou `$dir` */
function toldEventTypes(string $dir): array
{
    return array_values(array_filter(PhpFiles::classesUnder($dir), fn (string $class) => class_exists($class) && is_subclass_of($class, TellsConversation::class)));
}

/**
 * Čím kód typu sahá jinam než do payloadu: databáze, fasády, modely Eloquentu (importované, plným jménem i ze stejného
 * jmenného prostoru) a kontejner. Čte jen soubor typu: podněty (`CuesJob`…), které model číst smějí, jsou v traitech.
 *
 * @return list<string>
 */
function readsBeyondPayload(string $code): array
{
    preg_match('/^namespace ([\w\\\\]+);/m', $code, $namespace);
    preg_match_all('/^use ([\w\\\\]+)(?: as \w+)?;/m', $code, $imports);
    $names = $imports[1];
    foreach (PhpToken::tokenize($code) as $token) {
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            $names[] = ltrim($token->text, '\\');
        } elseif ($token->is([T_STRING, T_NAME_QUALIFIED])) {
            $names[] = ($namespace[1] ?? '').'\\'.$token->text;
        }
    }
    $reads = array_filter($names, fn (string $name) => preg_match('/^(?:Illuminate\\\\(?:Database|Support\\\\Facades|Container)\\\\|DB$)/', $name) === 1
        || (class_exists($name) && is_subclass_of($name, Model::class)));

    return array_values(array_unique([...$reads, ...array_intersect(PhpFiles::calledFunctions($code), ['app', 'resolve'])]));
}

test('hledání přihlášený typ opravdu najde', function () {
    expect(toldEventTypes('tests/Support/Conversation'))->toBe([ToldTestEvent::class]);
});

test('přihlášený typ události čte jen payload: nemá konstruktor, databázi, Eloquent ani kontejner', function () {
    foreach ([...toldEventTypes('app/Domain'), ToldTestEvent::class] as $class) {
        $type = new ReflectionClass($class);

        expect($type->getConstructor())->toBeNull("{$class} nesmí mít konstruktor.")
            ->and(readsBeyondPayload((string) file_get_contents((string) $type->getFileName())))->toBe([], "{$class} smí číst jen payload.");
    }
});

test('rozhovor ani karty se k rozhovoru nepřihlašují: zpráva a odpověď na kartu v něm už záznam mají', function (string $dir) {
    $events = array_filter(PhpFiles::classesUnder($dir), fn (string $class) => class_exists($class) && is_subclass_of($class, EventType::class));

    expect($events)->not->toBe([], "V {$dir} nejsou žádné typy událostí, test nic nehlídá.")
        ->and(toldEventTypes($dir))->toBe([]);
})->with(['app/Domain/Conversation', 'app/Domain/Proposals']);

it('pozná typ, který sahá jinam než do payloadu', function (string $code, string $read) {
    expect(readsBeyondPayload("<?php\nnamespace App\\Domain\\Jobs;\n{$code}"))->toBe([$read]);
})->with([
    'fasáda DB' => ["use Illuminate\\Support\\Facades\\DB;\nDB::table('jobs');", 'Illuminate\Support\Facades\DB'],
    'DB plným jménem' => ["\\Illuminate\\Support\\Facades\\DB::table('jobs');", 'Illuminate\Support\Facades\DB'],
    'alias DB' => ["\\DB::table('jobs');", 'DB'],
    'importovaný model' => ["use App\\Domain\\People\\Person;\nPerson::query();", 'App\Domain\People\Person'],
    'přejmenovaný model' => ["use App\\Domain\\People\\Person as Someone;\nSomeone::query();", 'App\Domain\People\Person'],
    'model ze stejného jmenného prostoru' => ['Job::query();', 'App\Domain\Jobs\Job'],
    'kontejner' => ['app(Jobs::class);', 'app'],
    'kontejner přes resolve' => ['\resolve(Jobs::class);', 'resolve'],
]);

it('typ, který payload jen čte, neodmítne', function () {
    $code = (string) file_get_contents((string) (new ReflectionClass(JobCreated::class))->getFileName());

    expect(readsBeyondPayload($code))->toBe([]);
});
