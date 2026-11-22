<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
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
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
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
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [MergePersonsCommand::NAME])->orderBy('created_at')->get()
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

function currentPerson(Appointments $scene, string $personId): string
{
    return CompanyContext::run($scene->company->id, fn () => PersonMerge::currentId($personId));
}

it('z volání vznikne karta sloučení v rozhovoru řemeslníka se jmény z databáze; bez souhlasu se nic nesloučí', function () {
    $model = mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => "people/{$this->novak}"]);
    [$card] = mergeCards($this->scene);

    expect(mergeResult($model))->toBe([ProposeDecision::PENDING, false])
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
    $model = mergeCall($this->scene, $input($this->scene, $this->novak));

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
        ->and(currentPerson($this->scene, $merged))->toBe($other);
})->with(['sloučený' => false, 'výsledný' => true]);

it('když výsledný jméno nemá, karta řekne jméno sloučeného a to po sloučení zůstane', function () {
    mergeCall($this->scene, ['from_person_id' => $this->novak, 'into_person_id' => $this->scene->customerId]);

    expect(mergeCards($this->scene)[0]['payload']['text'])->toBe('Jsou Jan Novák, +420 602 111 222 a +420 777 123 456 jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho se jménem Jan Novák.');

    mergeAnswer($this->scene, 'approve');

    expect(People::load($this->scene->company, $this->scene->customerId)['person']->display_name)->toBe('Jan Novák');
});

it('když jméno nemá ani jeden, karta žádné jméno neslibuje', function () {
    $unnamed = People::create($this->scene->company, null, '+420604555666');

    mergeCall($this->scene, ['from_person_id' => $unnamed, 'into_person_id' => $this->scene->customerId]);

    expect(mergeCards($this->scene)[0]['payload']['text'])->toBe('Jsou +420 604 555 666 a +420 777 123 456 jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho.');
});

it('druhou kartu téže dvojice, ani v opačném směru, dokud první čeká, nezaloží', function () {
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    $again = mergeCall($this->scene, ['from_person_id' => $this->novak, 'into_person_id' => $this->scene->customerId]);

    expect(mergeResult($again))->toBe([ProposeDecision::PENDING, false])
        ->and(mergeCards($this->scene))->toHaveCount(1);
});

it('po souhlasu Bára v rozhovoru uvidí nezodpovězené zprávy sloučeného: kdy přišly a u koho jsou', function () {
    // Zákazník scény napsal z 777 123 456 už při vzniku scény; druhá zpráva taky zůstane bez odpovědi.
    Rooms::sms($this->scene->company, '777123456', 'Kdy přijdete?');
    mergeCall($this->scene, ['from_person_id' => $this->scene->customerId, 'into_person_id' => $this->novak]);

    mergeAnswer($this->scene, 'approve');
    $times = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Inbound)->orderBy('created_at')->pluck('created_at')
        ->map(fn (mixed $at) => SpokenTime::of(CarbonImmutable::parse($at), $this->scene->company->timezone))->all());
    $said = array_values(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === 'text_user'));

    // Výsledný se ukáže prvním identifikátorem, který dostal: číslo sloučeného je starší.
    expect($times)->toHaveCount(2)
        ->and(end($said)[1]['text'])->toBe("Schváleno, je to hotové. Ze sloučeného záznamu zůstaly bez odpovědi zprávy ({$times[0]}; {$times[1]}), teď jsou u Jan Novák, +420 777 123 456.");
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
