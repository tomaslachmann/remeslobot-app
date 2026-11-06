<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Settings\OutboundSettings;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Výslovně zakázaný víkend a připomínka termínu (#36, zakladatel 3. 11. 2026 k review #186:
 * „jestli vyslovne zakazal, tak se ho zeptame jestli to plati i na tyhle veci atd. privilegia
 * davame vpodstate na vse“ a „Hned při zdržení (Doporučeno)“). Připomínka o víkendu neodejde,
 * Bára se zeptá hned při zdržení a jednou za firmu; odpověď se pamatuje. Po „smí“ odejde ještě
 * zdržená připomínka, po „ponechat“ ne. Otázku zakládá konzument, proto bez obalující transakce.
 * 7. a 14. 11. 2026 jsou soboty.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Firma s oknem Po–Pá 8–18 a výslovně zakázaným víkendem. */
function companyWithForbiddenWeekend(): Company
{
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);

    return $a;
}

/** Připomínka termínu zákazníkovi `$customer` s lhůtou `$validUntil`, zařazená teď. */
function weekendReminder(Company $company, array $customer, string $validUntil): string
{
    return Outbound::queued($company, Outbound::send($company, $customer['room'], Outbound::appointmentReminder($validUntil), InitiatedBy::Assistant))->id;
}

/** Zaseknutý konzument otázek firmy (B-1 z review #186, kolo 5: konflikt klíče druhé otázky). */
function blockedQuestions(Company $company): int
{
    return DB::connection(Connections::OWNER)->table('event_consumer_blocks')->where('company_id', $company->id)->where('consumer', 'rooms.outbound_questions')->count();
}

it('zakázaný víkend ve dvou místnostech: hned při zdržení jedna otázka a žádná blokace; po „smí“ odejdou obě připomínky ještě ve lhůtě i další o víkendu', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    $first = weekendReminder($a, $novak, '2026-11-07 12:00');
    $second = weekendReminder($a, $dvorak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();
    $questions = Outbound::proposals($a);

    expect($questions)->toHaveCount(1)
        ->and($questions[0])->type->toBe('question')->payload->toEqual(['kind' => 'weekend_reminders'])
        ->and(blockedQuestions($a))->toBe(0)
        ->and(Outbound::sms())->toBe([]);

    Proposals::answer($a, Proposals::tradesman($a), $questions[0]->id, ['option' => 'allow']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-07 10:30');
    Outbound::at('2026-11-14 10:00');
    $next = Outbound::queued($a, Outbound::send($a, $novak['room'], Outbound::appointmentReminder('2026-11-14 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-14 10:01');

    expect(CompanyContext::run($a->id, fn () => OutboundSettings::query()->first()?->weekend_reminders))->toBeTrue()
        ->and(Outbound::message($a, $first)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $second)->status)->toBe(OutboundStatus::Sent)
        ->and($next->held_until)->toBeNull()
        ->and(Outbound::message($a, $next->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(blockedQuestions($a))->toBe(0);
});

it('řemeslník odpoví „ponechat“: zdržená připomínka neodejde, ve lhůtě se stáhne a další zakázaný víkend se už neptá', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $first = weekendReminder($a, $novak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();

    Proposals::answer($a, Proposals::tradesman($a), Outbound::proposals($a)[0]->id, ['option' => 'keep']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-07 10:30');
    $waiting = Outbound::message($a, $first)->status;
    Outbound::dispatch('2026-11-07 12:00');
    Outbound::at('2026-11-14 10:00');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    weekendReminder($a, $dvorak, '2026-11-14 12:00');
    Outbound::dispatch('2026-11-14 12:00');
    app(EventConsumers::class)->run();

    expect(CompanyContext::run($a->id, fn () => OutboundSettings::query()->first()?->weekend_reminders))->toBeFalse()
        ->and($waiting)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $first))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and(Outbound::sms())->toBe([])
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(blockedQuestions($a))->toBe(0);
});

it('řemeslník odpoví „ponechat“ a další připomínka se zdrží dřív, než se odpověď provede: otázka zůstane jedna', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    weekendReminder($a, $novak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();

    Proposals::answer($a, Proposals::tradesman($a), Outbound::proposals($a)[0]->id, ['option' => 'keep']);
    weekendReminder($a, $dvorak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();

    expect(CompanyContext::run($a->id, fn () => OutboundSettings::query()->first()?->weekend_reminders))->toBeFalse()
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(blockedQuestions($a))->toBe(0);
});
