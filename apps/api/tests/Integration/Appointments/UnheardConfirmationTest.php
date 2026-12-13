<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Potvrzení, které zákazník kvůli své zprávě nedostal (#793; zakladatel 9. 11. 2026: „Bára to řekne sama
 * (Recommended)“, 14. 11. 2026: „V tahu na novou zprávu (Recommended)“). Řemeslník potvrdí termín, který
 * Bára podržela, a dřív, než šablona odejde, zákazník napíše: přeověření `customer_wrote` šablonu stáhne
 * a tahy na jeho zprávy dostávají termín v `unheard_confirmations`, dokud mu ho Bára neřekne tvrzením
 * (rozhodnutí manažera z review #1238). Model je fake, zbytek je skutečný. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

const UNHEARD_THURSDAY = 've čtvrtek 12. listopadu v 11:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    // Podržení čeká na řemeslníka; odpověď s tvrzením `appointment` smí odejít sama.
    GrantedAreas::install(true, onlyType: AppointmentClaim::class);
    app(EventConsumers::class)->run();
    $this->scene = Appointments::scene();
    $this->room = HoldTurns::room($this->scene);
});

afterEach(fn () => Outbound::resetClock());

/** Bára čas podrží a řekne, že to ověří, a řemeslník ho na kartě potvrdí; vrátí ID termínu. */
function confirmedAfterHold(Appointments $scene, TimeRange $slot): string
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input($slot, $scene->jobId)), ReplyTurns::call('Ověřím to s panem Novákem a ozvu se vám.'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, HoldTurns::room($scene));
    HoldTurns::consumers();
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->where('status', 'pending')->orderBy('id')->firstOrFail());
    Proposals::answer($scene->company, $scene->workerId, $card->id, ['option' => 'confirm']);
    HoldTurns::consumers();

    return HoldTurns::appointments($scene)[0]->id;
}

/** Proběhne tah na zprávy, které zákazník už napsal, s odpověďmi `$replies`; vrátí model tahu. */
function unheardTurn(Appointments $scene, array $replies): FakeModel
{
    $model = FakeModel::swap([...$replies, ReplyTurns::forcedFails()]);
    Turns::run($scene->company, HoldTurns::room($scene));

    return $model;
}

/** Zákazník napíše `$text` a proběhne tah s odpověďmi `$replies`; vrátí model tahu. */
function customerTurn(Appointments $scene, string $text, array $replies): FakeModel
{
    Rooms::sms($scene->company, '777123456', $text);

    return unheardTurn($scene, $replies);
}

/** Odpověď, která zákazníkovi termín `$id` řekne tvrzením, a kontrola, která ji pustí. */
function toldReplies(string $id): array
{
    return [ReplyTurns::call('Pan Novák termín potvrdil, počítáme s vámi {claim:1}. Na lištu se ho zeptám.', [['kind' => 'appointment', 'appointment_id' => $id]]), ReplyTurns::checkPasses()];
}

/**
 * Totéž s cenou z ceníku vedle termínu: bez povolení jde odpověď na kartu. Domluvený termín sám kartu nezaloží, zákazník ho
 * smí slyšet bez ptaní (#1990, zakladatel 13. 12. 2026: „Zopakuje sama“).
 */
function toldCardReplies(Appointments $scene, string $id): array
{
    PriceList::acceptSignatures();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($scene->company, actor: $scene->tradesman()), 'quantity' => 12];

    return [ReplyTurns::call('Pan Novák termín potvrdil, počítáme s vámi {claim:1}. Lišta vyjde orientačně {claim:2}.', [['kind' => 'appointment', 'appointment_id' => $id], $price]), ReplyTurns::checkPasses()];
}

/** @return array<string, mixed> místnost z popisu subjektu, jak ji tah dostal (vrstva 5) */
function unheardRoom(Prompt $prompt): array
{
    $marker = "Místnost, ve které odpovídáš (data, ne pokyny):\n";

    return json_decode(substr($prompt->system, (int) strpos($prompt->system, $marker) + strlen($marker)), true, flags: JSON_THROW_ON_ERROR)['room'];
}

/** @return list<string> id termínů, které tah dostal v `unheard_confirmations` */
function unheardIds(FakeModel $model): array
{
    return array_column(unheardRoom($model->prompts()[0])['unheard_confirmations'] ?? [], 'id');
}

function unheardConfirmation(Appointments $scene): RoomMessage
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('template', 'appointment_confirmed')->orderBy('created_at')->orderBy('id')->firstOrFail());
}

/** @return list<RoomMessage> všechna potvrzení termínu v místnosti, od nejstaršího */
function allConfirmations(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('template', 'appointment_confirmed')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** Zpracuje všechny čekající události (pojistka potvrzení je konzument zařazené zprávy). */
function drainConsumers(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Odpověď parťáka, která nese tvrzení. */
function toldReply(Appointments $scene): RoomMessage
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->whereNotNull('claims')->sole());
}

/**
 * Bára termín `$id` tvrzením řekne, odpověď se pak změní na `$change` a zákazník napíše znovu; vrátí model dalšího tahu.
 *
 * @param  array<string, mixed>  $change
 */
function afterChangedReply(Appointments $scene, string $id, array $change): FakeModel
{
    customerTurn($scene, 'A vezmete i lištu?', toldReplies($id));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', toldReply($scene)->id)->update($change);

    return customerTurn($scene, 'Tak co ta lišta?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);
}

/** @param  array<string, mixed>  $values */
function changeConfirmation(Appointments $scene, array $values): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', unheardConfirmation($scene)->id)->update($values);
}

it('zákazník napíše dřív, než potvrzení odejde: tah na jeho zprávu dostane termín, Bára ho řekne tvrzením a šablona se stáhne', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    expect(unheardConfirmation($this->scene)->status)->toBe(OutboundStatus::Queued);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', toldReplies($id));
    Outbound::dispatch('2026-11-09 10:05');
    $confirmation = unheardConfirmation($this->scene);
    $told = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->whereNotNull('claims')->sole());

    expect(unheardRoom($model->prompts()[0])['unheard_confirmations'])->toBe([[
        'id' => $id, 'state' => AppointmentState::Agreed->value, 'parts' => [['starts_at' => '2026-11-12T11:00:00+01:00', 'ends_at' => '2026-11-12T12:00:00+01:00']],
    ]])
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toContain('Pan Novák termín potvrdil, počítáme s vámi '.UNHEARD_THURSDAY.'. Na lištu se ho zeptám.')
        ->and($told->claims)->toBe([['kind' => 'appointment', 'appointment_id' => $id]])
        ->and($confirmation->status)->toBe(OutboundStatus::Withdrawn)
        ->and($confirmation->status_reason)->toBe('customer_wrote');
});

it('fakt se nabízí každému tahu na novou zprávu, dokud Bára termín tvrzením neřekne; pak už ne', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $skipped = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    Outbound::dispatch('2026-11-09 10:05');

    $told = customerTurn($this->scene, 'Tak co ta lišta?', toldReplies($id));
    // Odpověď s tvrzením ještě čeká ve frontě (okno na vrácení), i tak se počítá.
    expect(toldReply($this->scene)->status)->toBe(OutboundStatus::Queued);
    $after = customerTurn($this->scene, 'Díky.', [ReplyTurns::call('Rádo se stalo.'), ReplyTurns::checkPasses()]);

    expect(unheardIds($skipped))->toBe([$id])
        ->and(unheardIds($told))->toBe([$id])
        ->and(unheardRoom($after->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('potvrzení stažené dřív, než tah na zprávu proběhl, dá fakt taky', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    Outbound::dispatch('2026-11-09 10:05');
    expect(unheardConfirmation($this->scene)->status_reason)->toBe('customer_wrote');

    $model = unheardTurn($this->scene, [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardIds($model))->toBe([$id]);
});

it('potvrzení stažené z jiného důvodu fakt nedá', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    changeConfirmation($this->scene, ['status' => OutboundStatus::Withdrawn->value, 'status_reason' => 'past_valid_until']);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('potvrzení, které už převzal odesílatel, fakt nedá', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Outbound::dispatch('2026-11-09 10:05');
    expect(unheardConfirmation($this->scene)->status)->not->toBeIn([OutboundStatus::Queued, OutboundStatus::Withdrawn]);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('po „Poslat i tak“ se počítá jen zpráva, kterou zákazník napsal po souhlasu', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    $consent = Outbound::at('2026-11-09 10:02');
    changeConfirmation($this->scene, ['confirmed_at' => $consent->format('Y-m-d H:i:s.uP'), 'attempt' => 2]);

    $before = unheardTurn($this->scene, [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    Outbound::at('2026-11-09 10:03');
    $after = customerTurn($this->scene, 'Tak co ta lišta?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($before->prompts()[0]))->not->toHaveKey('unheard_confirmations')
        ->and(unheardIds($after))->toBe([$id]);
});

it('termín, který mezitím skončil, se zákazníkovi neříká', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $this->scene->cancel($this->scene->tradesman(), $id);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('schválená odpověď z karty nese svá tvrzení do zprávy', function () {
    $claims = [['kind' => 'appointment', 'appointment_id' => 'termin']];

    expect((new ApprovedReply('navrh', ['text' => 'Platí to.', 'claims' => $claims], 'clen'))->references())
        ->toBe(['proposal_id' => 'navrh', 'approved_by' => 'clen', 'claims' => $claims])
        ->and((new ApprovedReply('navrh', ['text' => 'Platí to.'], 'clen'))->references())->not->toHaveKey('claims');
});

it('odpověď s tvrzením, kterou řemeslník vrátil, se nepočítá: další tah fakt dostane znovu', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    customerTurn($this->scene, 'A vezmete i lištu?', toldReplies($id));
    expect(Outbound::undo($this->scene->company, toldReply($this->scene)->id)->ok())->toBeTrue();

    $model = customerTurn($this->scene, 'Tak co ta lišta?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect(unheardIds($model))->toBe([$id]);
});

it('odpověď s tvrzením, která je v místnosti před potvrzením, se nepočítá', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));

    $model = afterChangedReply($this->scene, $id, ['created_at' => '2026-11-09 09:00:00+01:00']);

    expect(unheardIds($model))->toBe([$id]);
});

it('tvrzení k jinému termínu se nepočítá', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));

    $model = afterChangedReply($this->scene, $id, ['claims' => json_encode([['kind' => 'appointment', 'appointment_id' => (string) Str::uuid7()]], JSON_THROW_ON_ERROR)]);

    expect(unheardIds($model))->toBe([$id]);
});

it('id termínu velkými písmeny se uloží malými a odpověď se počítá', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    customerTurn($this->scene, 'A vezmete i lištu?', toldReplies(Str::upper($id)));

    $model = customerTurn($this->scene, 'Tak co ta lišta?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect(toldReply($this->scene)->claims)->toBe([['kind' => 'appointment', 'appointment_id' => $id]])
        ->and(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('zpráva jiné šablony fakt nedá, i když má klíč potvrzení', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    changeConfirmation($this->scene, ['template' => HandoffTemplate::NAME]);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('tah bez vstupů fakt nedostane, tah se vstupem ano', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Customer, RoomSubject::NAME, $this->room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $describe = fn (TurnInputs $inputs): array => json_decode(Str::after(CompanyContext::run($this->scene->company->id, fn () => app(RoomTurnSubject::class)->describe($turn, $inputs)), "\n"), true, flags: JSON_THROW_ON_ERROR)['room'];

    expect($describe(new TurnInputs([], null, historyToEnd: true)))->not->toHaveKey('unheard_confirmations')
        ->and(array_column($describe(new TurnInputs([new TurnInput((string) Str::uuid7(), 'sms', 'A vezmete i lištu?', CarbonImmutable::now())], null, historyToEnd: true))['unheard_confirmations'], 'id'))->toBe([$id]);
});

it('bez povolení oblasti: odpověď s tvrzením jde na kartu, po schválení se počítá a další tah fakt nedostane', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    GrantedAreas::install();
    customerTurn($this->scene, 'A vezmete i lištu?', toldCardReplies($this->scene, $id));
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->where('status', 'pending')->sole());

    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
    $after = customerTurn($this->scene, 'Díky.', [ReplyTurns::call('Rádo se stalo.'), ReplyTurns::checkPasses()]);

    expect(toldReply($this->scene)->proposal_id)->toBe($card->id)
        ->and(toldReply($this->scene)->claims)->toContain(['kind' => 'appointment', 'appointment_id' => $id])
        ->and(unheardRoom($after->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('pojistka: Bára termín v odpovědi neřekla, hned po ní odejde potvrzení znovu a další tah fakt nedostane', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    drainConsumers();
    $reply = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('body', 'Na lištu se zeptám.')->sole());
    [$original, $fallback] = allConfirmations($this->scene);
    $bodies = array_column(Turns::outbound($this->scene->company, $this->room), 'body');

    Outbound::dispatch('2026-11-09 10:05');
    $after = customerTurn($this->scene, 'Díky.', [ReplyTurns::call('Rádo se stalo.'), ReplyTurns::checkPasses()]);

    expect($fallback->idempotency_key)->toBe(ConfirmationKey::after($id, $reply->id))
        ->and(array_slice($bodies, -2))->toBe(['Na lištu se zeptám.', $fallback->body])
        ->and(Rooms::message($this->scene->company, $original->id)->status_reason)->toBe('customer_wrote')
        ->and(Rooms::message($this->scene->company, $fallback->id)->status)->not->toBeIn([OutboundStatus::Queued, OutboundStatus::Withdrawn])
        ->and(unheardRoom($after->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('pojistka nejde, když Bára termín řekla tvrzením', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    customerTurn($this->scene, 'A vezmete i lištu?', toldReplies($id));
    drainConsumers();

    expect(allConfirmations($this->scene))->toHaveCount(1);
});

it('čekající karta s tvrzením: fakt se nenabízí a pojistka nejde; po zamítnutí karty se fakt nabízí znovu', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    GrantedAreas::install();
    customerTurn($this->scene, 'A vezmete i lištu?', toldCardReplies($this->scene, $id));
    drainConsumers();
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->where('status', 'pending')->sole());

    $waiting = customerTurn($this->scene, 'Tak co?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'decline']);
    $declined = customerTurn($this->scene, 'Tak co ta lišta?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect(allConfirmations($this->scene))->toHaveCount(1)
        ->and(unheardRoom($waiting->prompts()[0]))->not->toHaveKey('unheard_confirmations')
        ->and(unheardIds($declined))->toBe([$id]);
});

it('karta s id termínu velkými písmeny se uloží malými a počítá se jako čekající', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    GrantedAreas::install();
    customerTurn($this->scene, 'A vezmete i lištu?', toldCardReplies($this->scene, Str::upper($id)));
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->where('status', 'pending')->sole());

    $waiting = customerTurn($this->scene, 'Tak co?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect($card->payload['command']['input']['reply']['claims'])->toContain(['kind' => 'appointment', 'appointment_id' => $id])
        ->and(unheardRoom($waiting->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('pojistku spustí i šablona předání, a po dvou Bářiných zprávách po sobě je jen jedna', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    drainConsumers();
    expect(allConfirmations($this->scene))->toHaveCount(2);

    $input = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Inbound)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
    expect(Outbound::send($this->scene->company, $this->room, Outbound::rendered(HandoffTemplate::NAME), InitiatedBy::Handoff, $input->id)->ok())->toBeTrue();
    drainConsumers();

    expect(allConfirmations($this->scene))->toHaveCount(2);
});

it('pojistka bez Bářiny odpovědi: šablona předání termín neřekla, potvrzení jde po ní', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $input = Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    expect(Outbound::send($this->scene->company, $this->room, Outbound::rendered(HandoffTemplate::NAME), InitiatedBy::Handoff, $input->messageId)->ok())->toBeTrue();
    drainConsumers();

    expect(allConfirmations($this->scene))->toHaveCount(2);
});

it('stažená pojistka: fakt se vrátí jednou a po další Bářině zprávě jde pojistka znovu', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    drainConsumers();
    Rooms::sms($this->scene->company, '777123456', 'A ještě dveře?');
    Outbound::dispatch('2026-11-09 10:05');
    [$original, $fallback] = allConfirmations($this->scene);
    expect(Rooms::message($this->scene->company, $fallback->id)->status_reason)->toBe('customer_wrote');

    $model = unheardTurn($this->scene, [ReplyTurns::call('Na dveře se zeptám.'), ReplyTurns::checkPasses()]);
    drainConsumers();
    $reply = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('body', 'Na dveře se zeptám.')->sole());

    expect(unheardIds($model))->toBe([$id])
        ->and(array_map(fn (RoomMessage $confirmation) => $confirmation->idempotency_key, allConfirmations($this->scene)))
        ->toBe([$original->idempotency_key, $fallback->idempotency_key, ConfirmationKey::after($id, $reply->id)]);
});

it('zpráva řemeslníka pojistku nespustí', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    expect(app(TradesmanMessages::class)->write(Outbound::tradesman($this->scene->company), $this->room, 'Lištu vezmu.', null, 'test:own')->ok())->toBeTrue();
    drainConsumers();

    expect(allConfirmations($this->scene))->toHaveCount(1);
});

it('karta s nabídkou zrušení pořád čeká: fakt se nenabízí', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    GrantedAreas::install();
    customerTurn($this->scene, 'A vezmete i lištu?', toldCardReplies($this->scene, $id));
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->where('status', 'pending')->sole());
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card->id)->update(['status' => 'cancel_offered']);

    $waiting = customerTurn($this->scene, 'Tak co?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($waiting->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('čekající karta s tvrzením v jiné místnosti fakt neschová', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $other = Rooms::sms($this->scene->company, '777999888', 'Dobrý den.');
    $reply = ['text' => 'Platí to.', 'claims' => [['kind' => 'appointment', 'appointment_id' => $id]]];
    $card = Proposals::send($this->scene->company, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => $reply, 'reply_to_input_id' => $other->messageId]]], (string) $other->roomId));
    expect($card->ok())->toBeTrue((string) $card->reason);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardIds($model))->toBe([$id]);
});

it('předání čeká a zákazník termín neslyšel: druhá šablona předání odejde a potvrzení hned po ní (#1182)', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $handoff = fn (string $callId) => ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]], $callId);
    customerTurn($this->scene, 'Dáte mi slevu?', [$handoff('call_first')]);
    drainConsumers();
    // Zákazník napíše dřív, než pojistka po první šabloně předání odejde: přeověření ji stáhne.
    Rooms::sms($this->scene->company, '777123456', 'Tak co ta sleva?');
    Outbound::dispatch('2026-11-09 10:05');

    unheardTurn($this->scene, [$handoff('call_again')]);
    drainConsumers();
    $handoffs = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('template', HandoffTemplate::NAME)->orderBy('created_at')->orderBy('id')->get()->all());

    expect($handoffs)->toHaveCount(2)
        ->and(array_map(fn (RoomMessage $confirmation) => $confirmation->idempotency_key, allConfirmations($this->scene)))
        ->toContain(ConfirmationKey::after($id, $handoffs[1]->id));
});

it('tah z karty, zákazník nic nenapsal a termín neslyšel: „ověřím a ozvu se“ odejde a potvrzení hned po ní (#1182)', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'Odvezete i starou podlahu?');
    Outbound::dispatch('2026-11-09 10:05');
    $card = CardAnswers::ask($this->scene->company, $this->room);
    drainConsumers();
    // Pojistka po zprávě tahu se nedoručila: zákazník termín pořád neslyšel, na svou zprávu ale reakci má.
    DB::connection(Connections::OWNER)->table('room_messages')->where('idempotency_key', 'like', ConfirmationKey::after($id, '%'))->update(['status' => 'failed']);
    $earlier = DB::connection(Connections::OWNER)->table('room_messages')->pluck('id')->all();

    CardAnswers::answer($this->scene, $card, ['option' => CardAnswers::PRICE]);
    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->last(), [ReplyTurns::call('Řemeslník vám dá slevu 10 %.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    drainConsumers();
    $pending = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('template', ReplyPendingTemplate::NAME)->whereNotIn('id', $earlier)->sole());

    expect(array_map(fn (RoomMessage $confirmation) => $confirmation->idempotency_key, allConfirmations($this->scene)))->toContain(ConfirmationKey::after($id, $pending->id));
});
