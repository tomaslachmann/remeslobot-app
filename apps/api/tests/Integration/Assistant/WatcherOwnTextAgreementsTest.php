<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Writing\WatcherWriting;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Vlastní text, který Hlídač zákazníkovi zahajuje sama, pod dohodou o zprávách (#2023), přes skutečné výchozí dohody
 * nové firmy (`DefaultAgreements`, jak je zapisuje registrace) a produkční povolení (`AutonomyRules`, žádné
 * `GrantedAreas`). Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. Přísnější
 * téma rozhodl orchestrátor 14. 12. 2026. Předání slov řemeslníka po odpovědi na kartu hlídá `WatcherRelaysWordsTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma s výchozími dohodami (jako po registraci) | zpráva odejde a řemeslník dostane oznámení s jejím textem |
 * | věta výchozí dohody o zprávách | „Ve věcech o zprávách zákazníkům vlastními slovy jednej sama a dej vědět.“ |
 * | dohoda o zprávách „sama“ | zpráva odejde bez oznámení |
 * | dohoda o zprávách „zeptej se“ pro celou firmu | kontrola jednou, karta s týmž zněním (`own_text`, původ `assistant`), zákazníkovi nic (#1281 A4) |
 * | firma bez dohody o zprávách (založená před ní) | karta stejně |
 * | zpráva o termínu, termíny „zeptej se“ | karta: platí přísnější dohoda tématu |
 * | zpráva o penězích, „u peněz se nejdřív zeptej“ (zakladatel 22. 12. 2026: „Ano, a říct to slovy (Doporučeno)“) | karta |
 * | zpráva o penězích, peníze „sama“, zprávy „zeptej se“ | karta: dohoda o penězích zprávy nepouští |
 * | „zeptej se“ a kontrola najde údaj bez opory | nic neodejde, karta nevznikne |
 * | schválená karta v okně zpráv / ve 23:00 | odejde přesně to znění, autor parťák, původ `assistant` / čeká na okno zpráv |
 * | druhá zpráva v témž zamyšlení po kartě | nevznikne, kontrola se nevolá |
 * | obnovený tah po kartě | výsledek stejný, druhá karta nevznikne, kontrola neběží |
 * | zpráva o ostatním, „u peněz se nejdřív zeptej“ | odejde |
 * | zpráva o penězích (peníze dohodu nemají) | odejde: oblast tématu bez dohody nic nemění |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

const AGREED_OWN_TEXT = 'Poslal jste už ty fotky koupelny? Bez nich to pan Hájek nenacení.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'sms');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Výchozí dohody nové firmy zapsané stejnou akcí jako při registraci; vrátí ID verzí podle oblasti.
 *
 * @return array<string, string>
 */
function agreedOwnTextDefaults(Company $company): array
{
    $ids = [];
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $ids[(string) $agreement->params['area']] = Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
    }

    return $ids;
}

/** Výchozí dohoda oblasti `$area` nahrazená úrovní `$level` pro celou firmu. @param array<string, string> $defaults */
function agreedOwnTextLevel(Company $company, array $defaults, string $area, string $level): void
{
    // Změna až po zápisu výchozí dohody: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    Outbound::at('2026-11-09 10:01');
    Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => $area], supersedes: $defaults[$area]));
}

/** Dohoda o penězích s úrovní `$level` pro celou firmu; výchozí dohodu peníze nemají. */
function agreedOwnTextMoney(Company $company, string $level): void
{
    Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => 'money']));
}

/** Myslící tah nad místností `$room`, ve kterém Bára napíše vlastní text s tématem `$topic`, kontrola vrátí `$check` (jinak projde) a tah pokračuje `$after`; vrátí model. */
function agreedOwnTextThought(Company $company, string $room, string $topic = 'messages', ?Reply $check = null, ?Reply $after = null): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => AGREED_OWN_TEXT, 'topic' => $topic], id: 'call_write'), $check ?? ReplyTurns::checkPasses(), ...($after === null ? [] : [$after])]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** Kolikrát se volala kontrola zahajované zprávy. */
function agreedOwnTextChecks(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/** @return list<string> těla odchozích zpráv místnosti */
function agreedOwnTextSent(Company $company, string $room): array
{
    return array_map(fn ($message) => $message->body, Outbound::outgoing($company, $room));
}

/** @return list<array{string, mixed}> druh a text karet firmy */
function agreedOwnTextCards(Company $company): array
{
    return array_map(fn ($card) => [$card->type, $card->payload['text'] ?? null], Outbound::proposals($company));
}

it('firma s výchozími dohodami jako po registraci: Hlídač napíše zákazníkovi a řemeslník dostane oznámení, co a komu napsala', function () {
    agreedOwnTextDefaults($this->company);

    agreedOwnTextThought($this->company, $this->customer['room']);

    $notice = sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::SENT), AGREED_OWN_TEXT);
    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(agreedOwnTextCards($this->company))->toBe([['notice', $notice]])
        ->and(Outbound::proposals($this->company)[0]->subject_id)->toBe($this->customer['room']);
});

it('dohoda o zprávách „sama“: zpráva odejde a oznámení nevznikne', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'alone');

    agreedOwnTextThought($this->company, $this->customer['room']);

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
});

it('dohoda, která zprávu sama nedovolí: kontrola proběhne jednou a řemeslník dostane přesně to znění ke schválení, zákazník nic', function (Closure $agreements, string $topic) {
    $agreements($this->company);

    $model = agreedOwnTextThought($this->company, $this->customer['room'], $topic, after: Reply::withText('Čeká to na něj.'));

    [$card] = Outbound::proposals($this->company);
    expect(ReplyTurns::results($model)[0][0])->toStartWith(WatcherWriting::PENDING)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(agreedOwnTextChecks($model))->toBe(1)
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([])
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['approval'])
        ->and([$card->subject_type, $card->subject_id])->toBe(['room', $this->customer['room']])
        ->and($card->payload['command']['type'])->toBe(CustomerReplyCommand::NAME)
        ->and($card->payload['command']['input'])->toMatchArray([
            'initiated_by' => InitiatedBy::Assistant->value,
            'content' => OwnTextReply::NAME,
            'reply' => ['text' => AGREED_OWN_TEXT, 'topic' => $topic],
        ]);
})->with([
    'zprávy „zeptej se“ pro celou firmu' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask'), 'messages'],
    'firma bez dohody o zprávách' => [fn (Company $company) => null, 'messages'],
    'zpráva o termínu, termíny „zeptej se“' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'appointments', 'ask'), 'appointments'],
    'zpráva o penězích, peníze „zeptej se“' => [function (Company $company): void {
        agreedOwnTextDefaults($company);
        agreedOwnTextMoney($company, 'ask');
    }, 'money'],
    'zpráva o penězích, peníze „sama“, zprávy „zeptej se“' => [function (Company $company): void {
        agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask');
        agreedOwnTextMoney($company, 'alone');
    }, 'money'],
]);

it('„zeptej se“ a údaj bez opory: nic neodejde ani se nepředloží řemeslníkovi', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');

    $model = agreedOwnTextThought($this->company, $this->customer['room'], check: ReplyTurns::checkFinds('Bez nich to pan Hájek nenacení.'), after: ReplyTurns::silent());

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
});

it('řemeslník zprávu schválí: zákazník dostane přesně to znění s původem assistant, v noci až s oknem zpráv', function (string $at, bool $held) {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    agreedOwnTextThought($this->company, $this->customer['room'], after: Reply::withText('Čeká to na něj.'));
    [$card] = Outbound::proposals($this->company);

    Outbound::at($at);
    Proposals::answer($this->company, Proposals::tradesman($this->company), $card->id, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
    $sent = Outbound::outgoing($this->company, $this->customer['room']);

    expect(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toBe(AGREED_OWN_TEXT)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($sent[0]->author_kind)->toBe(AuthorKind::Assistant)
        ->and($sent[0]->held_until !== null)->toBe($held);
})->with(['v okně zpráv' => ['2026-11-09 10:30', false], 've 23:00' => ['2026-11-09 23:00', true]]);

it('druhá zpráva v témž zamyšlení po té, která čeká na souhlas, nevznikne', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    $again = Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Ještě jednou prosím o fotky.', 'topic' => 'messages'], id: 'call_again');

    $model = agreedOwnTextThought($this->company, $this->customer['room'], after: $again);

    expect(agreedOwnTextChecks($model))->toBe(1)
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['approval'])
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([]);
});

it('tah spadne po předložení zprávy a obnoví se: ke schválení čeká jedna a kontrola podruhé neběží', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => agreedOwnTextThought($this->company, $this->customer['room']))->toThrow(TurnFailed::class);
    Turns::repairInserts();

    $resumed = FakeModel::swap([Reply::withText('Čeká to na něj.')]);
    Turns::run($this->company, $this->customer['room'], AssistantMode::Watcher);

    expect(ReplyTurns::results($resumed)[0][0])->toStartWith(WatcherWriting::PENDING)
        ->and(agreedOwnTextChecks($resumed))->toBe(0)
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['approval'])
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([]);
});

it('zpráva o penězích: peníze dohodu nemají, takže přísnější nejsou a zpráva odejde podle dohody o zprávách', function () {
    agreedOwnTextDefaults($this->company);

    agreedOwnTextThought($this->company, $this->customer['room'], 'money');

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['notice']);
});

it('„u peněz se nejdřív zeptej“ drží jen zprávy o penězích, ostatní odejdou', function () {
    agreedOwnTextDefaults($this->company);
    agreedOwnTextMoney($this->company, 'ask');

    agreedOwnTextThought($this->company, $this->customer['room']);

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT]);
});

it('výchozí dohoda o zprávách říká pravdu: jen zprávy vlastními slovy, ne „věci o ostatním“', function () {
    $id = agreedOwnTextDefaults($this->company)['messages'];

    expect(Rules::version($this->company, $id)->canonical_sentence)->toBe('Ve věcech o zprávách zákazníkům vlastními slovy jednej sama a dej vědět.');
});
