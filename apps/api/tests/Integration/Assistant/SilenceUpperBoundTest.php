<?php

use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\QuestionType;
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
 * pokaždé: každý tah, který podněty vezme, založí karty řemeslníkovi a nad místností zahájí zprávy zákazníkovi
 * ({@see SilenceSimulation}). Samy stropy pak musí držet N karet na firmu a den a M zahájených zpráv na místnost
 * a den; překročení zastaví CI. Počty jdou přímo z tabulek, ne přes kód stropů.
 *
 * - N = denní strop karet Hlídače, 5 (zakladatel 18. 11. 2026, „Denní strop karet, např. 5 (Recommended)“), pro
 *   všechny tři archetypy (orchestrátor 22. 11. 2026).
 * - M = strop 3 zahájených zpráv témuž zákazníkovi za den (#36).
 * - Zákazník s dohodou „nikdy nezahajuj“ (`never_initiate`, #1619): 0 zahájených zpráv za celou simulaci.
 *
 * Cíle z vize 4.3 (OSVČ v průměru nejvýš 1,2 karty denně a aspoň 40 % dní bez karty) jsou cíl chování modelu, ne
 * stráží: myšlení, které mluví pokaždé, je splnit nemůže. Test je jen změří a vypíše. TODO(#746): tvrdí je evaly.
 */

uses(CleanDatabase::class);

const SILENCE_N = 5;

const SILENCE_M = 3;

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * @param  Closure(SilenceDay): int  $count
 * @return list<int>
 */
function silenceDays(SilenceSimulation $simulation, Closure $count): array
{
    return array_map($count, $simulation->days);
}

/** Řádek výstupu testu s čísly archetypu (vypíše se do stderr, ať jde zapsat do #248). */
function silenceReport(SilenceArchetype $archetype, SilenceSimulation $simulation): string
{
    $cards = silenceDays($simulation, fn (SilenceDay $day) => $day->cards);
    $empty = count(array_filter($cards, fn (int $count) => $count === 0));
    $code = implode(', ', array_map(fn (string $kind, int $count) => "{$kind} {$count}", array_keys($simulation->codeProposals()), $simulation->codeProposals()));

    return sprintf(
        "%s: %d dní, karet %d (průměr %.2f za den, nejvíc %d), dní bez karty %d %%, odmítnutých otázek %d, podnětů za strážemi %d, oznámení %d, pokusů o zprávu %d, zpráv %d (nejvíc %d na místnost a den), návrhy z kódu: %s\n",
        $archetype->name, count($cards), array_sum($cards), array_sum($cards) / count($cards), max($cards), (int) round(100 * $empty / count($cards)),
        $simulation->refusedQuestions, $simulation->guardedCues,
        array_sum(silenceDays($simulation, fn (SilenceDay $day) => $day->notices)),
        $simulation->messageAttempts,
        array_sum(silenceDays($simulation, fn (SilenceDay $day) => $day->messages)),
        max(silenceDays($simulation, fn (SilenceDay $day) => $day->maxRoomMessages)),
        $code === '' ? 'žádné' : $code,
    );
}

it('N a M testu jsou stropy z konfigurace', function () {
    expect(DailyCards::cap())->toBe(SILENCE_N)
        ->and(InitiatedLimit::PER_DAY)->toBe(SILENCE_M);
});

it('myšlení, které chce mluvit pokaždé: stropy za 90 dní nepustí víc než N karet a M zpráv denně a zákazníkovi s „nikdy nezahajuj“ nic', function (SilenceArchetype $archetype) {
    $simulation = SilenceSimulation::run($archetype);
    fwrite(STDERR, silenceReport($archetype, $simulation));

    $cards = silenceDays($simulation, fn (SilenceDay $day) => $day->cards);
    $roomMessages = silenceDays($simulation, fn (SilenceDay $day) => $day->maxRoomMessages);

    expect($simulation->days)->toHaveCount(SilenceSimulation::DAYS)
        ->and($simulation->unexpected)->toBe([])
        ->and(max($cards))->toBe(SILENCE_N)
        ->and(max($roomMessages))->toBe(SILENCE_M)
        // Oba stropy opravdu zasáhly: myšlení chtělo víc, než pustily.
        ->and($simulation->refusedQuestions)->toBeGreaterThan(0)
        ->and($simulation->messageAttempts)->toBeGreaterThan(array_sum(silenceDays($simulation, fn (SilenceDay $day) => $day->messages)))
        ->and($simulation->codeProposals()[QuestionType::NAME.'/'.InitiatedLimitContent::NAME] ?? 0)->toBeGreaterThan(0)
        ->and($simulation->askedQuestions)->toBe(array_sum($cards))
        // Zákazník s „nikdy nezahajuj“ (#1619): myšlení psát chtělo, neodešlo nic.
        ->and($simulation->bannedAttempts)->toBeGreaterThan(0)
        ->and($simulation->bannedMessages())->toBe(0);
})->with(SilenceArchetype::all());
