<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Diktuju (#181, návrh §2.2 V2): zpráva zákazníkovi na pokyn řemeslníka stojí na tvrzení `tradesman_said`
 * a kontrolní volání ji porovná s tím, co řekl. Šev tahu řemeslníka s falešným modelem: co kontrola najde,
 * kartu nezaloží; zákazník dostane jen schválený text a diktát nikdy; opora je jen zpráva řemeslníka
 * v jeho rozhovoru a jeho firmě. Kvalitu kontroly na skutečném modelu měří eval (TODO(#746)).
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    saidDrain();
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    $this->room = (string) Rooms::sms($this->scene->company, '+420777555444', 'Kdy dorazíte?')->roomId;
    saidDrain();
});

const SAID_INSTRUCTION = 'Napiš Novákové, že přijdu v úterý v devět.';

const SAID_TEXT = 'Pan Hájek přijde v úterý v devět.';

function saidDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Volání nástroje: tvrzení dodá `$claims` až v čase volání (ID vzniknou, až řemeslník napíše).
 *
 * @param  Closure(): list<array<string, mixed>>  $claims
 */
function saidCall(Closure $claims, string $text = SAID_TEXT, string $id = 'call_draft'): Closure
{
    return fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Jana Nováková', 'text' => $text, 'claims' => $claims()], id: $id);
}

/** Tvrzení o poslední zprávě řemeslníka scény, až v čase volání. */
function saidClaims(Appointments $scene): Closure
{
    return fn () => TradesmanTurns::saidClaims($scene);
}

/**
 * Data, která dostala kontrolní volání proti diktátu, v pořadí volání.
 *
 * @return list<array<string, mixed>>
 */
function saidChecks(FakeModel $model): array
{
    $checks = array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === DictatedMessageCheck::NAME);

    return array_values(array_map(fn (Prompt $prompt) => json_decode(explode("\n", $prompt->messages[0]->content[0]->text, 2)[1], true, flags: JSON_THROW_ON_ERROR), $checks));
}

/**
 * Výsledky volání nástroje, jak je dostal model, bez poznámky tahu o zbývajících voláních.
 *
 * @return list<string>
 */
function saidResults(FakeModel $model): array
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== DictatedMessageCheck::NAME));

    return array_map(fn (Prompt $prompt) => explode("\n\nV tomto tahu", array_last($prompt->messages)->content[0]->content)[0], array_slice($turn, 1));
}

/** @return list<array<string, mixed>> */
function saidCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->map(fn (object $card) => (array) $card)->all());
}

/** @return list<string> těla odchozích zpráv firmy */
function saidOutbound(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->pluck('body')->all());
}

it('diktát: kontrola dostane zprávu a jeho slova, karta má jen zprávu a zákazník po schválení dostane jen ji', function () {
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall(saidClaims($this->scene)), ReplyTurns::checkPasses(), Reply::withText('Máš to ke schválení.')]);
    saidDrain();
    $entry = TradesmanTurns::lastSaid($this->scene);
    $card = saidCards($this->scene)[0];

    expect(json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR)[0]['id'])->toBe($entry)
        ->and(saidChecks($model))->toHaveCount(1)
        ->and(saidChecks($model)[0])->toBe(['message' => SAID_TEXT, 'dictation' => [['conversation_entry_id' => $entry, 'said' => SAID_INSTRUCTION]], 'tradesman_name' => CompanyContext::run($this->scene->company->id, fn () => TradesmanProfile::accountName($this->scene->workerId))])
        ->and(saidResults($model))->toBe([DraftCustomerMessageTool::READY])
        ->and(saidOutbound($this->scene))->toBe([])
        ->and($card['payload'])->not->toContain('přijdu')->not->toContain('Napiš');

    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $card['id'], ['decision' => 'approve']);
    saidDrain();

    expect(saidOutbound($this->scene))->toBe([SAID_TEXT]);
});

it('co řemeslník neřekl, kontrola zastaví: karta nevznikne a model dostane nález; opravená zpráva kartu založí', function () {
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [
        saidCall(saidClaims($this->scene), 'Pan Hájek přijde v úterý v devět, oprava vyjde na 5 000 Kč.', 'call_1'),
        ReplyTurns::checkFinds('oprava vyjde na 5 000 Kč'),
        saidCall(saidClaims($this->scene), SAID_TEXT, 'call_2'),
        ReplyTurns::checkPasses(),
        Reply::withText('Máš to ke schválení.'),
    ]);
    saidDrain();

    expect(saidResults($model))->toBe(['Karta nevznikla, tohle ve zprávě řemeslník neřekl: oprava vyjde na 5 000 Kč. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.', DraftCustomerMessageTool::READY])
        ->and(saidCards($this->scene))->toHaveCount(1)
        ->and(json_decode(saidCards($this->scene)[0]['payload'], true)['command']['input']['reply'])->toBe(['text' => SAID_TEXT])
        ->and(saidOutbound($this->scene))->toBe([]);
});

it('bez tvrzení zpráva nevznikne a kontrola se ani nevolá', function () {
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall(fn () => []), Reply::withText('Nejde to.')]);
    saidDrain();

    // Prázdné tvrzení zastaví schéma nástroje; nástroj by ho odmítl i sám (`DictationCheck::NO_DICTATION`).
    expect(saidResults($model)[0])->toStartWith('Vstup nástroje neodpovídá schématu, nic se neprovedlo.')
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toBe([]);
});

it('hranice: oporou je jen zpráva řemeslníka v jeho rozhovoru a firmě; cizí i podvržené ID dopadne stejně a kontrola neběží', function (Closure $entryOf) {
    $id = $entryOf($this->scene);
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall(fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $id]]), Reply::withText('Nejde to.')]);
    saidDrain();

    expect(saidResults($model))->toBe(['Tvrzení 1 nemá oporu, karta nevznikla. Dej id jeho zprávy, ve které ti to řekl. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.'])
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toBe([])
        ->and(saidOutbound($this->scene))->toBe([]);
})->with([
    'zpráva řemeslníka jiné firmy' => [function (Appointments $scene): string {
        $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
        $id = (string) Str::uuid7();
        Conversations::append($other->tradesman(), $other->workerId, 'text_user', ['text' => SAID_INSTRUCTION], entryId: $id);

        return $id;
    }],
    'zpráva kolegy z téže firmy' => [function (Appointments $scene): string {
        $colleague = Companies::user();
        Companies::addMember($scene->company, $colleague);
        $id = (string) Str::uuid7();
        Conversations::append(Actor::tradesman($scene->company->id, $colleague->id), $colleague->id, 'text_user', ['text' => SAID_INSTRUCTION], entryId: $id);

        return $id;
    }],
    'odpověď Báry v jeho rozhovoru' => [function (Appointments $scene): string {
        $id = (string) Str::uuid7();
        Conversations::append(Actor::system($scene->company->id), $scene->workerId, 'text_assistant', ['text' => 'Přijdeš v úterý v devět.'], entryId: $id);

        return $id;
    }],
    'ID, které neexistuje' => [fn (): string => (string) Str::uuid7()],
    'ID, které není UUID' => [fn (): string => 'entry-1'],
]);

it('o starší zprávu z historie se opřít smí: historie nese id jen u zpráv řemeslníka a kontrola dostane obě v pořadí', function () {
    TradesmanTurns::ask($this->scene, 'Novákové napiš, že přijdu v úterý.', [Reply::withText('V kolik?')]);
    $older = TradesmanTurns::lastSaid($this->scene);
    $claims = fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $older], ['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => TradesmanTurns::lastSaid($this->scene)]];

    $model = TradesmanTurns::ask($this->scene, 'V devět.', [saidCall($claims), ReplyTurns::checkPasses(), Reply::withText('Máš to ke schválení.')]);
    saidDrain();
    $system = $model->prompts()[0]->system;
    $history = json_decode(substr($system, (int) strpos($system, '{')), true, flags: JSON_THROW_ON_ERROR)['conversation']['history'];

    expect(array_map(fn (array $entry) => [$entry['author'], $entry['id'] ?? null], $history))->toBe([['tradesman', $older], ['assistant', null]])
        ->and(array_column(saidChecks($model)[0]['dictation'], 'said'))->toBe(['Novákové napiš, že přijdu v úterý.', 'V devět.'])
        ->and(saidCards($this->scene))->toHaveCount(1);
});

it('pokusy mají strop: po třetím neúspěchu Bára dostane pokyn to nezkoušet a čtvrté volání kontrolu nevolá', function () {
    $finds = fn (int $n) => [saidCall(saidClaims($this->scene), 'Pan Hájek přijde zítra.', "call_{$n}"), ReplyTurns::checkFinds('zítra')];
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [...$finds(1), ...$finds(2), ...$finds(3), saidCall(saidClaims($this->scene), SAID_TEXT, 'call_4'), Reply::withText('Nesedí mi to.')]);
    saidDrain();
    $results = saidResults($model);

    expect(saidChecks($model))->toHaveCount(3)
        ->and($results[1])->toEndWith('Oprav to a zavolej nástroj znovu, nebo se ho zeptej.')
        ->and($results[2])->toBe('Karta nevznikla, tohle ve zprávě řemeslník neřekl: zítra. '.DictationCheck::GAVE_UP)
        ->and($results[3])->toBe('Karta nevznikla. '.DictationCheck::GAVE_UP)
        ->and(saidCards($this->scene))->toBe([]);
});

it('strany: tvrzení je jen ve zprávě na pokyn řemeslníka, odpověď zákazníkovi ho nezná a bez rozhovoru tahu oporu nemá', function () {
    $tools = app(TurnTools::class);
    $kinds = app(ClaimKinds::class);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => SAID_INSTRUCTION]);
    $claim = ['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => TradesmanTurns::lastSaid($this->scene)];
    $support = fn () => $kinds->onSide(TradesmanSaidClaim::NAME, tradesman: true)?->support($claim, new ScriptContent([], [], [], [], []));

    expect($tools->get(DraftCustomerMessageTool::NAME)->definition()->parametersSchema)->toContain(TradesmanSaidClaim::NAME)
        ->and($tools->get(ReplyCustomerTool::NAME)->definition()->parametersSchema)->not->toContain(TradesmanSaidClaim::NAME)
        ->and($kinds->onSide(TradesmanSaidClaim::NAME, tradesman: false))->toBeNull()
        ->and(array_map(fn ($kind) => $kind->name(), $kinds->side(tradesman: true)))->toBe([TradesmanSaidClaim::NAME])
        // Tah zákazníka běží bez rozhovoru řemeslníka: opora není ani u jeho skutečné zprávy.
        ->and(CompanyContext::run($this->scene->company->id, $support))->toBeNull()
        ->and(UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, $support)))->toBe(['conversation_entry_id' => $claim['conversation_entry_id'], 'said' => SAID_INSTRUCTION]);
});
