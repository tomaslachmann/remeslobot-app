<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCardCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rules;

/*
 * Vlastní text, který Hlídač zákazníkovi zahajuje sama, pod dohodou o zprávách (#2023), přes skutečné výchozí dohody
 * nové firmy (`DefaultAgreements`, jak je zapisuje registrace) a produkční povolení (`AutonomyRules`, žádné
 * `GrantedAreas`). Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. O zprávě
 * rozhoduje nejkonkrétnější dohoda (zakladatel 25. 12. 2026). Předání slov řemeslníka po odpovědi na kartu hlídá `WatcherRelaysWordsTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma s výchozími dohodami (jako po registraci) | zpráva odejde a řemeslník dostane oznámení s jejím textem |
 * | věta výchozí dohody o zprávách | „Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.“ |
 * | k dohodě o zprávách dohoda o komunikaci „nedávej vědět“ | zpráva odejde, oznámení je jen v deníku |
 * | dohoda o zprávách „zeptej se“ pro celou firmu | kontrola jednou, karta s týmž zněním (`own_text`, původ `tradesman`), zákazníkovi nic (#1281 A4) |
 * | firma bez dohody o zprávách (založená před ní, nebo ji zrušila), i zpráva o termínu, u kterých jedná sama | karta stejně |
 * | zpráva o penězích, „ve všem se zeptej“ a potom „zprávy piš sama“ | karta |
 * | zpráva o termínu, termíny „zeptej se“ | karta |
 * | potvrzení přijetí vlastními slovy, u potvrzení „zeptej se“; připomenutí nabídky, u nabídek „zeptej se“ | karta (#56) |
 * | připomenutí nabídky, „u peněz se zeptej“ a potom „nabídky připomínej sama“ | odejde: platí nejkonkrétnější dohoda (#56; zakladatel 25. 12. 2026); oznámení chce dohoda o zprávách |
 * | potvrzení přijetí, „na zprávy se zeptej“ a potom „potvrzení posílej sama“ | odejde ze stejného důvodu |
 * | zpráva o termínu, termíny výchozí „dej vědět“, „na zprávy se zeptej“ | karta: dohody se kříží, platí přísnější |
 * | zpráva o penězích, „u peněz se nejdřív zeptej“ (zakladatel 22. 12. 2026: „Ano, a říct to slovy (Doporučeno)“) | karta |
 * | zpráva o penězích, peníze „sama“, zprávy „zeptej se“ | karta: dohoda o penězích zprávy nepouští |
 * | „zeptej se“ a kontrola najde údaj bez opory | nic neodejde, karta nevznikne |
 * | schválená karta (zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru (Doporučeno)“) | odejde přesně to znění hned, i ve 23:00, autor parťák, původ `tradesman`; s „Ráno v …“ ráno |
 * | schválená s „Ráno v …“ a zákazník v noci napíše | ráno odejde |
 * | schválená po třech zahájených zprávách dne | odejde, bez „Poslat i tak?“ |
 * | plný denní strop karet | nic neodejde, karta nevznikne, model dostane důvod |
 * | druhá zpráva v témž zamyšlení po kartě | nevznikne: kartou zamyšlení končí a model se už nevolá (#56) |
 * | obnovený tah po kartě | druhá karta nevznikne, model ani kontrola neběží |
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
 * Výchozí dohody nové firmy zapsané stejnou akcí jako při registraci; vrátí ID verzí podle oblasti, u druhu bez oblasti podle druhu.
 *
 * @return array<string, string>
 */
function agreedOwnTextDefaults(Company $company): array
{
    $ids = [];
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $ids[(string) ($agreement->params['area'] ?? $agreement->kind)] = Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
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
    // Později než výchozí dohody: jiná úroveň v penězích ukončí výchozí dohodu o připomínání nabídek (#56).
    Outbound::at('2026-11-09 10:01');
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

/** Řemeslník v čase `$at` schválí jedinou kartu se zprávou, s `$morning` volbou „Ráno v …“; vrátí zprávu, kterou zařadila. */
function agreedOwnTextApproved(Company $company, string $room, string $at, bool $morning = false): RoomMessage
{
    [$card] = array_values(array_filter(Outbound::proposals($company), fn (Proposal $proposal) => $proposal->type === 'approval'));
    Outbound::at($at);
    Proposals::answer($company, Proposals::tradesman($company), $card->id, SendAt::chosen($company, $card->id, $morning));
    Turns::drainEvents();
    $sent = array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->proposal_id === $card->id));
    expect(Proposals::load($company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)->and($sent)->toHaveCount(1);

    return $sent[0];
}

it('firma s výchozími dohodami jako po registraci: Hlídač napíše zákazníkovi a řemeslník dostane oznámení, co a komu napsala', function () {
    agreedOwnTextDefaults($this->company);

    agreedOwnTextThought($this->company, $this->customer['room']);

    $notice = sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::SENT), AGREED_OWN_TEXT);
    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(agreedOwnTextCards($this->company))->toBe([['notice', $notice]])
        ->and(Outbound::proposals($this->company)[0]->subject_id)->toBe($this->customer['room']);
});

it('k dohodě o zprávách „o zprávách, které píšeš sama, mi nedávej vědět“: zpráva odejde a oznámení je jen v deníku', function () {
    agreedOwnTextDefaults($this->company);
    Rules::agreeInitiatedNotify($this->company, 'log', 'messages');

    agreedOwnTextThought($this->company, $this->customer['room']);

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
});

it('dohoda, která zprávu sama nedovolí: kontrola proběhne jednou a řemeslník dostane přesně to znění ke schválení, zákazník nic', function (Closure $agreements, string $topic) {
    $agreements($this->company);

    $model = agreedOwnTextThought($this->company, $this->customer['room'], $topic);

    [$card] = Outbound::proposals($this->company);
    expect(agreedOwnTextChecks($model))->toBe(1)
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([])
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['approval'])
        ->and([$card->subject_type, $card->subject_id])->toBe(['room', $this->customer['room']])
        ->and($card->payload['command']['type'])->toBe(CustomerReplyCommand::NAME)
        ->and($card->payload['command']['input'])->toMatchArray([
            'initiated_by' => InitiatedBy::Tradesman->value,
            'content' => OwnTextReply::NAME,
            'reply' => ['text' => AGREED_OWN_TEXT, 'topic' => $topic],
        ]);
})->with([
    'zprávy „zeptej se“ pro celou firmu' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask'), 'messages'],
    'firma bez dohody o zprávách' => [fn (Company $company) => null, 'messages'],
    'zpráva o termínu, termíny „zeptej se“' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'appointments', 'ask'), 'appointments'],
    'zpráva o termínu, termíny výchozí, zprávy „zeptej se“' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask'), 'appointments'],
    'zpráva o termínu, dohoda o zprávách zrušená' => [function (Company $company): void {
        $defaults = agreedOwnTextDefaults($company);
        Outbound::at('2026-11-09 10:01');
        expect(CompanyActions::run($company, new EndRule($defaults['messages']), actor: Rules::tradesman($company))->ok())->toBeTrue();
    }, 'appointments'],
    'potvrzení přijetí, u něj „zeptej se“' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'message_receipts', 'ask'), 'message_receipts'],
    'připomenutí nabídky, u nich „zeptej se“' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'quote_follow_ups', 'ask'), 'quote_follow_ups'],
    'zpráva o penězích, peníze „zeptej se“' => [function (Company $company): void {
        agreedOwnTextDefaults($company);
        agreedOwnTextMoney($company, 'ask');
    }, 'money'],
    'zpráva o penězích, peníze „sama“, zprávy „zeptej se“' => [function (Company $company): void {
        agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask');
        agreedOwnTextMoney($company, 'act');
    }, 'money'],
]);

// Zakladatel 25. 12. 2026: „Platí nejkonkrétnější dohoda“, stejně v obou užších oblastech.
it('širší oblast „zeptej se“ a potom užší „sama“: vlastní text o užší odejde bez karty', function (string $wider, string $topic, array $cards) {
    $defaults = agreedOwnTextDefaults($this->company);
    $wider === 'money' ? agreedOwnTextMoney($this->company, 'ask') : agreedOwnTextLevel($this->company, $defaults, $wider, 'ask');
    Outbound::at('2026-11-09 10:02');
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => $topic]));
    // Ticho, které dřív nesla úroveň `alone`, nese po převodu zúžená dohoda o komunikaci v téže oblasti (ADR 0051).
    Rules::agreeInitiatedNotify($this->company, 'log', $topic);

    agreedOwnTextThought($this->company, $this->customer['room'], $topic);

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe($cards);
})->with(['připomenutí nabídky v penězích' => ['money', 'quote_follow_ups', ['notice']], 'potvrzení přijetí ve zprávách' => ['messages', 'message_receipts', []]]);

// Dohoda „ve všem“ je obecnější než dohoda o zprávách (zakladatel 27. 12. 2026 k „ve všem se ptej“ a „zprávy piš sama“
// u zprávy o penězích: „Zprávy piš sama (Recommended)“).
it('ve všem „zeptej se“ a potom zprávy „sama“: vlastní text o penězích odejde bez karty', function () {
    agreedOwnTextDefaults($this->company);
    Outbound::at('2026-11-09 10:01');
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask']));
    Outbound::at('2026-11-09 10:02');
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));

    agreedOwnTextThought($this->company, $this->customer['room'], 'money');

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(array_column(agreedOwnTextCards($this->company), 0))->not->toContain('approval');
});

it('„zeptej se“ a údaj bez opory: nic neodejde ani se nepředloží řemeslníkovi', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');

    $model = agreedOwnTextThought($this->company, $this->customer['room'], check: ReplyTurns::checkFinds('Bez nich to pan Hájek nenacení.'), after: ReplyTurns::silent());

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
});

it('řemeslník zprávu schválí: zákazník dostane přesně to znění hned jako z rozhovoru, i v noci; s „Ráno v …“ až ráno', function (string $at, bool $morning) {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    agreedOwnTextThought($this->company, $this->customer['room']);

    $sent = agreedOwnTextApproved($this->company, $this->customer['room'], $at, $morning);

    expect($sent->body)->toBe(AGREED_OWN_TEXT)
        ->and($sent->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent->author_kind)->toBe(AuthorKind::Assistant)
        ->and($sent->held_until !== null)->toBe($morning);
})->with(['v okně zpráv' => ['2026-11-09 10:30', false], 've 23:00' => ['2026-11-09 23:00', false], 've 23:00 s „Ráno v …“' => ['2026-11-09 23:00', true]]);

it('schválená ve 23:00 na ráno a zákazník ve 23:30 napíše: ráno přesto odejde', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    agreedOwnTextThought($this->company, $this->customer['room']);
    $approved = agreedOwnTextApproved($this->company, $this->customer['room'], '2026-11-09 23:00', morning: true);

    Outbound::at('2026-11-09 23:30');
    Outbound::write($this->company, $this->customer, 'sms');
    Outbound::dispatch('2026-11-10 09:00');

    expect(Outbound::message($this->company, $approved->id)->status)->toBe(OutboundStatus::Sent);
});

it('schválená po třech zahájených zprávách dne: odejde a podruhé se Bára neptá', function () {
    foreach (range(1, 3) as $ignored) {
        Outbound::send($this->company, $this->customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    // Převzetí po jedné: další zpráva čeká, dokud se rozhoduje o oznámení AI v první.
    foreach (['10:02', '10:03', '10:04'] as $time) {
        Outbound::dispatch("2026-11-09 {$time}");
    }
    agreedOwnTextThought($this->company, $this->customer['room']);
    $approved = agreedOwnTextApproved($this->company, $this->customer['room'], '2026-11-09 10:10');

    Outbound::dispatch('2026-11-09 10:15');
    app(EventConsumers::class)->run();

    expect(Outbound::message($this->company, $approved->id)->status)->toBe(OutboundStatus::Sent)
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['approval']);
});

it('denní strop karet je plný: zpráva neodejde, ke schválení nevznikne a Bára se dozví proč', function () {
    Config::set('assistant.cards.company_daily', 0);

    $model = agreedOwnTextThought($this->company, $this->customer['room'], after: ReplyTurns::silent());

    expect(ReplyTurns::results($model)[0][0])->toStartWith(CustomerCard::NOT_PENDING)->toContain(DailyCardCap::FULL)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
});

it('druhá zpráva v témž zamyšlení po té, která čeká na souhlas, nevznikne', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    $again = Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Ještě jednou prosím o fotky.', 'topic' => 'messages'], id: 'call_again');

    $model = agreedOwnTextThought($this->company, $this->customer['room'], after: $again);

    expect(agreedOwnTextChecks($model))->toBe(1)
        ->and($model->prompts())->toHaveCount(2)
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['approval'])
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([]);
});

it('tah spadne po předložení zprávy a obnoví se: ke schválení čeká jedna a kontrola podruhé neběží', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'ask');
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => agreedOwnTextThought($this->company, $this->customer['room']))->toThrow(TurnFailed::class);
    Turns::repairInserts();

    $resumed = FakeModel::swap([]);
    Turns::run($this->company, $this->customer['room'], AssistantMode::Watcher);

    expect($resumed->prompts())->toBe([])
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

it('témata zprávy mají pro psaní i kontrolu jeden výčet, i s užšími oblastmi (#56)', function () {
    $topics = 'týká: appointments termínů, money peněz (faktura, záloha, platba, cena), messages všeho ostatního (i zpráva s přiloženým dokumentem), message_receipts potvrzení, že je zpráva zákazníka předaná řemeslníkovi (část messages), quote_follow_ups připomenutí odeslané nabídky (část money). ';

    $tool = app(WriteCustomerTool::class)->definition();
    // Nabízí jen oblasti, které popis vysvětluje: ne třeba `invoice_facts` s výchozí dohodou „jednej sama“.
    expect($tool->description)->toContain($topics)
        ->and(json_decode($tool->parametersSchema, true)['properties']['topic']['enum'])->toBe(['appointments', 'money', 'messages', 'message_receipts', 'quote_follow_ups'])
        ->and(app(InitiatedMessageCheck::class)->instructions())->toContain($topics);
});

it('výchozí dohoda o zprávách říká pravdu: jen zprávy vlastními slovy a potvrzení přijetí, ne „věci o ostatním“', function () {
    $id = agreedOwnTextDefaults($this->company)['messages'];

    expect(Rules::version($this->company, $id)->canonical_sentence)->toBe('Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.');
});

it('zpráva puštěná dohodou čeká na ráno a řemeslník dohodu mezitím zruší: ráno neodejde', function () {
    $defaults = agreedOwnTextDefaults($this->company);
    Outbound::at('2026-11-09 21:00');
    agreedOwnTextThought($this->company, $this->customer['room']);
    [$message] = Outbound::outgoing($this->company, $this->customer['room']);

    Outbound::at('2026-11-09 21:30');
    CompanyActions::run($this->company, new EndRule($defaults['messages']), actor: Rules::tradesman($this->company));
    Outbound::dispatch('2026-11-10 09:00');

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('agreement_asks');
});
