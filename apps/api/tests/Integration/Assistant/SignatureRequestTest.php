<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Reach\CardInReach;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;
use Tests\Support\Signatures\DeviceKey;

/*
 * Žádost o podpis karty (#1810; zakladatel 6. 12. 2026: „Věta + Face ID (Doporučeno)“ a „Ano, hned“; ADR 0049 zásada 7)
 * přes šev tahu řemeslníka s fake modelem, výpis návrhů (`GET …/proposals`) a stream do aplikace.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta s podpisem vznikne z jeho pokynu v rozhovoru („Účet mám …“) | karta má žádost hned (bez slov), výpis ji ukáže, stream mu pošle `signature_requested`; nic se nezapíše |
 * | čekající karta s podpisem, „jo, pošli to“ | žádost s jeho slovy, výpis a stream; Bára dostane „Potvrď mi to ještě v telefonu.“; karta čeká, nic se neprovede |
 * | řemeslník podpis zruší (telefon nic nepošle) | karta dál čeká se žádostí, nic se neprovede |
 * | řemeslník pak podepíše dnešní cestou | karta schválená a příkaz provedený jako po ťuknutí; žádost zanikne |
 * | po žádosti podpis zruší a řekne „Ne, nech to být.“ | karta odmítnutá napoprvé: po žádosti je dál na řadě (#2336) |
 * | po žádosti přijde nová karta, „Ano.“ na novou | nic se nezapíše, Bára se napřed zeptá (#2336) |
 * | „ne, nakonec to neposílej“ | karta odmítnutá bez podpisu, žádost nevznikne |
 * | dvě karty s podpisem, nejasná věta | Bára se zeptá: bez volání nástroje se nezapíše nic; žádost jen u karty, kterou pak vybere |
 * | karta se změní nebo ji Bára stáhne | žádost zaniká |
 * | žádost z věty mimo parťáka za uživatele, nebo u karty bez podpisu | odmítnutí, nic se nezapíše |
 * | karta s podpisem z tahu zákazníka nebo z myšlení | žádost při vzniku nedostane; z tahu jeho rozhovoru ano |
 * | karta ze soukromého rozhovoru kolegy | žádost z věty 404, nic se nezapíše |
 * | obnovený tah `answer_card` | jedna žádost, jedna událost |
 * | karta se změní dřív, než relé žádost zpracuje | stream nic nepošle |
 * | zápis žádosti u karty, která se mezitím vyřídila nebo změnila | `already_decided`, žádost ani událost nevznikne |
 * | žádost nemění stav, verzi ani odpověď karty | beze změny před a po |
 * | karta bez podpisu (i s žádostí vloženou do databáze) | žádost nemá, událost nevznikne |
 * | karta s podpisem z tahu zákazníka nebo myšlení založená parťákem za uživatele | žádost nemá |
 * | žádost uživatele A přepíše žádost uživatele B | relé pošle zprávu jen B |
 * | `RequestSignature` při `answer_card` selže | nástroj vrátí chybu, ne „žádost je na kartě“ |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $companyId, 'user' => $owner] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($companyId), workerId: $owner->id);
    $this->company = $this->scene->company;
    $this->room = Proposals::room($this->company);
    app(EventConsumers::class)->run();
    RecordingStream::$published = [];
});

/** Karta schválení s podpisem (testovací příkaz) mimo tah jeho rozhovoru; řemeslník píše o sekundu později. */
function signatureRequestCard(mixed $test): string
{
    $card = Proposals::approval($test->company, $test->room, requiresSignature: true);
    $test->travel(1)->seconds();

    return $card;
}

/** Řemeslník napíše `$text`, Bára zavolá `$replies`; vrátí výsledky nástrojů [text bez řádku o zbylých voláních, chyba]. */
function signatureRequestTurn(mixed $test, string $text, Reply ...$replies): array
{
    $model = TradesmanTurns::ask($test->scene, $text, [...$replies, Reply::withText(CardAnswerHints::IN_PHONE)]);
    Turns::drainEvents();

    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
}

function signatureRequestAnswer(string $card, string $said, string $decision): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, 'answer' => ['decision' => $decision]], id: 'call_'.$decision);
}

/** @return TestResponse<Response> výpis otevřených karet, jak ho čte aplikace, ověřený proti kontraktu */
function signatureRequestListing(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

/** @return array<string, mixed>|null žádost o podpis karty `$card` ve výpisu */
function signatureRequestListed(mixed $test, string $card): ?array
{
    return collect(signatureRequestListing($test)->json('proposals'))->firstWhere('id', $card)['signature_request'] ?? null;
}

/** @return list<array{string, array<string, mixed>}> příjemce a zpráva `signature_requested` ze streamu */
function signatureRequestStreamed(): array
{
    $sent = array_filter(RecordingStream::$published, fn (array $sent) => $sent['message']['type'] === 'signature_requested');

    return array_values(array_map(fn (array $sent) => [$sent['user'], $sent['message']], $sent));
}

it('karta s podpisem z jeho pokynu v rozhovoru: žádost hned, ve výpisu i ve streamu jen jemu; nic se nezapíše', function () {
    $results = signatureRequestTurn($this, 'Účet mám 2000145399/0800.', Reply::withToolCall(ProposeBankAccountTool::NAME, ['operation' => 'add', 'account_number' => '2000145399/0800'], id: 'call_bank'));
    $card = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('requires_signature', true)->sole());

    expect($results[0][1])->toBeFalse()
        ->and(signatureRequestListed($this, $card->id))->toBe(['requested_by' => $this->scene->workerId, 'requested_at' => '2026-11-09T09:00:00.000000Z', 'said' => null])
        ->and(signatureRequestStreamed())->toBe([[$this->scene->workerId, ['type' => 'signature_requested', 'proposal_id' => $card->id]]])
        ->and([$card->status, $card->version, $card->answer])->toBe([ProposalStatus::Pending, 1, null])
        ->and(CompanyContext::run($this->company->id, fn () => BankAccount::query()->count()))->toBe(0);
});

it('„jo, pošli to“ u karty s podpisem: žádost s jeho slovy, karta čeká; po zrušení čeká dál a po podpisu se provede jako po ťuknutí', function () {
    $card = signatureRequestCard($this);
    TestCommand::$executed = [];

    expect(signatureRequestListed($this, $card))->toBeNull();

    $results = signatureRequestTurn($this, 'Jo, pošli to.', signatureRequestAnswer($card, 'Jo, pošli to', 'approve'));
    $waiting = Proposals::load($this->company, $card);

    expect($results)->toBe([[AnswerCardTool::SIGNATURE_REQUESTED, false]])
        ->and(AnswerCardTool::SIGNATURE_REQUESTED)->toContain('„Potvrď mi to ještě v telefonu.“')
        ->and(signatureRequestListed($this, $card))->toBe(['requested_by' => $this->scene->workerId, 'requested_at' => '2026-11-09T09:00:01.000000Z', 'said' => 'Jo, pošli to'])
        ->and(signatureRequestStreamed())->toBe([[$this->scene->workerId, ['type' => 'signature_requested', 'proposal_id' => $card]]])
        ->and([$waiting->status, $waiting->version, $waiting->answer, $waiting->answered_at])->toBe([ProposalStatus::Pending, 1, null, null])
        ->and(TestCommand::$executed)->toBe([]);

    // Zrušený list s Face ID serveru nic nepošle: karta dál čeká a žádost platí.
    $this->travel(1)->minutes();
    Turns::drainEvents();
    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(signatureRequestListed($this, $card))->not->toBeNull()
        ->and(TestCommand::$executed)->toBe([]);

    $hash = $waiting->payload_hash;
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->company->id, $card, $hash, ['decision' => 'approve']));
    $signed = Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature($hash, $signature));
    Turns::drainEvents();

    expect($signed->ok())->toBeTrue()
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(TestCommand::$executed)->not->toBe([])
        ->and(Proposals::load($this->company, $card)->signatureRequest())->toBeNull();
});

it('po žádosti o podpis je karta dál na řadě: zrušil Face ID a „Ne, nech to být.“ ji odmítne napoprvé (review #2336 kolo 3 S1)', function () {
    $card = signatureRequestCard($this);
    TestCommand::$executed = [];
    signatureRequestTurn($this, 'Ano, vystav ji.', signatureRequestAnswer($card, 'Ano, vystav ji', 'approve'));

    // Karta vznikla mimo jeho rozhovor a je starší než odpověď „Potvrď mi to ještě v telefonu.“: na řadě ji drží jen krok žádosti.
    $this->travel(5)->seconds();
    $results = signatureRequestTurn($this, 'Ne, nech to být.', signatureRequestAnswer($card, 'Ne, nech to být', 'decline'));
    $declined = Proposals::load($this->company, $card);

    expect($results[0][1])->toBeFalse()
        ->and($declined->outcome)->toBe(SettlementOutcome::Declined)
        ->and($declined->signatureRequest())->toBeNull()
        ->and(TestCommand::$executed)->toBe([]);
});

it('po žádosti o podpis přijde nová karta: „Ano.“ na novou se nezapíše, karta s podpisem se vedle ní počítá (review #2336 kolo 3 S1)', function () {
    $card = signatureRequestCard($this);
    TestCommand::$executed = [];
    signatureRequestTurn($this, 'Ano, vystav ji.', signatureRequestAnswer($card, 'Ano, vystav ji', 'approve'));
    $this->travel(2)->seconds();
    $arrived = Proposals::approval($this->company, $this->room);
    $this->travel(2)->seconds();

    $results = signatureRequestTurn($this, 'Ano.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $arrived, 'said' => 'Ano', 'answer' => ['decision' => 'approve']], id: 'call_new'));

    expect($results)->toBe([[CardInReach::NOT_ALONE, true]])
        ->and(Proposals::load($this->company, $arrived)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $card)->signatureRequest())->not->toBeNull()
        ->and(TestCommand::$executed)->toBe([]);
});

it('„ne, nakonec to neposílej“: karta s podpisem odmítnutá bez podpisu a bez žádosti', function () {
    $card = signatureRequestCard($this);
    TestCommand::$executed = [];

    signatureRequestTurn($this, 'Ne, nakonec to neposílej.', signatureRequestAnswer($card, 'nakonec to neposílej', 'decline'));
    $declined = Proposals::load($this->company, $card);

    expect($declined->outcome)->toBe(SettlementOutcome::Declined)
        ->and($declined->signature_request)->toBeNull()
        ->and(signatureRequestStreamed())->toBe([])
        ->and(TestCommand::$executed)->toBe([]);
});

it('dvě karty s podpisem a nejasná věta: bez volání nástroje nic; žádost jen u karty, kterou Bára pak vybere', function () {
    $first = signatureRequestCard($this);
    $second = signatureRequestCard($this);

    signatureRequestTurn($this, 'Jo, vystav to.');
    expect([Proposals::load($this->company, $first)->signature_request, Proposals::load($this->company, $second)->signature_request])->toBe([null, null]);

    signatureRequestTurn($this, 'Tu druhou, jo.', signatureRequestAnswer($second, 'Tu druhou, jo', 'approve'));

    expect(Proposals::load($this->company, $first)->signature_request)->toBeNull()
        ->and(Proposals::load($this->company, $second)->signatureRequest())->toMatchArray(['said' => 'Tu druhou, jo'])
        ->and(array_column(signatureRequestStreamed(), 1))->toBe([['type' => 'signature_requested', 'proposal_id' => $second]]);
});

it('žádost zaniká po změně karty', function (array $change) {
    $card = signatureRequestCard($this);
    signatureRequestTurn($this, 'Jo, pošli to.', signatureRequestAnswer($card, 'Jo, pošli to', 'approve'));
    expect(signatureRequestListed($this, $card))->not->toBeNull();

    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update($change);

    expect(Proposals::load($this->company, $card)->signatureRequest())->toBeNull();
})->with([
    'jiný obsah' => [['payload_hash' => str_repeat('a', 64)]],
    'stažená' => [['status' => 'withdrawn']],
]);

it('žádost z věty jen od parťáka za uživatele a jen u karty s podpisem', function (bool $signature, string $actor, string $code) {
    $card = Proposals::approval($this->company, $this->room, requiresSignature: $signature);
    $as = $actor === 'assistant' ? Actor::assistantFor($this->company->id, $this->scene->workerId) : Actor::tradesman($this->company->id, $this->scene->workerId);

    $result = app(Actions::class)->run($as, new RequestSignature($card, 'Jo, pošli to'), (string) Str::uuid7());

    expect($result->rejectionCode(''))->toBe($code)
        ->and(Proposals::load($this->company, $card)->signature_request)->toBeNull();
})->with([
    'karta bez podpisu' => [false, 'assistant', 'signature_not_required'],
    'řemeslník sám' => [true, 'tradesman', 'answer_by_tradesman'],
]);

/** Tah jiného režimu ve firmě: kopie tahu rozhovoru řemeslníka s jiným režimem a ID; vrátí ID tahu. */
function signatureRequestTurnOf(mixed $test, AssistantMode $mode): string
{
    TradesmanTurns::ask($test->scene, 'Ahoj.', [Reply::withText('Ahoj.')]);
    $own = CompanyContext::run($test->company->id, fn () => TurnRecord::query()->where('mode', AssistantMode::Tradesman->value)->sole());
    $turn = (string) Str::uuid7();
    $row = (array) DB::connection(Connections::OWNER)->table('assistant_turns')->where('id', $own->id)->sole();
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([...$row, 'id' => $turn, 'mode' => $mode->value]);

    return $turn;
}

it('žádost při vzniku dostane jen karta s podpisem z tahu jeho rozhovoru, ne z tahu zákazníka ani z myšlení', function (AssistantMode $mode, bool $requested) {
    $turn = signatureRequestTurnOf($this, $mode);

    $card = Proposals::id(Proposals::send($this->company, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], $this->room, requiresSignature: true, turnId: $turn)));

    expect(Proposals::load($this->company, $card)->signatureRequest() !== null)->toBe($requested);
})->with([
    'jeho rozhovor' => [AssistantMode::Tradesman, true],
    'tah zákazníka' => [AssistantMode::Customer, false],
    'myšlení' => [AssistantMode::Watcher, false],
]);

it('karta bez podpisu z tahu jeho rozhovoru žádost nedostane a událost nevznikne', function () {
    $turn = signatureRequestTurnOf($this, AssistantMode::Tradesman);

    $card = Proposals::id(Proposals::send($this->company, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], $this->room, turnId: $turn)));
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card)->signature_request)->toBeNull()
        ->and(People::events($this->company, 'proposal.signature_requested'))->toBe([])
        ->and(signatureRequestStreamed())->toBe([]);
});

it('žádost vložená do databáze ke kartě bez podpisu neplatí', function () {
    $card = Proposals::approval($this->company, $this->room);
    $hash = Proposals::load($this->company, $card)->payload_hash;
    $request = ['requested_by' => $this->scene->workerId, 'requested_at' => '2026-11-09T09:00:00.000000Z', 'said' => null, 'payload_hash' => $hash];

    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['signature_request' => json_encode($request)]);

    expect(Proposals::load($this->company, $card)->signatureRequest())->toBeNull();
});

it('karta s podpisem z tahu zákazníka nebo myšlení nedostane žádost, ani když ji zakládá parťák za uživatele s ID', function (AssistantMode $mode) {
    $turn = signatureRequestTurnOf($this, $mode);
    $raise = Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], $this->room, requiresSignature: true, turnId: $turn);

    $result = app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->scene->workerId), $raise, $raise->idempotencyKey);
    app(EventConsumers::class)->run();

    expect($result->ok())->toBeTrue()
        ->and(Proposals::load($this->company, Proposals::id($result))->signature_request)->toBeNull()
        ->and(People::events($this->company, 'proposal.signature_requested'))->toBe([]);
})->with([
    'tah zákazníka' => [AssistantMode::Customer],
    'myšlení' => [AssistantMode::Watcher],
]);

it('zápis žádosti u karty, která se mezitím vyřídila nebo změnila, odmítne a nic nezapíše', function (array $change) {
    $card = Proposals::approval($this->company, $this->room, requiresSignature: true);
    $stale = Proposals::load($this->company, $card);
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update($change);
    $context = new ActionContext(Actor::assistantFor($this->company->id, $this->scene->workerId), (string) Str::uuid7(), app(EventLog::class));

    $code = null;
    try {
        CompanyContext::run($this->company->id, fn () => DB::transaction(fn () => RequestSignature::record($context, $stale, $this->scene->workerId, 'Jo')));
    } catch (Rejection $rejection) {
        $code = $rejection->reasonCode;
    }

    expect($code)->toBe('already_decided')
        ->and(DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->value('signature_request'))->toBeNull()
        ->and(People::events($this->company, 'proposal.signature_requested'))->toBe([]);
})->with([
    'vyřízená' => [['status' => 'withdrawn']],
    'změněný obsah' => [['payload_hash' => str_repeat('b', 64)]],
]);

it('novější žádost jiného uživatele starší přepíše a relé pošle zprávu jen jemu', function () {
    $other = Proposals::tradesman($this->company);
    $card = signatureRequestCard($this);
    app(EventConsumers::class)->run();
    RecordingStream::$published = [];

    app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->scene->workerId), new RequestSignature($card, 'Jo'), (string) Str::uuid7());
    $this->travel(1)->seconds();
    app(Actions::class)->run(Actor::assistantFor($this->company->id, $other), new RequestSignature($card, 'Já taky'), (string) Str::uuid7());
    app(EventConsumers::class)->run();

    expect(signatureRequestStreamed())->toBe([[$other, ['type' => 'signature_requested', 'proposal_id' => $card]]]);
});

it('selhání zápisu žádosti z věty nástroj nevydává za žádost na kartě', function () {
    $card = signatureRequestCard($this);
    $armed = true;
    // Karta se vyřídí mezi kontrolou odpovědi a zápisem žádosti: při načtení karty v `RequestSignature`.
    Event::listen('eloquent.retrieved: '.Proposal::class, function () use (&$armed, $card) {
        if ($armed && collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40))->contains(fn (array $frame) => ($frame['class'] ?? null) === RequestSignature::class)) {
            $armed = false;
            DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['status' => 'withdrawn']);
        }
    });

    $results = signatureRequestTurn($this, 'Jo, pošli to.', signatureRequestAnswer($card, 'Jo, pošli to', 'approve'));

    expect($armed)->toBeFalse()
        ->and($results[0][1])->toBeTrue()
        ->and($results[0][0])->not->toBe(AnswerCardTool::SIGNATURE_REQUESTED)
        ->and(signatureRequestStreamed())->toBe([]);
});

it('žádost z věty u karty ze soukromého rozhovoru kolegy: 404 a nic se nezapíše', function () {
    $colleague = Proposals::tradesman($this->company);
    $card = Proposals::id(Proposals::raise($this->company, 'approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], $colleague, requiresSignature: true, subjectType: 'conversation'));

    expect(fn () => app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->scene->workerId), new RequestSignature($card, 'Jo, pošli to'), (string) Str::uuid7()))
        ->toThrow(ModelNotFoundException::class)
        ->and(Proposals::load($this->company, $card)->signature_request)->toBeNull();
});

it('obnovený tah answer_card žádost nezapíše podruhé: jedna událost', function () {
    $card = signatureRequestCard($this);
    signatureRequestTurn($this, 'Jo, pošli to.', signatureRequestAnswer($card, 'Jo, pošli to', 'approve'));
    $turn = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->where('mode', AssistantMode::Tradesman->value)->sole()->turn());
    $key = DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', 'like', '%RequestSignature')->sole()->idempotency_key;
    $call = new ToolCall('call_approve', AnswerCardTool::NAME, json_encode(['proposal_id' => $card, 'said' => 'Jo, pošli to', 'answer' => ['decision' => 'approve']], JSON_THROW_ON_ERROR));

    $again = app(AnswerCardTool::class)->run($call, new ToolRun($turn, substr((string) $key, 0, -strlen(':signature')), Actor::assistantFor($this->company->id, $this->scene->workerId)));
    Turns::drainEvents();

    expect($again->text)->toBe(AnswerCardTool::SIGNATURE_REQUESTED)
        ->and(array_column(People::events($this->company, 'proposal.signature_requested'), 'type'))->toBe(['proposal.signature_requested'])
        ->and(signatureRequestStreamed())->toHaveCount(1);
});

it('relé nepošle žádost, která mezitím neplatí', function () {
    $card = signatureRequestCard($this);
    app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->scene->workerId), new RequestSignature($card, 'Jo, pošli to'), (string) Str::uuid7());
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['status' => 'withdrawn']);

    app(EventConsumers::class)->run();

    expect(signatureRequestStreamed())->toBe([]);
});
