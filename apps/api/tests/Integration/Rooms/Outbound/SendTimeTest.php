<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Proposals\SendAt;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Kdy zpráva zákazníkovi odejde (#2549, ADR 0051, Čas odeslání zprávy zákazníkovi; scénáře Č1–Č16, 20, 21, 44 a 44b
 * z `docs/architektura/dohody-scenare.md`): jen hned, nebo na nejbližší začátek doby zpráv. Celou cestou od karty nebo
 * myšlení Báry po odeslání. Firma má dobu zpráv po–pá 8–18 a pásmo Praha; 27. 11. 2026 je pátek, 1. 12. úterý.
 *
 * | Kdo souhlasil | Kdy odejde |
 * |---|---|
 * | zákazník začal (odpověď) | hned, i v noci |
 * | člen bez odkladu | hned, i v noci |
 * | člen s odkladem | začátek doby zpráv |
 * | dohoda, nebo nikdo (Bára sama) | v době zpráv hned, jinak její začátek |
 *
 * Č7 (faktura) je v `InvoiceSendTest`, karta termínu vyřízená dohodou v `AppointmentCardByAgreementTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
    $this->quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    $this->status = fn (RoomMessage $message): ?OutboundStatus => Outbound::message($this->company, $message->id)->status;
    // Bára připomene nabídku v `$at`; bez dohody „zeptej se“ sama.
    $this->alone = function (string $at): RoomMessage {
        Outbound::at($at);
        QuoteFollowUps::thought($this->company, $this->job, $this->quote);

        return QuoteFollowUps::sent($this->company, $this->room)[0];
    };
    // Dohoda „zeptej se“: karta s připomínkou vznikne den předem odpoledne (v noci Bára nemyslí), řemeslník ji schválí
    // v `$at`, s `$later` odkladem.
    $this->approved = function (string $at, bool $later = false): RoomMessage {
        QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
        Outbound::at(CarbonImmutable::parse($at)->subDay()->format('Y-m-d').' 15:00');
        QuoteFollowUps::thought($this->company, $this->job, $this->quote);
        Outbound::at($at);
        QuoteFollowUps::approve($this->company, later: $later);

        return QuoteFollowUps::sent($this->company, $this->room)[0];
    };
    // Zákaz zpráv o nabídkách, uzavřený teď.
    $this->ban = fn () => Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'quote_follow_ups']));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('řemeslník zvolí „hned“: zpráva nečeká, odejde po minutě na vrácení, i večer, v noci a o víkendu', function (string $at, string $after) {
    $message = ($this->approved)($at);
    $held = $message->held_until;
    Outbound::dispatch($at);
    $inUndoWindow = ($this->status)($message);
    Outbound::dispatch($after);

    expect($held)->toBeNull()
        ->and($inUndoWindow)->toBe(OutboundStatus::Queued)
        ->and(($this->status)($message))->toBe(OutboundStatus::Sent);
})->with([
    'Č1 úterý 15:00' => ['2026-12-01 15:00', '2026-12-01 15:01'],
    'Č2 úterý 19:30' => ['2026-12-01 19:30', '2026-12-01 19:31'],
    'Č5 a 44b úterý 23:00' => ['2026-12-01 23:00', '2026-12-01 23:01'],
    '20 sobota 10:00' => ['2026-11-28 10:00', '2026-11-28 10:01'],
]);

it('řemeslník zprávu odloží: čeká na nejbližší začátek doby zpráv, dřív neodejde', function (string $at, string $before, string $opens) {
    $message = ($this->approved)($at, later: true);
    Outbound::dispatch($before);
    $early = ($this->status)($message);
    Outbound::dispatch($opens);

    expect($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe($opens)
        ->and($early)->toBe(OutboundStatus::Queued)
        ->and(($this->status)($message))->toBe(OutboundStatus::Sent);
})->with([
    'Č3 úterý 19:30' => ['2026-12-01 19:30', '2026-12-02 07:59', '2026-12-02 08:00'],
    'Č4 úterý 23:00' => ['2026-12-01 23:00', '2026-12-02 07:59', '2026-12-02 08:00'],
    'po půlnoci téhož dne' => ['2026-12-02 02:00', '2026-12-02 07:59', '2026-12-02 08:00'],
    'Č6 pátek 23:00' => ['2026-11-27 23:00', '2026-11-29 12:00', '2026-11-30 08:00'],
]);

it('Bára sama mimo dobu zpráv počká na její začátek, v ní odejde po minutě na vrácení', function (string $at, ?string $opens) {
    $message = ($this->alone)($at);
    Outbound::dispatch(Outbound::at($at)->addMinutes(2)->format('Y-m-d H:i'));
    $soon = ($this->status)($message);
    if ($opens !== null) {
        Outbound::dispatch($opens);
    }

    expect($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe($opens)
        ->and($soon)->toBe($opens === null ? OutboundStatus::Sent : OutboundStatus::Queued)
        ->and(($this->status)($message))->toBe(OutboundStatus::Sent);
})->with([
    'úterý 15:00' => ['2026-12-01 15:00', null],
    'úterý 20:00' => ['2026-12-01 20:00', '2026-12-02 08:00'],
    'úterý 21:55' => ['2026-12-01 21:55', '2026-12-02 08:00'],
    'Č8 sobota 10:00' => ['2026-11-28 10:00', '2026-11-30 08:00'],
]);

it('scénáře 21 a 44: po čekání se rozhoduje znovu, zákaz uzavřený mezitím zprávu zastaví, ať čekala Bára sama, nebo odložil řemeslník', function (string $who, string $at, string $bannedAt, string $opens) {
    $message = $who === 'alone' ? ($this->alone)($at) : ($this->approved)($at, later: true);
    Outbound::at($bannedAt);
    ($this->ban)();
    Outbound::dispatch($opens);

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('agreement_forbids');
})->with([
    '21 Bára sama v sobotu, zákaz v neděli' => ['alone', '2026-11-28 10:00', '2026-11-29 12:00', '2026-11-30 08:00'],
    '44 odklad ve 23:00, zákaz do rána' => ['approved', '2026-12-01 23:00', '2026-12-02 06:30', '2026-12-02 08:00'],
]);

/** Okno zpráv po–pá 8–18 a k němu `$more`. @param array<int, mixed> $more */
function sendTimeWeek(array $more): array
{
    return $more + array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME);
}

it('změna doby zpráv po odložení: zpráva odejde podle nové doby, i dřív', function (string $who, string $changedAt, array $week, string $before, string $opens) {
    $message = $who === 'alone' ? ($this->alone)('2026-11-27 21:00') : ($this->approved)('2026-11-27 23:00', later: true);
    Outbound::at($changedAt);
    expect(Outbound::window($this->company, $week)->ok())->toBeTrue();
    Outbound::dispatch($before);
    $early = ($this->status)($message);
    Outbound::dispatch($opens);

    expect($early)->toBe(OutboundStatus::Queued)
        ->and(($this->status)($message))->toBe(OutboundStatus::Sent);
})->with(['odložil řemeslník' => ['approved'], 'Bára sama' => ['alone']])->with([
    'Č16 v sobotu ráno přidá sobotu' => ['2026-11-28 07:00', sendTimeWeek([6 => [['08:00', '18:00']]]), '2026-11-28 07:59', '2026-11-28 08:00'],
    'sobotu přidá až v jejích hodinách' => ['2026-11-28 10:00', sendTimeWeek([6 => [['08:00', '18:00']]]), '2026-11-28 09:59', '2026-11-28 10:00'],
    'pondělí začne později' => ['2026-11-28 07:00', sendTimeWeek([1 => [['10:00', '18:00']]]), '2026-11-30 09:59', '2026-11-30 10:00'],
    'v noci si dobu rozšíří přes zeď' => ['2026-11-27 23:30', sendTimeWeek([6 => [['00:00', '24:00']]]), '2026-11-28 05:59', '2026-11-28 06:00'],
]);

it('řemeslník dobu zpráv po odložení vypne: co odložil on, odejde v čase, který zvolil; co chtěla poslat Bára sama, neodejde', function (string $who, OutboundStatus $end, ?string $reason) {
    $message = $who === 'alone' ? ($this->alone)('2026-12-01 21:00') : ($this->approved)('2026-12-01 23:00', later: true);
    Outbound::at('2026-12-01 23:30');
    expect(Outbound::window($this->company, [])->ok())->toBeTrue();
    Outbound::dispatch('2026-12-02 07:59');
    $early = ($this->status)($message);
    Outbound::dispatch('2026-12-02 08:00');

    expect($early)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($this->company, $message->id))->status->toBe($end)->status_reason->toBe($reason);
})->with(['odložil řemeslník' => ['approved', OutboundStatus::Sent, null], 'Bára sama' => ['alone', OutboundStatus::Withdrawn, 'initiation_closed']]);

// Review #2573 L2: přepočet nesmí omladit zprávu, která už dávno měla odejít.
it('změna doby zpráv zprávě, která už měla odejít, neobnoví stáří: e-mail starší než den se dál zeptá', function (string $changedAt, string $due, OutboundStatus $end) {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-12-01 20:00');
    $message = Outbound::queued($company, Outbound::send($company, Outbound::customer($company, 'email')['room'], new ReminderTemplate, InitiatedBy::Assistant));
    // Dispečer od středy 8:00 stál.
    Outbound::at($changedAt);
    expect(Outbound::window($company, sendTimeWeek([6 => InitiationWindow::DAYTIME]))->ok())->toBeTrue();
    $after = Outbound::message($company, $message->id);
    Outbound::dispatch('2026-12-03 10:00');

    expect(Outbound::zulu($after->held_until))->toBe($due)
        ->and(Outbound::message($company, $message->id)->status)->toBe($end);
})->with([
    'změna, když už měla odejít' => ['2026-12-03 09:50', '2026-12-02 07:00', OutboundStatus::Withdrawn],
    'změna, dokud čekala' => ['2026-12-02 07:00', '2026-12-02 07:00', OutboundStatus::Withdrawn],
]);

it('převzetí po konci doby zpráv: co mělo odejít v ní, počká na další den; job, který přijde dřív, zprávu nepošle', function (string $who) {
    $message = $who === 'alone' ? ($this->alone)('2026-12-01 21:00') : ($this->approved)('2026-12-01 23:00', later: true);
    Outbound::at('2026-12-02 07:30');
    app(Dispatcher::class)->dispatchQueued($this->company->id, $message->id);
    $early = ($this->status)($message);
    // Plánovač celý den stál.
    Outbound::dispatch('2026-12-02 18:30');
    $evening = Outbound::message($this->company, $message->id);
    Outbound::dispatch('2026-12-03 08:00');
    app(Dispatcher::class)->dispatchQueued($this->company->id, $message->id);

    expect($early)->toBe(OutboundStatus::Queued)
        ->and($evening->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($evening->held_until))->toBe('2026-12-03 07:00')
        ->and(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Sent)->attempt->toBe(1);
})->with(['odložil řemeslník' => ['approved'], 'Bára sama' => ['alone']]);

/** Zpráva z karty: na pokyn řemeslníka, s `$consent`, kdo ji pustil. */
function sendTimeInstructed(Company $company, string $room, Consent $consent): RoomMessage
{
    return Outbound::queued($company, Outbound::send($company, $room, Outbound::rendered(ReminderTemplate::NAME)->initiated(), InitiatedBy::Tradesman, consent: $consent));
}

it('kartu místo řemeslníka vyřídila dohoda: zpráva čeká na dobu zpráv jako od Báry samé, od člena odejde hned', function (Consent $consent, string $at, ?string $opens) {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act']);
    Outbound::at($at);
    $message = sendTimeInstructed($this->company, $this->room, $consent);
    Outbound::dispatch(Outbound::at($at)->addMinutes(2)->format('Y-m-d H:i'));
    $soon = ($this->status)($message);

    expect($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe($opens)
        ->and($soon)->toBe($opens === null ? OutboundStatus::Sent : OutboundStatus::Queued);
})->with([
    'dohoda úterý 15:00' => [Consent::Agreement, '2026-12-01 15:00', null],
    'Č10 dohoda úterý 20:00' => [Consent::Agreement, '2026-12-01 20:00', '2026-12-02 08:00'],
    'dohoda úterý 23:00' => [Consent::Agreement, '2026-12-01 23:00', '2026-12-02 08:00'],
    'dohoda sobota 10:00' => [Consent::Agreement, '2026-11-28 10:00', '2026-11-30 08:00'],
    'člen úterý 20:00' => [Consent::Member, '2026-12-01 20:00', null],
    'člen svou výjimkou úterý 23:00' => [Consent::MemberException, '2026-12-01 23:00', null],
]);

it('„hned“ z karty platí jen od člena: Bářina zpráva s ním odejde i v noci, zpráva podle dohody a bez souhlasu čeká vždy', function (InitiatedBy $by, ?Consent $consent, ?string $held) {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act']);
    Outbound::at('2026-12-01 23:00');

    $message = Outbound::queued($this->company, CompanyContext::run($this->company->id, fn (): Result => app(CustomerOutbox::class)->send(Actor::system($this->company->id), $this->room, Outbound::rendered(ReminderTemplate::NAME)->initiated(), $by, $consent, (string) Str::uuid7(), when: SendWhen::Now)));
    Outbound::dispatch('2026-12-01 23:02');

    expect(Outbound::zulu($message->held_until))->toBe($held)
        ->and(($this->status)($message))->toBe($held === null ? OutboundStatus::Sent : OutboundStatus::Queued);
})->with([
    'Bára, člen řekl hned' => [InitiatedBy::Assistant, Consent::Member, null],
    'Bára, člen svou výjimkou' => [InitiatedBy::Assistant, Consent::MemberException, null],
    'Bára podle dohody' => [InitiatedBy::Assistant, Consent::Agreement, '2026-12-02 07:00'],
    'Bára sama' => [InitiatedBy::Assistant, null, '2026-12-02 07:00'],
    'na pokyn, pustila dohoda' => [InitiatedBy::Tradesman, Consent::Agreement, '2026-12-02 07:00'],
]);

it('dohoda pustila zprávu těsně před koncem doby zpráv: převzetí po ní už ji podrží', function () {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act']);
    Outbound::at('2026-12-01 17:59:30');
    $message = sendTimeInstructed($this->company, $this->room, Consent::Agreement);
    Outbound::dispatch('2026-12-01 18:01');
    $after = Outbound::message($this->company, $message->id);

    expect($message->held_until)->toBeNull()
        ->and($after->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($after->held_until))->toBe('2026-12-02 07:00');
});

it('zprávu puštěnou dohodou pošle večer znovu řemeslník sám: teď ji pouští on, takže odejde hned, s odkladem ráno', function (bool $later, ?string $held) {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    Rules::written($company, 'autonomy', 'company', $company->id, ['level' => 'act']);
    $message = sendTimeInstructed($company, Outbound::customer($company, 'email')['room'], Consent::Agreement);
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 1) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
    }
    TestTransport::$send = 'sent';
    app(EventConsumers::class)->run();
    Outbound::at('2026-11-03 19:30');
    $card = Outbound::proposals($company)[0]->id;
    expect(Proposals::answer($company, Proposals::tradesman($company), $card, SendAt::chosen($company, $card, $later))->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    $again = Outbound::message($company, $message->id);
    Outbound::dispatch('2026-11-03 19:32');

    expect($again->attempt)->toBe(2)
        ->and(Outbound::zulu($again->held_until))->toBe($held)
        ->and(Outbound::message($company, $message->id)->status)->toBe($held === null ? OutboundStatus::Sent : OutboundStatus::Queued);
})->with([
    'hned' => [false, null],
    'odklad' => [true, '2026-11-04 07:00'],
]);

it('Č9: připomínka termínu v sobotu 10:00 odejde v sobotu, i když ji pustila dohoda (okno podle obsahu)', function (InitiatedBy $by, ?Consent $consent) {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act']);
    Outbound::at('2026-11-07 10:00');
    $message = Outbound::queued($this->company, Outbound::send($this->company, $this->room, Outbound::appointmentReminder('2026-11-08 12:00')->initiated(), $by, consent: $consent));

    expect($message->held_until)->toBeNull();
})->with(['Bára sama' => [InitiatedBy::Assistant, null], 'karta vyřízená dohodou' => [InitiatedBy::Tradesman, Consent::Agreement]]);

it('Č11: ve svátek ve středu 10:00 Bára sama čeká do čtvrtka, řemeslník pošle hned, nebo odloží na čtvrtek', function (?bool $later, ?string $opens) {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-10-28 10:00');
    $customer = Outbound::customer($company, 'sms');
    if ($later === null) {
        $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    } else {
        FixedTurnOrigins::allow(InitiatedBy::Tradesman);
        $card = Proposals::approval($company, $customer['room'], ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => 'Zítra v 9 jsem u vás.'], 'reply_to_input_id' => null]]);
        expect(Proposals::answer($company, Proposals::tradesman($company), $card, SendAt::chosen($company, $card, $later))->ok())->toBeTrue();
        app(EventConsumers::class)->run();
        [$message] = Outbound::outgoing($company, $customer['room']);
    }

    expect($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe($opens);
})->with(['Bára sama' => [null, '2026-10-29 08:00'], 'řemeslník hned' => [false, null], 'řemeslník odklad' => [true, '2026-10-29 08:00']]);

it('Č15: zákazník napíše ve 2:00, odpověď odejde hned, i kdyby ji schválila dohoda', function (?Consent $consent) {
    Outbound::at('2026-12-02 02:00');
    $input = (string) Rooms::sms($this->company, '+420777123456', 'Kdy přijedete?')->messageId;
    $message = Outbound::queued($this->company, Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Reply, $input, consent: $consent));
    Outbound::dispatch('2026-12-02 02:01');

    expect($message->held_until)->toBeNull()
        ->and(($this->status)($message))->toBe(OutboundStatus::Sent);
})->with(['odpověď tahu' => [null], 'odpověď z karty podle dohody' => [Consent::Agreement]]);

it('čas je čas firmy: odklad přes změnu času i v jiném pásmu míří na 8:00 u firmy', function (string $timezone, string $at, string $opens) {
    $company = Companies::create('Hájek podlahy');
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update(['timezone' => $timezone]);
    Outbound::at($at);
    $customer = Outbound::customer($company, 'sms');
    $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::dispatch($at);

    expect(Outbound::zulu($message->held_until))->toBe($opens)
        ->and(Outbound::zulu(Outbound::message($company, $message->id)->held_until))->toBe($opens);
})->with([
    'na letní čas' => ['Europe/Prague', '2027-03-26 23:00', '2027-03-30 06:00'],
    'na zimní čas' => ['Europe/Prague', '2026-10-24 23:00', '2026-10-26 07:00'],
    'firma v Londýně, 19:30 v Praze' => ['Europe/London', '2026-12-01 19:30', '2026-12-02 08:00'],
]);
