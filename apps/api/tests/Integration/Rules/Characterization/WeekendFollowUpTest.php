<?php

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénáře 20 a 21 přílohy ADR 0051): připomenutí nabídky v sobotu
 * 28. 11. 2026 ve firmě, která má víkend v okně zpráv výslovně zakázaný. Všední noc drží `QuoteFollowUpTest`
 * a `QuoteFollowUpCardTest`, zakázaný víkend u připomínky termínu `MessageWindowTest` a `WeekendRemindersTest`.
 *
 * | Situace | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * Cíl je model „Tlačítko říká čas“ (ADR 0051, Čas odeslání zprávy zákazníkovi; #2549 pravidlo času, #2550 tlačítka,
 * #2551 čekající zpráva nezmizí beze slova).
 *
 * | Situace | Dnes | Cíl | Tiket |
 * |---|---|---|---|
 * | Bára jedná sama (dohoda „dej vědět“) | zpráva čeká na pondělí 8:00 | stejně, počítá `SendTime` (DRŽÍ) | #2549 |
 * | věta oznámení o čekající zprávě | „Sama jsem připravila …; odejde, jakmile to dovolí nastavení „Kdy zákazníkům píšu sama“, …“ | věta řekne den a hodinu („Odejde v pondělí v 8:00“) | #2551 |
 * | totéž a v neděli přibude zákaz (scénář 21) | v pondělí se stáhne (`agreement_forbids`); kód řemeslníkovi nic neřekne (žádná karta, záznam v rozhovoru ani push), jen Bára dostane podnět k zamyšlení nad místností | nové rozhodnutí před odesláním zůstává (#2549); Bára řekne, že zpráva neodešla a proč | #2551 (zavírá #2547) |
 * | „zeptej se“, řemeslník schválí v sobotu (scénář 20) | odejde hned v sobotu (zakladatel 23. 12. 2026) | stejně: výslovné „Poslat hned“ (DRŽÍ); vedle přibude volba „Poslat v pondělí v 8:00“ | #2549, #2550 |
 * | „zeptej se“, schválí v sobotu večer „Ráno v …“ | čeká na pondělí 8:00, ne na neděli ráno, a volba to neřekne | čekání na začátek doby zpráv zůstává (#2549); tlačítko řekne den a hodinu | #2550 (zavírá #2546) |
 * | totéž a v neděli přibude zákaz | v pondělí se stáhne | stažení stejně (DRŽÍ, #2549); Bára řekne proč (#2551) | #2549, #2551 |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
    expect(Outbound::window($this->company, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []])->ok())->toBeTrue();
    $this->quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-28 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

// DRŽÍ i po #2549: když Bára jedná sama, zpráva čeká na začátek doby zpráv (ADR 0051, invariant 9).
it('sobota a Bára připomíná sama: zpráva čeká na pondělní okno a v pondělí odejde', function () {
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-28 10:05');
    $saturday = Outbound::message($this->company, $queued->id)->status;
    Outbound::dispatch('2026-11-30 08:05');

    expect(Outbound::zulu($queued->held_until))->toBe('2026-11-30 07:00')
        ->and($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe(['notice'])
        ->and($saturday)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->group('agreements-kept');

// DNES, změní #2551: věta o čekající zprávě dnes neříká, kdy odejde.
it('sobota a Bára připomíná sama: oznámení o čekající zprávě neříká den ani hodinu, jen „jakmile to dovolí nastavení „Kdy zákazníkům píšu sama““', function () {
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);

    expect(QuoteFollowUps::cards($this->company))->toBe([['notice', 'Sama jsem připravila připomenutí nabídky – Jan Novák; odejde, jakmile to dovolí nastavení „Kdy zákazníkům píšu sama“, pokud se do té doby nic nezmění: „'.QuoteFollowUps::TEXT.'“']]);
})->group('agreements-today');

/** Jediný člen firmy scény. */
function weekendTradesman(Company $company): string
{
    return CompanyContext::run($company->id, fn () => Membership::activeUserIds())[0];
}

/** Co řemeslník firmy `$company` dostal: karty a záznamy v rozhovoru. @return array{list<array{string, mixed}>, list<string>} */
function weekendTold(Company $company): array
{
    Turns::drainEvents();

    return [QuoteFollowUps::cards($company), UserContext::run(weekendTradesman($company), fn () => CompanyContext::run($company->id, fn () => ConversationEntry::query()->orderBy('seq')->pluck('kind')->all()))];
}

// DNES, změní #2551 (zavírá #2547): stažení zákazem řemeslníkovi kód nic neřekne (scénář 21: Bára řekne proč).
// Nové rozhodnutí před odesláním zůstává (#2549).
it('scénář 21: sobotní připomenutí čeká na pondělí a v neděli přibude zákaz: v pondělí se stáhne, řemeslník nedostane nic a Bára jen podnět', function (string $topic) {
    Queue::fake();
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::at('2026-11-29 12:00');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => $topic]));
    $phone = TradesmanPhone::of($this->company->id, weekendTradesman($this->company));
    $before = weekendTold($this->company);
    $cues = fn (): int => CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $this->room)->count());
    $cuesBefore = $cues();
    Outbound::dispatch('2026-11-30 08:05');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('agreement_forbids')
        ->and(weekendTold($this->company))->toBe($before)
        ->and($phone->buzzed())->toBe([])
        ->and($cues())->toBe($cuesBefore + 1);
})->with(['o připomínání nabídek' => ['quote_follow_ups'], 'o penězích' => ['money']])->group('agreements-today');

// DRŽÍ i po #2549: zakladatel 23. 12. 2026 „Odejde hned jako z rozhovoru“ (scénář 20; ADR 0051, invariant 9).
// Vedlejší volbu „Poslat v pondělí v 8:00“ přinese #2550.
it('sobota a „zeptej se“: karta čeká, a když ji řemeslník v sobotu schválí, zpráva odejde hned, na pondělí nečeká', function () {
    QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    $before = QuoteFollowUps::sent($this->company, $this->room);
    QuoteFollowUps::approve($this->company);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-28 10:05');

    expect($before)->toBe([])
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe(['approval'])
        ->and([$queued->held_until, $queued->initiated_by, $queued->held_as_assistant])->toBe([null, InitiatedBy::Tradesman, true])
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->group('agreements-kept');

// DNES, změní #2550 (zavírá #2546): sobotní „Ráno v …“ počká až na pondělí a volba to neřekne. Že odložené odeslání
// čeká na začátek doby zpráv a před odesláním se rozhodne znovu, DRŽÍ (#2549).
it('sobota večer schválené „Ráno v …“: čeká na pondělní okno, ne na nedělní ráno; nedělní zákaz ho v pondělí stáhne', function (bool $banned, OutboundStatus $monday) {
    QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    Outbound::at('2026-11-28 23:00');
    QuoteFollowUps::approve($this->company, later: true);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-29 09:00');
    $sunday = Outbound::message($this->company, $queued->id)->status;
    if ($banned) {
        Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'quote_follow_ups']));
    }
    Outbound::dispatch('2026-11-30 08:05');

    expect(Outbound::zulu($queued->held_until))->toBe('2026-11-30 07:00')
        ->and($sunday)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe($monday);
})->with(['bez zákazu' => [false, OutboundStatus::Sent], 'v neděli zákaz' => [true, OutboundStatus::Withdrawn]])->group('agreements-today');
