<?php

use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénáře 20 a 21 přílohy ADR 0051): připomenutí nabídky v sobotu
 * 28. 11. 2026 ve firmě, která má víkend v okně zpráv výslovně zakázaný. Všední noc drží `QuoteFollowUpTest`
 * a `QuoteFollowUpCardTest`, zakázaný víkend u připomínky termínu `MessageWindowTest` a `WeekendRemindersTest`.
 *
 * | Situace | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * | Bára jedná sama (dohoda „dej vědět“) | zpráva čeká na pondělí 8:00, oznámení „připravila“ | stejně | 2 (#2537) |
 * | totéž a v neděli přibude zákaz | v pondělí se stáhne (`agreement_forbids`), řemeslník nic nového nedostane | stažení stejně; důvod má říct karta (scénář 21) | 2 (#2537) |
 * | „zeptej se“, řemeslník schválí v sobotu | odejde hned v sobotu (zakladatel 23. 12. 2026) | stejně; scénář 20 se podle rozhodnutí 23. 12. upravuje | 2 (#2537) |
 * | „zeptej se“, schválí v sobotu večer „Ráno v …“ | čeká na pondělí 8:00, ne na neděli ráno | odložené odeslání se před odesláním vyhodnotí znovu | 2 (#2537) |
 * | totéž a v neděli přibude zákaz | v pondělí se stáhne | stejně (scénář 21) | 2 (#2537) |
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

// DNES, změní etapa 2 (#2537): okno i zákaz se dnes čtou ve frontě odchozích zpráv, ne v `Authorization`.
it('sobota a Bára připomíná sama: zpráva čeká na pondělní okno a řemeslník dostane oznámení, že je připravená', function () {
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-28 10:05');
    $saturday = Outbound::message($this->company, $queued->id)->status;
    Outbound::dispatch('2026-11-30 08:05');

    expect(Outbound::zulu($queued->held_until))->toBe('2026-11-30 07:00')
        ->and($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and(QuoteFollowUps::cards($this->company))->toBe([['notice', 'Sama jsem připravila připomenutí nabídky – Jan Novák; odejde, jakmile to dovolí okno zpráv, pokud se do té doby nic nezmění: „'.QuoteFollowUps::TEXT.'“']])
        ->and($saturday)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->group('agreements-today');

// DNES, změní etapa 2 (#2537): stažení zákazem řemeslníkovi dnes nic neřekne (scénář 21: karta řekne proč).
it('sobotní připomenutí čeká na pondělí a v neděli přibude zákaz: v pondělí se stáhne a řemeslník nic nového nedostane', function (string $topic) {
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    $before = QuoteFollowUps::cards($this->company);
    Outbound::at('2026-11-29 12:00');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => $topic]));
    Outbound::dispatch('2026-11-30 08:05');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('agreement_forbids')
        ->and(QuoteFollowUps::cards($this->company))->toBe($before);
})->with(['o připomínání nabídek' => ['quote_follow_ups'], 'o penězích' => ['money']])->group('agreements-today');

// DNES (zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru“); scénář 20 přílohy ADR 0051 se podle toho upravuje, etapa 2 (#2537).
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
})->group('agreements-today');

// DNES, změní etapa 2 (#2537): odložené odeslání („Ráno v …“) čeká na okno zpráv a při převzetí se rozhodne znovu.
it('sobota večer schválené „Ráno v …“: čeká na pondělní okno, ne na nedělní ráno; nedělní zákaz ho v pondělí stáhne', function (bool $banned, OutboundStatus $monday) {
    QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    Outbound::at('2026-11-28 23:00');
    QuoteFollowUps::approve($this->company, morning: true);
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
