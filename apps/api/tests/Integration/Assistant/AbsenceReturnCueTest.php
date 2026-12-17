<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\AbsenceReturn\AbsenceReturnCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Calendar\Actions\CancelCalendarEntry;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Nepřítomnost jako podnět a den návratu jako časovaný podnět (#1610, story #80). „Teď“ je pondělí 9. 11. 2026 10:00.
 * Kód jen budí; co řemeslníkovi poslat hned a co počká do shrnutí, rozhoduje Bára nad složkou (hlídá to eval `dossier`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nepřítomnost 11.–15. 11. (návrat 16. 11.) | podnět `event` nad firmou hned a podnět `timer` 16. 11. v 7:00 pásma firmy |
 * | druhé zpracování téže události | jeden podnět návratu |
 * | zrušená nepřítomnost | podnět `event` nad firmou; zrušené obsazení žádný |
 * | 16. 11. v 7:00 řemeslník se opravdu vrací | podnět probudí myšlení nad firmou |
 * | nepřítomnost ukončená před návratem | podnět zahozen (`absence_not_ending`), žádný tah, žádné shrnutí navíc |
 * | navazující nepřítomnost 16.–19. 11. | podnět prvního návratu zahozen, skutečný návrat je 19. 11. |
 * | prodloužení (zrušení a nový zápis) | podnět nového návratu; starý zahozen |
 * | druhá firma | podnět jen ve své firmě |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    // Konzument čte od okamžiku, kdy se poprvé spustí (`StartFrom::Now`).
    app(EventConsumers::class)->run();

    $this->tradesman = fn (Appointments $scene) => Actor::tradesman($scene->company->id, $scene->workerId);
    $this->record = function (string $first, string $return, ?Appointments $scene = null): string {
        $scene ??= $this->scene;
        $result = CompanyActions::run($scene->company, new RecordAbsence($scene->workerId, LocalDate::fromString($first), LocalDate::fromString($return)), actor: ($this->tradesman)($scene));
        expect($result->ok())->toBeTrue();

        return (string) $result->data['absence_id'];
    };
    $this->cancel = fn (string $id) => CompanyActions::run($this->scene->company, new CancelCalendarEntry($this->scene->workerId, $id), actor: ($this->tradesman)($this->scene));
    // Podněty firmy ve tvaru [druh, zdroj nebo `event`, čas, den firmy, stav, důvod zahození] (u `event` čas a den bez hodnoty: je to čas události); konzumenti běží dvakrát.
    $this->cues = function (?Appointments $scene = null): array {
        $scene ??= $this->scene;
        app(EventConsumers::class)->run();
        app(EventConsumers::class)->run();

        return CompanyContext::run($scene->company->id, fn () => AssistantCue::query()->where('subject_type', 'company')->orderBy('kind')->orderBy('created_at')->get()
            ->map(fn (AssistantCue $cue) => [$cue->kind, $cue->kind === CueKind::Event ? 'event' : $cue->source_ref, $cue->kind === CueKind::Event ? null : $cue->due_at->toIso8601ZuluString(), $cue->kind === CueKind::Event ? null : $cue->local_date, $cue->status, $cue->drop_reason])->all());
    };
    $this->wake = function (string $at): void {
        test()->travelTo(Appointments::at($at));
        test()->artisan('assistant:cues')->assertSuccessful();
    };
    // Podnět návratu probudil myšlení (probuzení zařazené do fronty), nebo ne; podnět `event` ze zápisu čeká zvlášť.
    $this->woken = fn (string $absence): bool => (($this->timer)($absence)?->wake_requested_at) !== null;
    $this->timer = fn (string $absence): ?AssistantCue => CompanyContext::run($this->scene->company->id, fn () => AssistantCue::query()->where('source_ref', AbsenceReturnCues::sourceRef($absence))->first());
});

it('nepřítomnost založí podnět nad firmou hned a podnět návratu na ráno dne návratu', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-16');

    expect(($this->cues)())->toBe([
        [CueKind::Event, 'event', null, null, CueStatus::Pending, null],
        [CueKind::Timer, AbsenceReturnCues::sourceRef($absence), '2026-11-16T06:00:00Z', '2026-11-16', CueStatus::Pending, null],
    ]);
});

it('druhé zpracování téže události podnět návratu nezdvojí', function () {
    ($this->record)('2026-11-11', '2026-11-16');
    expect(($this->cues)())->toHaveCount(2);

    CompanyContext::run($this->scene->company->id, function () {
        $eventId = (string) DB::table('domain_events')->where('type', 'calendar.absence_recorded')->value('id');
        app(AbsenceReturnCues::class)->handle(app(EventLog::class)->findById($eventId));
    });

    expect(($this->cues)())->toHaveCount(2);
});

it('zrušená nepřítomnost je podnět nad firmou, zrušené obsazení ne', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-16');
    $busy = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $busy, 'source' => 'said', 'during' => '[2026-11-13 09:00+01,2026-11-13 10:30+01)']);
    expect(($this->cues)())->toHaveCount(2);

    expect(($this->cancel)($busy)->ok())->toBeTrue()
        ->and(($this->cues)())->toHaveCount(2);

    expect(($this->cancel)($absence)->ok())->toBeTrue()
        ->and(($this->cues)())->toHaveCount(3);
});

it('v den návratu v 7:00 podnět probudí myšlení nad firmou', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-16');
    ($this->cues)();
    Queue::fake([RunAssistantTurn::class]);

    ($this->wake)('2026-11-16 06:59');
    expect(($this->woken)($absence))->toBeFalse();

    ($this->wake)('2026-11-16 07:00');
    expect(($this->woken)($absence))->toBeTrue();
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $turn) => $turn->mode === AssistantMode::Watcher && $turn->subjectType === 'company' && $turn->subjectId === $this->scene->company->id);
});

it('nepřítomnost ukončená před návratem nedá žádné shrnutí navíc', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-16');
    ($this->cues)();
    expect(($this->cancel)($absence)->ok())->toBeTrue();
    Queue::fake([RunAssistantTurn::class]);

    ($this->wake)('2026-11-16 07:00');

    $timer = ($this->timer)($absence);
    expect([$timer?->status, $timer?->drop_reason, ($this->woken)($absence)])->toBe([CueStatus::Dropped, CueDropReason::AbsenceNotEnding, false]);
});

it('navazující nepřítomnost: podnět prvního návratu zahodí, skutečný návrat je až její konec', function () {
    $first = ($this->record)('2026-11-11', '2026-11-16');
    $second = ($this->record)('2026-11-16', '2026-11-19');
    ($this->cues)();
    Queue::fake([RunAssistantTurn::class]);

    ($this->wake)('2026-11-16 07:00');
    expect(($this->timer)($first)?->drop_reason)->toBe(CueDropReason::AbsenceNotEnding)
        ->and(($this->woken)($first))->toBeFalse();

    ($this->wake)('2026-11-19 07:00');
    expect(($this->timer)($second)?->status)->not->toBe(CueStatus::Dropped)
        ->and(($this->woken)($second))->toBeTrue();
});

it('prodloužení je zrušení a nový zápis: podnět nového návratu, starý zahozen', function () {
    $old = ($this->record)('2026-11-11', '2026-11-16');
    expect(($this->cancel)($old)->ok())->toBeTrue();
    $new = ($this->record)('2026-11-11', '2026-11-18');
    ($this->cues)();
    Queue::fake([RunAssistantTurn::class]);

    ($this->wake)('2026-11-16 07:00');
    expect(($this->timer)($old)?->drop_reason)->toBe(CueDropReason::AbsenceNotEnding)
        ->and(($this->woken)($old))->toBeFalse()
        ->and(($this->timer)($new)?->due_at->toIso8601ZuluString())->toBe('2026-11-18T06:00:00Z');
});

it('podnět návratu vznikne jen ve firmě, která nepřítomnost zapsala', function () {
    $other = Appointments::scene(phone: '602999888');
    app(EventConsumers::class)->run();
    ($this->record)('2026-11-11', '2026-11-16');

    expect(($this->cues)($other))->toBe([])
        ->and(($this->cues)())->toHaveCount(2);
});

it('dvě nepřítomnosti téhož člena se stejným návratem dají jeden podnět návratu', function () {
    $first = ($this->record)('2026-11-11', '2026-11-16');
    $second = ($this->record)('2026-11-12', '2026-11-16');
    ($this->cues)();

    ($this->wake)('2026-11-16 07:00');

    $dropped = [($this->timer)($first), ($this->timer)($second)];
    expect(count(array_filter($dropped, fn (?AssistantCue $cue) => $cue?->status === CueStatus::Dropped)))->toBe(1)
        ->and(count(array_filter([$first, $second], fn (string $id) => ($this->woken)($id))))->toBe(1);
});

it('návrat o víkendu podnět založí i probudí, ranní porada neběží', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-14');
    ($this->cues)();

    ($this->wake)('2026-11-14 07:00');

    expect(($this->timer)($absence)?->due_at->toIso8601ZuluString())->toBe('2026-11-14T06:00:00Z')
        ->and(($this->woken)($absence))->toBeTrue();
});

it('čas podnětu návratu je čas ranní porady z dohody briefing_time', function () {
    expect(Rules::agree($this->scene->company, 'briefing_time', 'company', $this->scene->company->id, 'Poradu máme ráno v 6:00 a večer v 17:00.', ['morning' => '06:00', 'evening' => '17:00'])->ok())->toBeTrue();
    $absence = ($this->record)('2026-11-11', '2026-11-16');

    expect(($this->cues)()[1][2])->toBe('2026-11-16T05:00:00Z')
        ->and(($this->timer)($absence)?->local_date)->toBe('2026-11-16');
});

it('podnět návratu a ranní porada téhož dne jdou do jednoho tahu nad firmou', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-16');
    ($this->cues)();
    Queue::fake([RunAssistantTurn::class]);

    ($this->wake)('2026-11-16 07:00');

    expect(($this->woken)($absence))->toBeTrue();
    Queue::assertPushed(RunAssistantTurn::class, 1);
});
