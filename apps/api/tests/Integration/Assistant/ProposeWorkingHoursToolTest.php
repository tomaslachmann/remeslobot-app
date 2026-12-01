<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeWorkingHours\ProposeWorkingHoursTool;
use App\Domain\Calendar\CalendarMemberWorkingHours;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Proposals\Commands\SetCompanyWorkingHours\SetCompanyWorkingHoursCommand;
use App\Domain\Proposals\Commands\SetMemberWorkingHours\SetMemberWorkingHoursCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Pracovní doba z rozhovoru (#1644, UC-4): Bára ji navrhne nástrojem `propose_working_hours` a zapíše ji až souhlas
 * řemeslníka na kartě (`set_company_working_hours` → `SetCalendarSettings`, `set_member_working_hours` →
 * `SetMemberWorkingHours`). Poslané dny nahradí stejné dny dosavadního týdne, ostatní zůstanou. Scéna má firmu
 * s pracovní dobou po–pá 8–16.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma bez nastavení, „po–pá 7–16“ | karta s týdnem; po souhlasu je doba zapsaná a kalendář už není nenastavený |
 * | „v pátek jen do dvanácti“ | karta mění jen pátek, po souhlasu se změní jen pátek |
 * | neúplný úsek („od sedmi“ bez konce), neplatný úsek, den dvakrát, žádný den | karta nevznikne a model ví proč |
 * | nic se nemění, týden bez jediného dne | karta nevznikne a model ví proč |
 * | řemeslník řekne vlastní dobu | karta jeho vlastní doby; po souhlasu ji má jen on a firemní zůstane |
 * | vlastní doba, firma dobu nemá | karta nevznikne a model ví proč |
 * | další člen řekne svou dobu | karta jeho vlastní doby, doba prvního člena se nemění |
 * | mezitím se doba změnila jinde | po souhlasu se nic nezapíše, karta je neprovedená |
 * | řemeslník kartu odmítne | nic se nezapíše |
 * | druhá věta, než řemeslník rozhodne | nová karta nahradí starou a nese obě změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->days = fn (array $days) => ['scope' => 'company', 'days' => array_map(fn (array $day) => ['day' => $day[0], 'ranges' => array_map(fn (array $range) => ['from' => $range[0], 'to' => $range[1]], array_slice($day, 1))], $days)];
    $this->tell = function (array $input, string $text = 'Pracuju po–pá od sedmi do čtyř.', ?Appointments $scene = null, string $tool = ProposeWorkingHoursTool::NAME) {
        $scene ??= $this->scene;
        $model = TradesmanTurns::ask($scene, $text, [Reply::withToolCall($tool, $input, id: 'call_hours'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereIn(DB::raw("payload->'command'->>'type'"), [SetCompanyWorkingHoursCommand::NAME, SetMemberWorkingHoursCommand::NAME])
        ->orderByRaw('(status = ?) desc', ['withdrawn'])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->settings = fn (): CalendarSettings => CompanyContext::run($this->scene->company->id, fn () => CalendarSettings::query()->firstOrFail());
    $this->answer = function (string $decision, int $card = 0, ?string $as = null): void {
        Proposals::answer($this->scene->company, $as ?? $this->scene->workerId, ($this->cards)()[$card]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
    $this->clear = fn () => DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $this->scene->company->id)->delete();
    $this->weekdays = fn (string $from, string $to) => array_map(fn (int $day) => [$day, [$from, $to]], [1, 2, 3, 4, 5]);
});

afterEach(fn () => Turns::repairInserts());

it('firma bez nastavení: karta s týdnem, po souhlasu je doba zapsaná a Bára může nabízet časy', function () {
    ($this->clear)();
    $input = ($this->days)([...($this->weekdays)('07:00', '16:00'), [6], [7]]);

    $result = ($this->tell)($input);
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Nastavit pracovní dobu firmy? po–pá 07:00–16:00.')
        ->and($card['payload']['command']['type'])->toBe(SetCompanyWorkingHoursCommand::NAME)
        ->and($card['payload']['command']['input']['expected_version'])->toBeNull()
        ->and(CompanyContext::run($this->scene->company->id, fn () => CalendarSettings::query()->count()))->toBe(0);

    ($this->answer)('approve');
    $snapshot = CompanyContext::run($this->scene->company->id, fn () => app(CompanyCalendar::class)->snapshot($this->scene->workerId, new TimeRange(Appointments::at('2026-11-02 08:00'), Appointments::at('2026-11-02 12:00'))));

    expect(($this->settings)()->working_hours)->toBe([1 => [['07:00', '16:00']], 2 => [['07:00', '16:00']], 3 => [['07:00', '16:00']], 4 => [['07:00', '16:00']], 5 => [['07:00', '16:00']]])
        ->and(($this->settings)()->survey_minutes)->toBe(60)
        ->and($snapshot)->not->toBeInstanceOf(CalendarNotConfigured::class)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Approved->value);
});

it('v pátek jen do dvanácti: karta mění jen pátek', function () {
    $result = ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]), 'V pátek jen do dvanácti.');

    expect($result)->toBe([CardInResults::said(($this->cards)()[0]['payload']['text']), false])
        ->and(($this->cards)()[0]['payload']['text'])->toBe('Nastavit pracovní dobu firmy? po–čt 08:00–16:00, pá 08:00–12:00.');

    ($this->answer)('approve');

    expect(($this->settings)()->working_hours)->toBe([1 => [['08:00', '16:00']], 2 => [['08:00', '16:00']], 3 => [['08:00', '16:00']], 4 => [['08:00', '16:00']], 5 => [['08:00', '12:00']]])
        ->and(($this->settings)()->version)->toBe(2);
});

it('vadný vstup kartu nezaloží a model ví proč', function (array $input, string $result) {
    expect(($this->tell)($input))->toBe([$result, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    '„od sedmi“ bez konce' => [['scope' => 'company', 'days' => [['day' => 1, 'ranges' => [['from' => '07:00']]]]], 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu: /days/0/ranges/0: The required properties (to) are missing'],
    'konec před začátkem' => [['scope' => 'company', 'days' => [['day' => 1, 'ranges' => [['from' => '16:00', 'to' => '07:00']]]]], 'Nic se nenavrhlo: Pracovní doba není platná: Neplatný úsek pracovní doby 16:00–07:00.'],
    'den mimo týden' => [['scope' => 'company', 'days' => [['day' => 8, 'ranges' => []]]], 'Nic se nenavrhlo: Pracovní doba není platná: Neplatný den v týdnu: 8.'],
    'překryv úseků' => [['scope' => 'company', 'days' => [['day' => 1, 'ranges' => [['from' => '07:00', 'to' => '12:00'], ['from' => '11:00', 'to' => '16:00']]]]], 'Nic se nenavrhlo: Pracovní doba není platná: Úseky pracovní doby se překrývají (11:00 < 12:00).'],
    'čas bez nuly' => [['scope' => 'company', 'days' => [['day' => 1, 'ranges' => [['from' => '7:00', 'to' => '16:00']]]]], 'Nic se nenavrhlo: Pracovní doba není platná: Neplatný čas 7:00, čekám H:i.'],
    'den dvakrát' => [['scope' => 'company', 'days' => [['day' => 1, 'ranges' => []], ['day' => 1, 'ranges' => []]]], 'Nic se nenavrhlo: Každý den pošli jednou, jako číslo 1 až 7 a seznam úseků.'],
    'žádný den' => [['scope' => 'company', 'days' => []], 'Nic se nenavrhlo: Chybí dny, které se mění.'],
    'nic se nemění' => [['scope' => 'company', 'days' => [['day' => 1, 'ranges' => [['from' => '08:00', 'to' => '16:00']]]]], 'Nic se nenavrhlo: Pracovní doba už je zapsaná přesně takhle, není co měnit.'],
    'týden bez jediného dne' => [['scope' => 'company', 'days' => array_map(fn (int $day) => ['day' => $day, 'ranges' => []], [1, 2, 3, 4, 5])], 'Nic se nenavrhlo: Pracovní doba bez jediného dne se nenastavuje; dny, kdy řemeslník nepracuje, se jen vynechají.'],
]);

it('vlastní doba: karta jeho doby, po souhlasu ji má jen on a firemní zůstane', function () {
    $input = [...($this->days)([[1, ['06:00', '14:00']]]), 'scope' => 'me'];

    expect(($this->tell)($input, 'Já mám v pondělí od šesti do dvou.'))->toBe([CardInResults::said(($this->cards)()[0]['payload']['text']), false])
        ->and(($this->cards)()[0]['payload']['text'])->toBe('Nastavit tvou vlastní pracovní dobu, firemní nahradí? po 06:00–14:00, út–pá 08:00–16:00.');

    ($this->answer)('approve');
    $own = CompanyContext::run($this->scene->company->id, fn () => CalendarMemberWorkingHours::query()->get());

    expect($own)->toHaveCount(1)
        ->and($own[0]->working_hours[1])->toBe([['06:00', '14:00']])
        ->and(($this->settings)()->working_hours[1])->toBe([['08:00', '16:00']]);
});

it('vlastní doba bez firemní: karta nevznikne', function () {
    ($this->clear)();

    expect(($this->tell)([...($this->days)([[1, ['06:00', '14:00']]]), 'scope' => 'me']))->toBe(['Nic se nenavrhlo: Firma zatím nemá pracovní dobu, nastav nejdřív firemní (scope company).', true])
        ->and(($this->cards)())->toBe([]);
});

it('další člen řekne svou dobu: karta jeho vlastní doby, doba prvního člena se nemění', function () {
    $second = Companies::user();
    Companies::addMember($this->scene->company, $second);
    $other = new Appointments($this->scene->company, $second->id, $this->scene->customerId, $this->scene->jobId);

    ($this->tell)([...($this->days)([[2, ['09:00', '17:00']]]), 'scope' => 'me'], 'Já mám v úterý od devíti.', $other);
    ($this->answer)('approve', 0, $second->id);
    $rows = CompanyContext::run($this->scene->company->id, fn () => CalendarMemberWorkingHours::query()->get());

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->working_hours[2])->toBe([['09:00', '17:00']])
        ->and(($this->settings)()->working_hours[2])->toBe([['08:00', '16:00']]);
});

it('mezitím se doba změnila jinde: po souhlasu se nic nezapíše', function () {
    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));
    DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $this->scene->company->id)->update(['version' => 2]);

    ($this->answer)('approve');

    expect(($this->settings)()->working_hours[5])->toBe([['08:00', '16:00']])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value);
});

it('odmítnutá karta nic nezapíše', function () {
    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));

    ($this->answer)('decline');

    expect(($this->settings)()->working_hours[5])->toBe([['08:00', '16:00']])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('druhá věta starou kartu nahradí a nová nese obě změny', function () {
    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));

    $result = ($this->tell)(($this->days)([[6, ['08:00', '12:00']]]), 'V sobotu dopoledne taky.');
    ($this->answer)('approve', 1);

    expect($result)->toBe([CardInResults::said(($this->cards)()[1]['payload']['text'], ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_column(($this->cards)(), 'outcome'))->toBe(['withdrawn', 'approved'])
        ->and(($this->settings)()->working_hours[5])->toBe([['08:00', '12:00']])
        ->and(($this->settings)()->working_hours[6])->toBe([['08:00', '12:00']]);
});

it('příkaz pracovní doby odmítne vstup mimo tvar karty, i kdyby ho nesla', function () {
    expect(fn () => CompanyContext::run($this->scene->company->id, fn () => app(SetCompanyWorkingHoursCommand::class)->validate(['expected_version' => 1, 'working_hours' => [1 => [['08:00', '16:00']]]], new SubjectRef('conversation', $this->scene->workerId))))
        ->toThrow(Rejection::class);
});

it('délka zaměření se při změně doby nepřepíše', function () {
    DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $this->scene->company->id)->update(['survey_minutes' => 90]);

    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));
    ($this->answer)('approve');

    expect(($this->settings)()->survey_minutes)->toBe(90);
});

it('polední pauza je dva úseky dne a 24:00 je konec dne', function () {
    ($this->tell)(($this->days)([[1, ['07:00', '11:30'], ['12:30', '24:00']]]));

    expect(($this->cards)()[0]['payload']['text'])->toBe('Nastavit pracovní dobu firmy? po 07:00–11:30 a 12:30–24:00, út–pá 08:00–16:00.');

    ($this->answer)('approve');

    expect(($this->settings)()->working_hours[1])->toBe([['07:00', '11:30'], ['12:30', '24:00']]);
});

it('čekající karta zastaralá o změnu jinde není základem nové, ta vyjde z kalendáře', function () {
    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));
    DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $this->scene->company->id)
        ->update(['working_hours' => json_encode([1 => [['09:00', '16:00']], 2 => [['08:00', '16:00']], 3 => [['08:00', '16:00']], 4 => [['08:00', '16:00']], 5 => [['08:00', '16:00']]]), 'version' => 2]);

    $result = ($this->tell)(($this->days)([[6, ['08:00', '12:00']]]), 'V sobotu dopoledne.');
    $card = (($this->cards)())[1]['payload'];

    expect($result[0])->toContain('Doba se mezitím změnila jinde: nová karta vychází z aktuálního stavu')
        ->and($card['command']['input']['expected_version'])->toBe(2)
        ->and($card['text'])->toBe('Nastavit pracovní dobu firmy? po 09:00–16:00, út–pá 08:00–16:00, so 08:00–12:00.');
});

it('návrh, který vrací dobu na platný stav, čekající kartu stáhne a řekne to modelu', function () {
    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));

    $result = ($this->tell)(($this->days)([[5, ['08:00', '16:00']]]), 'Pátek nech jako dřív.');

    expect($result[1])->toBeFalse()
        ->and($result[0])->toStartWith('Pracovní doba už je zapsaná přesně takhle, není co měnit. Čekající kartu s jinou dobou jsem stáhla')
        ->and(array_column(($this->cards)(), 'outcome'))->toBe(['withdrawn']);
});

it('stejná doba podruhé druhou kartu nezaloží a výsledek nese text té první (#1696)', function () {
    ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]));

    $again = ($this->tell)(($this->days)([[5, ['08:00', '12:00']]]), 'V pátek jen do dvanácti, říkám.');
    $cards = ($this->cards)();

    expect($cards)->toHaveCount(1)
        ->and($again)->toBe([CardInResults::said($cards[0]['payload']['text']), false]);
});
