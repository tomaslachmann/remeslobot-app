<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Settings\OutboundSettings;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Výslovně zakázaný víkend a připomínka termínu (#36, zakladatel 3. 11. 2026 k review #186
 * kolo 4: „jestli vyslovne zakazal, tak se ho zeptame jestli to plati i na tyhle veci atd.
 * privilegia davame vpodstate na vse“). Připomínka o víkendu neodejde, Bára se zeptá jednou za
 * firmu a odpověď „i připomínky smí“ se pamatuje. Otázku zakládá konzument, proto bez obalující
 * transakce. 7. a 14. 11. 2026 jsou soboty.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('zakázaný víkend: dvě připomínky neodejdou, vznikne jedna otázka; po „smí“ další připomínka o víkendu odejde a po lhůtě se stáhne bez další otázky', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    $first = Outbound::queued($a, Outbound::send($a, $novak['room'], Outbound::appointmentReminder('2026-11-07 12:00'), InitiatedBy::Assistant));
    $second = Outbound::queued($a, Outbound::send($a, $dvorak['room'], Outbound::appointmentReminder('2026-11-07 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-07 12:00');
    app(EventConsumers::class)->run();
    $questions = Outbound::proposals($a);

    expect(Outbound::message($a, $first->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(Outbound::message($a, $second->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(Outbound::sms())->toBe([])
        ->and($questions)->toHaveCount(1)
        ->and($questions[0])->type->toBe('question')->payload->toEqual(['kind' => 'weekend_reminders']);

    Proposals::answer($a, Proposals::tradesman($a), $questions[0]->id, ['option' => 'allow']);
    app(EventConsumers::class)->run();
    Outbound::at('2026-11-14 10:00');
    $allowed = Outbound::queued($a, Outbound::send($a, $novak['room'], Outbound::appointmentReminder('2026-11-14 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-14 10:01');
    Outbound::at('2026-11-15 02:00');
    $late = Outbound::queued($a, Outbound::send($a, $dvorak['room'], Outbound::appointmentReminder('2026-11-15 05:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-15 05:00');
    app(EventConsumers::class)->run();

    expect(CompanyContext::run($a->id, fn () => OutboundSettings::query()->first()?->weekend_reminders))->toBeTrue()
        ->and($allowed->held_until)->toBeNull()
        ->and(Outbound::message($a, $allowed->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $late->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and(Outbound::proposals($a))->toHaveCount(1);
});
