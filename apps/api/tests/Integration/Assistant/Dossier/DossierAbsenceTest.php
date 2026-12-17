<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Calendar\Actions\CancelCalendarEntry;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Events\CueSubject;
use App\Support\Time\LocalDate;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Složka nese aktivní nepřítomnost řemeslníka jako fakt (#1610): `tradesman_absence` s prvním dnem, dnem návratu
 * a `returns_today` v den návratu. Důvod se nikde neukládá. „Teď“ je pondělí 9. 11. 2026, nepřítomnost 11.–15. 11. (návrat 16. 11.).
 *
 * | Situace | `tradesman_absence` ve složce |
 * |---|---|
 * | před prvním dnem (10. 11.) | není |
 * | uprostřed (12. 11.) | první den 11. 11., návrat 16. 11., `returns_today: false` |
 * | v den návratu (16. 11.) | táž nepřítomnost s `returns_today: true` |
 * | den po návratu (17. 11.) | není |
 * | navazující nepřítomnost 16.–18. 11. | 12. 11. návrat 19. 11. (konec řetězu); 16. 11. první den 16. 11., `returns_today: false` |
 * | ukončená nepřítomnost | není, ani v den návratu |
 * | složka člověka, zakázky i firmy | všude stejně |
 * | druhá firma | cizí nepřítomnost ve složce není |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->record = function (string $first, string $return, ?Appointments $scene = null): string {
        $scene ??= $this->scene;
        $result = CompanyActions::run($scene->company, new RecordAbsence($scene->workerId, LocalDate::fromString($first), LocalDate::fromString($return)), actor: Actor::tradesman($scene->company->id, $scene->workerId));
        expect($result->ok())->toBeTrue();

        return (string) $result->data['absence_id'];
    };
    $this->absence = fn (string $at, ?Appointments $scene = null, string $type = CueSubject::COMPANY): mixed => Dossiers::of(($scene ??= $this->scene)->company, $type, match ($type) {
        CueSubject::COMPANY => $scene->company->id,
        CueSubject::JOB => $scene->jobId,
        default => Dossiers::room($scene->company, $scene->customerId),
    }, Appointments::at($at))['open_items']['tradesman_absence'] ?? null;
});

it('před prvním dnem a po návratu složka nepřítomnost nenese', function () {
    ($this->record)('2026-11-11', '2026-11-16');

    expect(($this->absence)('2026-11-10 10:00'))->toBeNull()
        ->and(($this->absence)('2026-11-17 07:00'))->toBeNull();
});

it('během nepřítomnosti nese první den a den návratu, v den návratu s returns_today', function () {
    ($this->record)('2026-11-11', '2026-11-16');

    expect(($this->absence)('2026-11-12 10:00'))->toBe([['first_day' => '2026-11-11', 'return_date' => '2026-11-16', 'returns_today' => false]])
        ->and(($this->absence)('2026-11-16 07:00'))->toBe([['first_day' => '2026-11-11', 'return_date' => '2026-11-16', 'returns_today' => true]]);
});

it('navazující nepřítomnost: den návratu je konec řetězu, v den prvního návratu není návrat', function () {
    ($this->record)('2026-11-11', '2026-11-16');
    ($this->record)('2026-11-16', '2026-11-19');

    expect(($this->absence)('2026-11-12 10:00'))->toBe([['first_day' => '2026-11-11', 'return_date' => '2026-11-19', 'returns_today' => false]])
        ->and(($this->absence)('2026-11-16 07:00'))->toBe([['first_day' => '2026-11-16', 'return_date' => '2026-11-19', 'returns_today' => false]])
        ->and(($this->absence)('2026-11-19 07:00'))->toBe([['first_day' => '2026-11-16', 'return_date' => '2026-11-19', 'returns_today' => true]]);
});

it('ukončená nepřítomnost ve složce není, ani v den návratu', function () {
    $absence = ($this->record)('2026-11-11', '2026-11-16');
    expect(CompanyActions::run($this->scene->company, new CancelCalendarEntry($this->scene->workerId, $absence), actor: Actor::tradesman($this->scene->company->id, $this->scene->workerId))->ok())->toBeTrue();

    expect(($this->absence)('2026-11-12 10:00'))->toBeNull()
        ->and(($this->absence)('2026-11-16 07:00'))->toBeNull();
});

it('je ve složce člověka, zakázky i firmy a cizí firma ji nevidí', function () {
    $other = Appointments::scene(phone: '602999888');
    ($this->record)('2026-11-11', '2026-11-16');
    $expected = [['first_day' => '2026-11-11', 'return_date' => '2026-11-16', 'returns_today' => false]];

    expect(($this->absence)('2026-11-12 10:00', type: CueSubject::ROOM))->toBe($expected)
        ->and(($this->absence)('2026-11-12 10:00', type: CueSubject::JOB))->toBe($expected)
        ->and(($this->absence)('2026-11-12 10:00'))->toBe($expected)
        ->and(($this->absence)('2026-11-12 10:00', $other))->toBeNull();
});

it('nepřítomnost začínající dnes je ve složce od rána prvního dne', function () {
    ($this->record)('2026-11-09', '2026-11-12');

    expect(($this->absence)('2026-11-09 10:00'))->toBe([['first_day' => '2026-11-09', 'return_date' => '2026-11-12', 'returns_today' => false]]);
});

it('tah v režimu zákazníka o nepřítomnosti řemeslníka nic v kontextu nemá', function () {
    Turns::registerTestModules();
    ($this->record)('2026-11-09', '2026-11-12');
    $model = FakeModel::swap([Reply::withText('Hned se na to podívám.'), ReplyTurns::forcedFails()]);

    Turns::run($this->scene->company, Dossiers::room($this->scene->company, $this->scene->customerId));

    expect($model->prompts())->not->toBeEmpty();
    foreach ($model->prompts() as $prompt) {
        expect(print_r($prompt, true))->not->toContain('tradesman_absence');
    }
});
