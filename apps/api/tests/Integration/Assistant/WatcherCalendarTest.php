<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Company\Company;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Hlídač čte kalendář (#1171 část 1/2), šev 3 s fake modelem. Zakladatel 18. 11. 2026: „Toho, kdo má zakázku
 * (Recommended)“: člen termínu nebo zakázky, když nikdo, vlastník; stejné pravidlo jako #1061, v pilotu přes
 * `Membership::eldestOwner` s TODO(#596), žádné čtvrté pravidlo. Přiřazení člena k zakázce (`JobAssignment`)
 * v kódu ještě není, proto v pilotu vede každá situace na vlastníka:
 *
 * | Situace | Čí kalendář model dostane |
 * |---|---|
 * | myšlení nad zakázkou, termín má vlastník | vlastníka: termíny dne v pořadí začátku |
 * | myšlení nad zakázkou, termín má člen, který není vlastník | v pilotu vlastníka, termín člena ne (TODO(#596)) |
 * | myšlení nad místností nebo firmou (subjekt bez člena) | vlastníka |
 * | jiná firma má termíny týž den | jen termíny firmy tahu |
 *
 * Kalendář je jen čtení: zákazník nic nedostane. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/**
 * Myšlení nad subjektem z podnětu `event`, ve kterém model zavolá kalendářní nástroj `$tool` a pak mlčí; vrátí ID
 * termínů, které model ve výsledku dostal (v pořadí výsledku).
 *
 * @param  array<string, mixed>  $input
 * @return list<string>
 */
function watcherCalendar(Company $company, string $subjectType, string $subjectId, string $tool, array $input): array
{
    CompanyActions::run($company, new RecordCue($subjectType, $subjectId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_calendar'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, $subjectType, $subjectId, AssistantMode::Watcher);

    $results = ReplyTurns::results($model);
    expect($results)->toHaveCount(1)
        ->and($results[0][1])->toBeFalse();
    $cut = strpos($results[0][0], "\n\nV tomto tahu");
    $result = json_decode($cut === false ? $results[0][0] : substr($results[0][0], 0, $cut), true, flags: JSON_THROW_ON_ERROR);
    expect($result['source'])->toBe($tool);

    return array_column($result['body']['appointments'], 'appointment_id');
}

/** Člen firmy scény bez role vlastníka; jeho termíny patří k zakázce scény. */
function watcherCalendarMember(Appointments $scene): Appointments
{
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');

    return new Appointments($scene->company, $member->id, $scene->customerId, $scene->jobId);
}

it('myšlení nad zakázkou s termínem vlastníka: model dostane termíny vlastníka v den, čekající i domluvené', function () {
    $scene = Appointments::scene();
    $held = $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 13:00'));
    $agreed = $scene->agreed(Appointments::slot('2026-11-10 08:00'));
    // Jiný den v dni není.
    $scene->agreed(Appointments::slot('2026-11-11 08:00'));

    $read = watcherCalendar($scene->company, 'job', $scene->jobId, DayScheduleTool::NAME, ['date' => '2026-11-10']);

    expect($read)->toBe([$agreed, $held])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('termín zakázky má člen, který není vlastník: v pilotu Hlídač čte kalendář vlastníka (TODO(#596))', function () {
    $scene = Appointments::scene();
    $member = watcherCalendarMember($scene);
    $ofMember = $member->agreed(Appointments::slot('2026-11-11 08:00'));
    $ofOwner = $scene->agreed(Appointments::slot('2026-11-12 08:00'));

    $read = watcherCalendar($scene->company, 'job', $scene->jobId, WeekScheduleTool::NAME, ['date' => '2026-11-11']);

    // TODO(#596): s přiřazením čte Hlídač kalendář člena termínu nebo zakázky, tady `[$ofMember]`.
    expect($read)->toBe([$ofOwner])
        ->and($read)->not->toContain($ofMember);
});

it('subjekt bez člena (místnost zákazníka, firma): Hlídač čte kalendář vlastníka', function (string $subjectType) {
    $scene = Appointments::scene();
    $agreed = $scene->agreed(Appointments::slot('2026-11-10 08:00'));
    $subjectId = $subjectType === 'room' ? ReplyTurns::room($scene->company) : $scene->company->id;

    expect(watcherCalendar($scene->company, $subjectType, $subjectId, DayScheduleTool::NAME, ['date' => '2026-11-10']))->toBe([$agreed]);
})->with(['místnost' => ['room'], 'firma' => ['company']]);

it('izolace firem: Hlídač firmy nikdy nepřečte kalendář jiné firmy, ani když má termíny týž den', function () {
    [$first, $second] = Companies::two();
    $own = Appointments::scene($first);
    $foreign = Appointments::scene($second);
    $ofFirst = $own->agreed(Appointments::slot('2026-11-10 08:00'));
    $ofSecond = $foreign->agreed(Appointments::slot('2026-11-10 10:00'));

    $read = watcherCalendar($first, 'job', $own->jobId, WeekScheduleTool::NAME, ['date' => '2026-11-10']);

    expect($read)->toBe([$ofFirst])
        ->and($read)->not->toContain($ofSecond);
});
