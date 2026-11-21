<?php

use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\Silence\SilenceArchetype;
use Tests\Support\Assistant\Silence\SilenceDay;
use Tests\Support\Assistant\Silence\SilenceSimulation;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;

/*
 * Test ticha: deterministický horní odhad ze stráží (#248, ADR 0044, vize 4.3 a 13), šev 2. Myšlení chce mluvit
 * pokaždé: každý tah, který podněty vezme, založí kartu řemeslníkovi a nad místností zahájí zprávu zákazníkovi
 * ({@see SilenceSimulation}). Samy stráže pak musí držet N karet na firmu a den a M zahájených zpráv na místnost
 * a den; překročení zastaví CI.
 *
 * - N = denní strop karet Hlídače, 5 (zakladatel 18. 11. 2026, „Denní strop karet, např. 5 (Recommended)“), pro
 *   všechny tři archetypy (orchestrátor 22. 11. 2026).
 * - M = strop 3 zahájených zpráv témuž zákazníkovi za den (#36).
 *
 * Cíle z vize 4.3 (OSVČ v průměru nejvýš 1,2 karty denně a aspoň 40 % dní bez karty) jsou cíl chování modelu, ne
 * stráží: myšlení, které mluví pokaždé, je splnit nemůže. Test je jen změří a vypíše. TODO(#746): tvrdí je evaly.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Řádek výstupu testu s čísly archetypu (vypíše se do stderr, ať jde zapsat do #248). */
function silenceReport(SilenceArchetype $archetype, SilenceSimulation $simulation): string
{
    $cards = array_map(fn (SilenceDay $day) => $day->cards, $simulation->days);
    $empty = count(array_filter($cards, fn (int $count) => $count === 0));

    return sprintf(
        "%s: %d dní, karet %d (průměr %.2f za den, nejvíc %d), dní bez karty %d %%, odmítnutých otázek %d, sloučených podnětů %d, oznámení %d, „Poslat i tak“ %d, zpráv %d (nejvíc %d na místnost a den)\n",
        $archetype->name, count($cards), array_sum($cards), array_sum($cards) / count($cards), max($cards), (int) round(100 * $empty / count($cards)),
        $simulation->refusedQuestions, $simulation->mergedCues,
        array_sum(array_map(fn (SilenceDay $day) => $day->notices, $simulation->days)),
        array_sum(array_map(fn (SilenceDay $day) => $day->limitQuestions, $simulation->days)),
        array_sum(array_map(fn (SilenceDay $day) => $day->messages, $simulation->days)),
        max(array_map(fn (SilenceDay $day) => $day->maxRoomMessages, $simulation->days)),
    );
}

it('myšlení, které chce mluvit pokaždé: stráže za 90 dní nepustí víc než N karet a M zpráv denně', function (SilenceArchetype $archetype) {
    $simulation = SilenceSimulation::run($archetype);
    fwrite(STDERR, silenceReport($archetype, $simulation));

    $over = array_values(array_filter($simulation->days, fn (SilenceDay $day) => $day->cards > DailyCards::cap() || $day->maxRoomMessages > InitiatedLimit::PER_DAY));

    expect($simulation->days)->toHaveCount(SilenceSimulation::DAYS)
        ->and(array_sum(array_map(fn (SilenceDay $day) => $day->cards, $simulation->days)))->toBeGreaterThan(0)
        ->and(array_sum(array_map(fn (SilenceDay $day) => $day->messages, $simulation->days)))->toBeGreaterThan(0)
        ->and($over)->toBe([]);
})->with(SilenceArchetype::all());
