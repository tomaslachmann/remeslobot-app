<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Pokyn řemeslníka, nebo vlastní iniciativa Báry (#2064 D2, druhý krok; zakladatel 21. 12. 2026: „jo jdi doporucenou cestou“,
 * 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“): rozhodne tatáž kontrola, která ve zprávě hledá údaje bez opory
 * ({@see InstructedMessageChannel::INSTRUCTED}). Model, který zprávu píše, nic netvrdí. Falešný model tu odpověď kontroly
 * jen říká; jestli ji skutečný model pozná, patří na eval (TODO(#746)). Dohoda o zprávách je výchozí „sama“.
 *
 * | Kontrola řekne | Situace | Výsledek |
 * |---|---|---|
 * | pokyn | ve 21:00 / nad denním stropem | odejde hned s původem `tradesman`, karta nevznikne |
 * | vlastní iniciativa, i když v tahu psal | ve 21:00 / nad denním stropem | karta z téhož znění, nic neodejde |
 * | vlastní iniciativa, i když v tahu psal | v okně zpráv a pod stropem | odejde hned s původem `assistant` |
 * | vlastní iniciativa | zákazník čeká na odpověď po šabloně předání | čeká dál (review #2254 kolo 2 S2); po zprávě na pokyn ne |
 * | pokyn a nález | | nic neodejde samo, totéž znění čeká na jeho ano (#2311) |
 * | nález, který opakování kontroly nepotvrdí (#2381) | v okně zpráv | odejde bez karty; o pokynu platí odpověď téhož opakování |
 * | totéž u zprávy označené jako zpráva o penězích (#2381) | | nic neodejde samo, čeká na jeho ano i s tím, co kontrola našla |
 * | nic, nebo něco jiného než ano | | vlastní iniciativa |
 * | | tah bez jeho slov, i když kontrola řekne pokyn | vlastní iniciativa (`WriteCustomerApprovalTest`) |
 * | | píše Hlídač | kontrola se na pokyn neptá, její schéma je beze změny |
 */

uses(CleanDatabase::class);

const WCO_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    $this->room = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444')['room'];
    // Řemeslník něco napíše a Bára napíše Novákové; kontrola o pokynu řekne `$instructed`.
    $this->ask = fn (bool $instructed, array $findings = []): FakeModel => TradesmanTurns::ask($this->scene, $instructed ? 'Ozvi se Novákové, ať pošle fotky koupelny.' : 'Díky.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WCO_TEXT]), wcoVerdict($instructed, $findings), Reply::withText('Hotovo.'),
    ]);
    $this->cards = fn (): array => array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Verdikt kontroly s odpovědí na otázku po pokynu. @param list<array{quote: string, reason: string, is_finding: bool}> $findings */
function wcoVerdict(bool $instructed, array $findings = []): Reply
{
    return Reply::withText(json_encode(['checked' => $findings, InstructedMessageChannel::INSTRUCTED => $instructed], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** Pole, která po kontrole zahajované zprávy chce schéma její odpovědi, a popis otázky po pokynu. @return array{list<string>, ?string} */
function wcoSchema(FakeModel $model): array
{
    [$check] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
    $schema = json_decode((string) $check->outputSchema?->schema, true, flags: JSON_THROW_ON_ERROR);

    return [$schema['required'], $schema['properties'][InstructedMessageChannel::INSTRUCTED]['description'] ?? null];
}

/** Zákaznice dostane dnes tolik zahájených zpráv, že je u stropu. */
function wcoCapped(object $test): void
{
    foreach (range(1, 2) as $ignored) {
        Outbound::send($test->scene->company, $test->room, new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-09 10:10');
}

dataset('wco_held', [
    've 21:00' => ['2026-11-09 21:00', false],
    'nad denním stropem' => ['2026-11-09 11:00', true],
]);

it('pokyn řemeslníka odejde hned i mimo okno zpráv a nad denním stropem', function (string $at, bool $capped) {
    $capped ? wcoCapped($this) : null;
    $now = Outbound::at($at);

    $model = ($this->ask)(true);
    $sent = WriteCustomerScene::sent($this->scene);
    Outbound::dispatch($now->addMinutes(5)->format('Y-m-d H:i'));

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->initiated_by->toBe(InitiatedBy::Tradesman)->held_until->toBeNull()
        ->and(Outbound::message($this->scene->company, $sent[0]->id))->status->toBe(OutboundStatus::Sent)->body->toBe(WCO_TEXT)
        ->and(($this->cards)())->toBe([]);
})->with('wco_held');

it('vlastní iniciativa v tahu, kde řemeslník něco napsal: mimo okno zpráv a nad denním stropem karta z téhož znění', function (string $at, bool $capped) {
    $capped ? wcoCapped($this) : null;
    Outbound::at($at);

    $model = ($this->ask)(false);
    $cards = ($this->cards)();

    expect(ReplyTurns::results($model))->toBe([[CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($cards)->toHaveCount(1)
        ->and(json_decode((string) $cards[0]['payload'], true, flags: JSON_THROW_ON_ERROR)['command']['input']['reply']['text'])->toBe(WCO_TEXT)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with('wco_held');

it('nález, který opakování kontroly nepotvrdí: zpráva odejde bez karty a o pokynu platí odpověď opakování (#2381)', function (bool $first, bool $repeat, InitiatedBy $origin) {
    BlindFake::scriptedRepeats();
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WCO_TEXT]),
        wcoVerdict($first, [['quote' => 'fotky koupelny', 'reason' => 'nemá oporu', 'is_finding' => true]]), wcoVerdict($repeat),
        Reply::withText('Hotovo.'),
    ]);
    $sent = WriteCustomerScene::sent($this->scene);

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->initiated_by->toBe($origin)->body->toBe(WCO_TEXT)
        ->and(($this->cards)())->toBe([]);
})->with(['pokyn' => [false, true, InitiatedBy::Tradesman], 'vlastní iniciativa' => [true, false, InitiatedBy::Assistant]]);

it('zpráva označená jako o penězích: nález, který opakování kontroly nepotvrdí, ji nechá čekat na jeho ano (#2381)', function (string $topic) {
    BlindFake::scriptedRepeats();
    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WCO_TEXT, 'topic' => $topic]),
        wcoVerdict(true, [['quote' => 'fotky koupelny', 'reason' => 'nemá oporu', 'is_finding' => true]]), wcoVerdict(true),
        Reply::withText('Hotovo.'),
    ]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(CustomerCard::PENDING)->toContain('„fotky koupelny“')
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(($this->cards)())->toHaveCount(1);
})->with(['peníze' => ['money'], 'vystavená faktura' => ['invoice_facts'], 'připomenutí nabídky, část peněz' => ['quote_follow_ups']]);

it('vlastní iniciativa v okně zpráv a pod stropem odejde hned, ale jako Bářina, ne na jeho pokyn', function () {
    $model = ($this->ask)(false);
    $sent = WriteCustomerScene::sent($this->scene);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->initiated_by->toBe(InitiatedBy::Assistant)->body->toBe(WCO_TEXT)
        ->and(($this->cards)())->toBe([]);
});

it('zákazník, kterému šablona slíbila odpověď, na ni po vlastní iniciativě Báry čeká dál, po zprávě na pokyn ne (review #2254 kolo 2 S2)', function (bool $instructed) {
    $input = Rooms::sms($this->scene->company, '+420777555444', 'Kolik to bude stát?')->messageId;
    expect(Outbound::send($this->scene->company, $this->room, new HandoffTemplate, InitiatedBy::Handoff, $input)->ok())->toBeTrue();
    Outbound::dispatch('2026-11-09 10:20');
    $awaits = fn (): bool => CompanyContext::run($this->scene->company->id, fn () => app(RoomResponses::class)->awaitsAnswerAfter($this->room, HandoffTemplate::NAME, null));
    expect($awaits())->toBeTrue();
    Outbound::at('2026-11-09 10:30');

    ($this->ask)($instructed);

    expect(WriteCustomerScene::sent($this->scene))->toHaveCount(1)
        ->and($awaits())->toBe(! $instructed);
})->with(['vlastní iniciativa' => [false], 'pokyn' => [true]]);

it('pokyn nález kontroly nepřebije: zpráva sama neodejde a totéž znění čeká na jeho ano', function () {
    $model = ($this->ask)(true, [['quote' => 'fotky koupelny', 'reason' => 'nemá oporu', 'is_finding' => true]]);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(CustomerCard::PENDING)->toContain('„fotky koupelny“')
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(($this->cards)())->toHaveCount(1);
});

it('co kontrola neřekne jako ano, je ne; bez otázek je verdikt jen z nálezů', function (string $answer, array $questions, array $expected) {
    $check = new ClaimCheck(new FakeModel([Reply::withText($answer)]), app(CheckKinds::class), app(TurnModes::class));

    $verdict = $check->verdict($this->scene->company->id, InitiatedMessageCheck::NAME, ['reply' => WCO_TEXT], $questions);

    expect($verdict->answers)->toBe($expected)->and($verdict->findings)->toBe([]);
})->with([
    'ano' => ['{"checked":[],"instructed":true}', ['instructed' => 'popis'], ['instructed' => true]],
    'ne' => ['{"checked":[],"instructed":false}', ['instructed' => 'popis'], ['instructed' => false]],
    'chybí' => ['{"checked":[]}', ['instructed' => 'popis'], ['instructed' => false]],
    'text místo ano' => ['{"checked":[],"instructed":"ano"}', ['instructed' => 'popis'], ['instructed' => false]],
    'bez otázky' => ['{"checked":[],"instructed":true}', [], []],
]);

it('na pokyn se kontrola ptá jen u zprávy z rozhovoru s řemeslníkem, Hlídačova kontrola je beze změny', function () {
    $tradesman = wcoSchema(($this->ask)(true));
    $company = $this->scene->company;
    CompanyActions::run($company, new RecordCue('room', $this->room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, stihnete ty fotky ještě tento týden?', 'topic' => 'messages'], id: 'call_watcher'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $this->room, AssistantMode::Watcher);

    expect($tradesman)->toBe([['checked', InstructedMessageChannel::INSTRUCTED.ClaimCheck::REASON_SUFFIX, InstructedMessageChannel::INSTRUCTED], InstructedMessageChannel::INSTRUCTED_DESCRIPTION])
        ->and(wcoSchema($model))->toBe([['checked'], null]);
});
