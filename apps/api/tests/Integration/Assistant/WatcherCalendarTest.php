<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Company\Company;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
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
 * | firma bez aktivního vlastníka | chyba nástroje `NO_MEMBER`, tah nespadne |
 * | vlastník obou firem má termín týž den v jiné firmě | jen termíny firmy tahu (drží RLS) |
 * | obsazení a nepřítomnost vlastníka (srážka, porada; #1701) | v `entries` bez `cancellable` a bez pokynu ke zrušení |
 * | záznamů je víc než strop | věta o ořezu nejmenuje výpis, který Hlídač nemá |
 *
 * Kalendář je jen čtení: zákazník nic nedostane a blok do Rozhovoru nejde. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/**
 * Myšlení nad subjektem z podnětu `event`, ve kterém model zavolá kalendářní nástroj `$tool` a pak mlčí; vrátí
 * výsledek nástroje, jak ho dostal model (text bez věty o zbývajících voláních a jestli je to chyba).
 *
 * @param  array<string, mixed>  $input
 * @return array{string, bool}
 */
function watcherCalendarResult(Company $company, string $subjectType, string $subjectId, string $tool, array $input): array
{
    CompanyActions::run($company, new RecordCue($subjectType, $subjectId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_calendar'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, $subjectType, $subjectId, AssistantMode::Watcher);

    $results = ReplyTurns::results($model);
    expect($results)->toHaveCount(1);
    $cut = strpos($results[0][0], "\n\nV tomto tahu");

    return [$cut === false ? $results[0][0] : substr($results[0][0], 0, $cut), $results[0][1]];
}

/**
 * Jako {@see watcherCalendarResult()}, výsledek musí projít; vrátí ID termínů, které model dostal (v pořadí výsledku).
 *
 * @param  array<string, mixed>  $input
 * @return list<string>
 */
function watcherCalendar(Company $company, string $subjectType, string $subjectId, string $tool, array $input): array
{
    [$text, $error] = watcherCalendarResult($company, $subjectType, $subjectId, $tool, $input);
    $result = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    expect($error)->toBeFalse()
        ->and($result['source'])->toBe($tool);

    return array_column($result['body']['appointments'], 'appointment_id');
}

/** Člen firmy scény bez role vlastníka; jeho termíny patří k zakázce scény. */
function watcherCalendarMember(Appointments $scene): Appointments
{
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');

    return new Appointments($scene->company, $member->id, $scene->customerId, $scene->jobId);
}

it('myšlení nad zakázkou s termínem vlastníka: model dostane termíny vlastníka v den, blok do Rozhovoru nejde', function () {
    $scene = Appointments::scene();
    $held = $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 13:00'));
    $agreed = $scene->agreed(Appointments::slot('2026-11-10 08:00'));
    // Jiný den v dni není.
    $scene->agreed(Appointments::slot('2026-11-11 08:00'));

    $read = watcherCalendar($scene->company, 'job', $scene->jobId, DayScheduleTool::NAME, ['date' => '2026-11-10']);

    expect($read)->toBe([$agreed, $held])
        ->and(RecordingOutbound::$sent)->toBe([])
        // Blok kalendáře Hlídač nikomu nepředá: v Rozhovoru vlastníka není blok ani text parťáka.
        ->and(array_intersect(array_column(TradesmanTurns::entries($scene), 0), ['block', 'text_assistant']))->toBe([]);
});

it('rozvrh pro Hlídače nese obsazení i nepřítomnost, ale bez `cancellable` a bez pokynu ke zrušení (#1701)', function (string $subjectType) {
    $scene = Appointments::scene();
    $busy = (string) Str::uuid7();
    $absence = (string) Str::uuid7();
    $scene->calendarRow('busy_times', ['id' => $busy, 'source' => 'said', 'during' => '[2026-11-10 09:00+01,2026-11-10 10:00+01)']);
    $scene->calendarRow('absences', ['id' => $absence, 'state' => 'active', 'version' => 1, 'during' => '[2026-11-10,2026-11-12)']);
    // Porada je zamyšlení nad firmou, srážka nad místností: obojí čte týž rozvrh.
    $subjectId = $subjectType === 'company' ? $scene->company->id : ReplyTurns::room($scene->company);

    [$text, $error] = watcherCalendarResult($scene->company, $subjectType, $subjectId, DayScheduleTool::NAME, ['date' => '2026-11-10']);
    $body = json_decode($text, true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($error)->toBeFalse()
        ->and(array_column($body['entries'], 'kind', 'id'))->toBe([$absence => 'absence', $busy => 'busy_time'])
        ->and($body['entries'][0])->toMatchArray(['first_day' => '2026-11-10', 'return_date' => '2026-11-12'])
        ->and($body['entries'][1]['starts_at'])->toStartWith('2026-11-10T09:00')
        ->and($body['entries_total'])->toBe(2)
        ->and(array_merge(...array_map('array_keys', $body['entries'])))->not->toContain('cancellable')
        ->and($text)->not->toContain(CancelCalendarEntryTool::NAME)->not->toContain('entry_id')->not->toContain(ListCalendarEntriesTool::NAME);
})->with(['srážka nad místností' => ['room'], 'porada nad firmou' => ['company']]);

it('záznamů v týdnu je víc než strop: věta pro Hlídače nejmenuje výpis, který nemá', function () {
    $scene = Appointments::scene();
    $count = ListCalendarEntriesTool::MAX_LISTED + 2;
    for ($i = 0; $i < $count; $i++) {
        $minute = 8 * 60 + $i * 10;
        $scene->calendarRow('busy_times', ['id' => (string) Str::uuid7(), 'source' => 'said', 'during' => sprintf('[2026-11-11 %02d:%02d+01,2026-11-11 %02d:%02d+01)', intdiv($minute, 60), $minute % 60, intdiv($minute + 5, 60), ($minute + 5) % 60)]);
    }

    [$text] = watcherCalendarResult($scene->company, 'job', $scene->jobId, WeekScheduleTool::NAME, ['date' => '2026-11-11']);
    $body = json_decode($text, true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($body['entries'])->toHaveCount(ListCalendarEntriesTool::MAX_LISTED)
        ->and($body['entries_total'])->toBe($count)
        ->and($body['note'])->toContain((string) ListCalendarEntriesTool::MAX_LISTED)->not->toContain(ListCalendarEntriesTool::NAME);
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

it('firma bez aktivního vlastníka: model dostane chybu nástroje, ne pád tahu', function () {
    $company = Companies::create('Hájek podlahy');
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $scene = Appointments::scene($company, workerId: $member->id);
    $scene->agreed(Appointments::slot('2026-11-10 08:00'));

    [$text, $error] = watcherCalendarResult($company, 'job', $scene->jobId, DayScheduleTool::NAME, ['date' => '2026-11-10']);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(TradesmanCalendar::NO_MEMBER);
});

it('izolace firem: vlastník obou firem má týž den termín v jiné firmě, Hlídač firmy ho nedostane', function () {
    [$first, $second] = Companies::two();
    // Týž člen je vlastníkem obou firem: termín druhé firmy neodfiltruje člen, jen firma tahu (RLS).
    $owner = Companies::memberOfBoth($first, $second);
    $own = Appointments::scene($first, workerId: $owner->id);
    $foreign = Appointments::scene($second, workerId: $owner->id);
    $ofFirst = $own->agreed(Appointments::slot('2026-11-10 08:00'));
    $ofSecond = $foreign->agreed(Appointments::slot('2026-11-10 10:00'));

    $read = watcherCalendar($first, 'job', $own->jobId, WeekScheduleTool::NAME, ['date' => '2026-11-10']);

    expect($read)->toBe([$ofFirst])
        ->and($read)->not->toContain($ofSecond);
});
