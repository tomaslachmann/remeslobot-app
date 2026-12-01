<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Commands\MergePersons\MergePersonsCommand;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\DatabaseClock;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Sloučení lidí od Báry (#1113 D5, zakladatel 16. 11. 2026: „Bára navrhne, vy potvrdíte“) přes šev tahu s fake
 * modelem: řemeslník řekne, že číslo bez jména je Jan Novák, Bára zavolá `propose_person_merge` a z volání vznikne
 * karta s příkazem `merge_persons`. Bez souhlasu se nic nesloučí; po souhlasu sloučí `MergePersons` za řemeslníka
 * se všemi kroky. Že parťák sám nesloučí ani s povolenou oblastí, testuje `MergePersonsTest`; kroky sloučení
 * jednotlivých domén jejich testy. Že model pozná, kdo je kdo, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    // Zákazník scény píše z čísla 777 123 456 a jméno nemá; jeho zakázka i místnost jsou na něm.
    $this->scene = Appointments::scene();
    $this->novak = People::create($this->scene->company, 'Jan Novák', '+420602111222');
    // Oba záznamy jsou příprava testu: Bára je v rozhovoru dohledá přes search_records, test ten krok vynechává (z paměti je bere ToolMemoryPeopleWritesTest).
    BlindFake::knows($this->scene->customerId, 'zákazník scény z přípravy testu; hledání, které by ho vrátilo, test vynechává');
    BlindFake::knows($this->novak, 'Jan Novák z přípravy testu; hledání, které by ho vrátilo, test vynechává');
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const MERGE_SAID = 'To číslo 777 123 456 je taky Jan Novák, dej je dohromady.';

/** Řemeslník řekne, že jde o jednoho člověka, a Bára zavolá `propose_person_merge` s `$input`. */
function mergeCall(Appointments $scene, array $input): FakeModel
{
    $model = TradesmanTurns::ask($scene, MERGE_SAID, [Reply::withToolCall(ProposePersonMergeTool::NAME, $input, id: 'call_merge'), Reply::withText('Máš to na kartě ke schválení.')]);
    Turns::drainEvents();

    return $model;
}

/** @return array{0: string, 1: bool} výsledek volání pro model bez poznámky tahu o zbývajících voláních */
function mergeResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** @return list<array{id: string, subject: string, status: string, outcome: ?string, payload: array<string, mixed>}> karty sloučení firmy */
function mergeCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [MergePersonsCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'subject' => "{$card->subject_type}:{$card->subject_id}", 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
}

function mergeAnswer(Appointments $scene, string $decision): void
{
    Proposals::answer($scene->company, $scene->workerId, mergeCards($scene)[0]['id'], ['decision' => $decision]);
    Turns::drainEvents();
}

/** @return list<object> provedená sloučení firmy (`action_invocations` akce `MergePersons`) */
function mergeInvocations(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', MergePersons::class)->get()->all());
}

/** Poslední zpráva řemeslníka v jeho rozhovoru: věta, kterou Bára po vyřízení karty uvidí. */
function lastSpoken(Appointments $scene): string
{
    $said = array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_user'));

    return (string) end($said)[1]['text'];
}

/** Časy příchozích zpráv firmy scény, jak je řekne věta souhlasu. */
function inboundTimes(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Inbound)->orderBy('created_at')->pluck('created_at')
        ->map(fn (mixed $at) => SpokenTime::of(CarbonImmutable::parse($at), $scene->company->timezone))->all());
}

function currentPerson(Appointments $scene, string $personId): string
{
    return CompanyContext::run($scene->company->id, fn () => PersonMerge::currentId($personId));
}

it('z volání vznikne karta sloučení v rozhovoru řemeslníka se jmény z databáze; bez souhlasu se nic nesloučí', function () {
    $model = mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => "people/{$this->novak}"]);
    [$card] = mergeCards($this->scene);

    expect(mergeResult($model))->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['subject'])->toBe("conversation:{$this->scene->workerId}")
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['text'])->toBe('Jsou +420 777 123 456 a Jan Novák, +420 602 111 222 jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho se jménem Jan Novák.')
        ->and($card['payload']['command'])->toEqual(['type' => MergePersonsCommand::NAME, 'input' => ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]])
        ->and(mergeInvocations($this->scene))->toBe([])
        ->and(currentPerson($this->scene, $this->scene->customerId))->toBe($this->scene->customerId);
});

it('po souhlasu sloučí MergePersons za řemeslníka se všemi kroky: zakázka sloučeného je u výsledného', function () {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    mergeAnswer($this->scene, 'approve');
    [$invocation] = mergeInvocations($this->scene);

    expect($invocation->actor_kind)->toBe('tradesman')
        ->and($invocation->actor_id)->toBe($this->scene->workerId)
        ->and($invocation->outcome)->toBe('ok')
        ->and(currentPerson($this->scene, $this->scene->customerId))->toBe($this->novak)
        ->and(CompanyContext::run($this->scene->company->id, fn () => Job::query()->findOrFail($this->scene->jobId)->customer_person_id))->toBe($this->novak)
        ->and(People::load($this->scene->company, $this->novak)['identifiers'])->toBe(['phone:+420602111222', 'phone:+420777123456'])
        ->and(mergeCards($this->scene)[0]['outcome'])->toBe('approved');
});

it('zamítnutá karta nic nesloučí', function () {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    mergeAnswer($this->scene, 'decline');

    expect(mergeInvocations($this->scene))->toBe([])
        ->and(currentPerson($this->scene, $this->scene->customerId))->toBe($this->scene->customerId);
});

it('karta nevznikne pro člověka, kterého ve firmě nenajde, ani pro jednoho a téhož člověka', function (Closure $input, string $text) {
    $given = $input($this->scene, $this->novak);
    foreach ($given as $id) {
        BlindFake::knows(Str::afterLast($id, '/'), 'schválně poslané id: test hlídá, že kód neexistujícího, cizího nebo téhož člověka odmítne');
    }
    $model = mergeCall($this->scene, $given);

    expect(mergeResult($model))->toBe([$text, true])
        ->and(mergeCards($this->scene))->toBe([]);
})->with([
    'jméno místo ID' => [fn (Appointments $scene, string $novak) => ['from_person_id' => $scene->customerId, 'into_person_id' => 'Jan Novák'], ProposePersonMergeTool::FIND_PERSONS],
    'neznámé ID' => [fn (Appointments $scene, string $novak) => ['from_person_id' => (string) Str::uuid7(), 'into_person_id' => $novak], ProposePersonMergeTool::FIND_PERSONS],
    'člověk jiné firmy' => [fn (Appointments $scene, string $novak) => ['from_person_id' => $scene->customerId, 'into_person_id' => People::create(Companies::create('Jiná firma'), 'Jan Novák', '+420602111222')], ProposePersonMergeTool::FIND_PERSONS],
    'tentýž člověk' => [fn (Appointments $scene, string $novak) => ['from_person_id' => $novak, 'into_person_id' => "people/{$novak}"], ProposePersonMergeTool::NOT_PROPOSED.'Člověka nejde sloučit se sebou samým.'],
]);

it('staré ID sloučeného vede na výsledného: návrh sloučit ho s výsledným je tentýž člověk', function () {
    People::merge($this->scene->company, $this->scene->customerId, $this->novak);

    $model = mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    expect(mergeResult($model))->toBe([ProposePersonMergeTool::NOT_PROPOSED.'Člověka nejde sloučit se sebou samým.', true])
        ->and(mergeCards($this->scene))->toBe([]);
});

it('člověka, kterého mezitím sloučili do jiného, karta nesloučí: schválení skončí neprovedeno', function (bool $mergedInto) {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);
    $other = People::create($this->scene->company, 'Karel Svoboda', '+420603333444');
    $merged = $mergedInto ? $this->novak : $this->scene->customerId;
    People::merge($this->scene->company, $merged, $other);

    mergeAnswer($this->scene, 'approve');

    expect(mergeCards($this->scene)[0]['outcome'])->toBe('failed')
        ->and(currentPerson($this->scene, $merged))->toBe($other)
        // Neprovedené sloučení nic nepřesunulo: věta bez doplňku o zprávách.
        ->and(lastSpoken($this->scene))->toBe('Schváleno, ale nešlo to: Jeden z lidí už je sloučený.');
})->with(['sloučený' => false, 'výsledný' => true]);

it('když výsledný jméno nemá, karta řekne jméno sloučeného a to po sloučení zůstane', function () {
    mergeCall($this->scene, ['from_person_id' => $this->novak, 'into_person_id' => $this->scene->customerId]);

    expect(mergeCards($this->scene)[0]['payload']['text'])->toBe('Jsou Jan Novák, +420 602 111 222 a +420 777 123 456 jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho se jménem Jan Novák.');

    mergeAnswer($this->scene, 'approve');

    // Sloučený (Novák) místnost ani zprávy nemá: věta souhlasu zůstane obecná.
    expect(People::load($this->scene->company, $this->scene->customerId)['person']->display_name)->toBe('Jan Novák')
        ->and(lastSpoken($this->scene))->toBe('Schváleno, je to hotové.');
});

it('když jméno mají oba, karta i sloučení nechají jméno výsledného', function () {
    $svoboda = People::create($this->scene->company, 'Karel Svoboda', '+420603333444');
    BlindFake::knows($svoboda, 'člověk z přípravy testu; hledání, které by ho vrátilo, test vynechává');
    mergeCall($this->scene, ['from_person_id' => $svoboda, 'into_person_id' => $this->novak]);

    expect(mergeCards($this->scene)[0]['payload']['text'])->toBe('Jsou Karel Svoboda, +420 603 333 444 a Jan Novák, +420 602 111 222 jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho se jménem Jan Novák.');

    mergeAnswer($this->scene, 'approve');

    expect(People::load($this->scene->company, $this->novak)['person']->display_name)->toBe('Jan Novák');
});

it('když jméno nemá ani jeden, karta žádné jméno neslibuje', function () {
    $unnamed = People::create($this->scene->company, null, '+420604555666');
    BlindFake::knows($unnamed, 'člověk z přípravy testu; hledání, které by ho vrátilo, test vynechává');

    mergeCall($this->scene, ['from_person_id' => $unnamed, 'into_person_id' => $this->scene->customerId]);

    expect(mergeCards($this->scene)[0]['payload']['text'])->toBe('Jsou +420 604 555 666 a +420 777 123 456 jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho.');
});

it('druhou kartu téže dvojice, ani v opačném směru, dokud první čeká, nezaloží', function () {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    $again = mergeCall($this->scene, ['from_person_id' => $this->novak, 'into_person_id' => $this->scene->customerId]);

    // Táž čekající karta: výsledek nese její text, ne text dvojice, kterou Bára poslala obráceně.
    expect(mergeResult($again))->toBe([CardInResults::said(mergeCards($this->scene)[0]['payload']['text']), false])
        ->and(mergeCards($this->scene))->toHaveCount(1);
});

it('po souhlasu Bára v rozhovoru uvidí nezodpovězené zprávy sloučeného: kdy přišly a u koho jsou', function () {
    // Zákazník scény napsal z 777 123 456 už při vzniku scény; druhá zpráva o dvě hodiny později taky zůstane bez
    // odpovědi. Různé časy hlídají pořadí ve větě.
    DatabaseClock::during(CarbonImmutable::now()->addHours(2), fn () => Rooms::sms($this->scene->company, '777123456', 'Kdy přijdete?'));
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    mergeAnswer($this->scene, 'approve');
    $times = inboundTimes($this->scene);

    // Výsledný se ukáže prvním identifikátorem, který dostal: číslo sloučeného je starší.
    expect($times)->toHaveCount(2)
        ->and($times[0])->not->toBe($times[1])
        ->and(lastSpoken($this->scene))->toBe("Schváleno, je to hotové. Ze sloučeného záznamu zůstaly bez odpovědi zprávy ({$times[0]}; {$times[1]}), teď jsou u Jan Novák, +420 777 123 456.");
});

it('jedna nezodpovězená zpráva sloučeného má větu v jednotném čísle', function () {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    mergeAnswer($this->scene, 'approve');
    $times = inboundTimes($this->scene);

    expect($times)->toHaveCount(1)
        ->and(lastSpoken($this->scene))->toBe("Schváleno, je to hotové. Ze sloučeného záznamu zůstala bez odpovědi zpráva ({$times[0]}), teď je u Jan Novák, +420 777 123 456.");
});

it('čekající karta nezablokuje jinou dvojici se společným člověkem ani tutéž dvojici po zamítnutí', function (bool $declineFirst) {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);
    $declineFirst && mergeAnswer($this->scene, 'decline');
    $into = $declineFirst ? $this->novak : People::create($this->scene->company, 'Karel Svoboda', '+420603333444');
    BlindFake::knows($into, 'člověk z přípravy testu; hledání, které by ho vrátilo, test vynechává');

    $again = mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $into]);

    expect(mergeResult($again))->toBe([CardInResults::said(mergeCards($this->scene)[1]['payload']['text']), false])
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['into_person_id'], mergeCards($this->scene)))->toBe([$this->novak, $into]);
})->with(['jiná dvojice' => false, 'po zamítnutí' => true]);

it('karta téže dvojice v rozhovoru jiného člena novou kartu nezablokuje: tu by řemeslník neviděl', function () {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $colleague->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_merge', ProposePersonMergeTool::NAME, json_encode(['from_person_id' => $this->novak, 'into_person_id' => $this->scene->customerId], JSON_THROW_ON_ERROR));

    $outcome = app(ProposePersonMergeTool::class)->run($call, new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $colleague->id)));

    expect([$outcome->text, $outcome->isError])->toBe([CardInResults::said(mergeCards($this->scene)[1]['payload']['text']), false])
        ->and(array_map(fn (array $card) => $card['subject'], mergeCards($this->scene)))->toBe(["conversation:{$this->scene->workerId}", "conversation:{$colleague->id}"]);
});

it('obnovené volání po pádu vrátí týž výsledek a druhou kartu nezaloží', function () {
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $call = new ToolCall('call_merge', ProposePersonMergeTool::NAME, json_encode(['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak], JSON_THROW_ON_ERROR));

    $first = app(ProposePersonMergeTool::class)->run($call, $run);
    $again = app(ProposePersonMergeTool::class)->run($call, $run);

    expect([$again->text, $again->isError, $again->proposalId])->toBe([$first->text, false, $first->proposalId])
        ->and(mergeCards($this->scene))->toHaveCount(1);
});
