<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\EarlierClaims;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tvrzení u dřívějších zpráv v podkladu kontroly ({@see EarlierClaims}, #137): kontrola z nich pozná jen, kterého
 * záznamu se zpráva týkala. Co zákazník slyšel, je v textu; dnešní čas a stav záznamu v podkladu nejsou.
 */

uses(CleanDatabase::class);

/** Dotazy celého podkladu `assistant_said`, když v historii mluví jen jeden druh tvrzení. */
const EARLIER_QUERIES = 7;

beforeEach(function () {
    CarbonImmutable::setTestNow(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = (string) Rooms::sms($this->scene->company, '777123456', 'Kdy přijedete?')->roomId;
});

/**
 * Zpráva Báry s textem `$body` a uloženými tvrzeními `$claims`, jak ji dostane kontrola dalšího tahu.
 *
 * @param  list<array<string, mixed>>|null  $claims
 * @return array<string, mixed>
 */
function earlierSaid(?array $claims, string $body = 'Přijedeme ve středu v 9:00.'): array
{
    $company = test()->scene->company;
    $id = RecordingOutbound::write($company, test()->room);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $id)
        ->update(['body' => $body, 'claims' => $claims === null ? null : json_encode($claims, JSON_THROW_ON_ERROR)]);
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomSubject::NAME, test()->room, null, null, 'test-1', CarbonImmutable::now());
    $said = app(CheckFacts::class)->assistantSaidIn($turn, test()->room);

    return $said[array_search($id, array_column($said, 'id'), true)];
}

it('zpráva nese druh, id a zakázku termínu, o kterém mluvila, i když termín mezitím skončil; čas ani stav ne', function (string $kind) {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $id));

    $said = earlierSaid([['kind' => $kind, 'appointment_id' => $id]]);

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Cancelled)
        ->and($said['claims'])->toBe([['kind' => $kind, 'id' => $id, 'job' => CompanyContext::run($this->scene->company->id, fn () => DB::table('jobs')->where('id', $this->scene->jobId)->value('title'))]])
        ->and($said['body'])->toBe('Přijedeme ve středu v 9:00.');
})->with(['appointment', 'accepted_time']);

it('zpráva o nabídce a faktuře nese jejich zakázku', function (string $kind, string $key, Closure $record) {
    [$id, $job] = $record($this->scene);

    expect(earlierSaid([['kind' => $kind, $key => $id]])['claims'])->toBe([['kind' => $kind, 'id' => $id, 'job' => $job]]);
})->with([
    'nabídka' => ['quote', 'quote_id', fn (Appointments $scene): array => [Quotes::run($scene->company, new CreateQuote(Jobs::create($scene->company, $scene->customerId, 'Podlaha'), Quotes::content()))->data['quote_id'], 'Podlaha']],
    'faktura' => ['invoice', 'invoice_id', fn (Appointments $scene): array => [DocumentDrafts::create($scene->company, job: Jobs::create($scene->company, $scene->customerId, 'Kotel')), 'Kotel']],
    'položky faktury' => ['invoice_lines', 'invoice_id', fn (Appointments $scene): array => [DocumentDrafts::create($scene->company, job: Jobs::create($scene->company, $scene->customerId, 'Kotel')), 'Kotel']],
]);

it('zakázku, která přešla na jiného zákazníka, zpráva v místnosti původního nejmenuje', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $claims = [['kind' => 'appointment', 'appointment_id' => $id]];
    expect(earlierSaid($claims)['claims'][0])->toHaveKey('job');

    // Zákazníka zakázky s termínem, který drží čas, změnit nejde.
    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $id));
    $job = Jobs::load($this->scene->company, $this->scene->jobId);
    Appointments::ok(Jobs::asTradesman($this->scene->company, new ChangeJobCustomer($job->id, People::create($this->scene->company, 'Eva Malá', '602333444'), $job->version)));

    expect(earlierSaid($claims)['claims'])->toBe([['kind' => 'appointment', 'id' => $id]]);
});

it('čekající termín s novým časem pod stejným id: podklad ukáže na týž termín a nový čas k dřívější zprávě nepřidá', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $before = earlierSaid([['kind' => 'appointment', 'appointment_id' => $id]]);
    Appointments::ok($this->scene->propose($this->scene->tradesman(), $id, Appointments::slot('2026-11-11 14:00')));

    $after = earlierSaid([['kind' => 'appointment', 'appointment_id' => $id]]);

    expect(CompanyContext::run($this->scene->company->id, fn () => $this->scene->load($id)->startsAt()->setTimezone(Appointments::TIMEZONE)->format('H:i')))->toBe('14:00')
        ->and($after['claims'])->toBe($before['claims'])
        ->and($after['claims'][0]['id'])->toBe($id)
        ->and(json_encode($after, JSON_THROW_ON_ERROR))->not->toContain('14:00');
});

it('zpráva bez tvrzení, s tvrzením, které zakázku záznamu nezná, a s neznámým druhem nic nenese', function (?array $claims) {
    expect(earlierSaid($claims))->not->toHaveKey('claims');
})->with([
    'bez tvrzení' => [null],
    'cena z ceníku' => [[['kind' => 'price', 'price_item_id' => '01a2c824-4927-71fd-b6bc-7e3c0b509a47', 'quantity' => null]]],
    'druh mimo registr' => [[['kind' => 'paper', 'paper_id' => '01a2c824-4927-71fd-b6bc-7e3c0b509a47']]],
]);

it('termín jiné firmy zakázku neprozradí', function () {
    $other = Appointments::scene(Companies::create('Cizí firma'), '602111222');
    $id = $other->agreed(Appointments::slot('2026-11-11 09:00'));

    expect(earlierSaid([['kind' => 'appointment', 'appointment_id' => $id]])['claims'])->toBe([['kind' => 'appointment', 'id' => $id]]);
});

it('kontrola pozná zprávu, která odešla, od té, co možná nedošla; co neodešlo, nedostane vůbec', function () {
    $sent = earlierSaid(null);
    $state = fn (string $status) => DB::connection(Connections::OWNER)->table('room_messages')->where('id', $sent['id'])->update(['status' => $status]);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Customer, RoomSubject::NAME, $this->room, null, null, 'test-1', CarbonImmutable::now());
    $said = fn (): array => app(CheckFacts::class)->assistantSaidIn($turn, $this->room);

    expect($sent['status'])->toBe('sent');
    $state('unknown');
    expect(array_column($said(), 'status'))->toBe(['unknown']);
    foreach (['queued', 'withdrawn'] as $notSent) {
        $state($notSent);
        expect($said())->toBe([]);
    }
});

/**
 * Kolik dotazů stojí podklad o `$messages` dřívějších zprávách, u kterých jsou tvrzení `$claims` (podle pořadí zprávy).
 *
 * @param  Closure(int): list<array<string, mixed>>  $claims
 */
function earlierQueries(int $messages, Closure $claims): int
{
    $company = test()->scene->company;
    foreach (range(1, $messages) as $at) {
        $id = RecordingOutbound::write($company, test()->room);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $id)->update(['claims' => json_encode($claims($at), JSON_THROW_ON_ERROR)]);
    }
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomSubject::NAME, test()->room, null, null, 'test-1', CarbonImmutable::now());
    $facts = app(CheckFacts::class);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $said = $facts->assistantSaidIn($turn, test()->room);
    DB::disableQueryLog();
    expect(array_sum(array_map(fn (array $message): int => count($message['claims'] ?? []), $said)))->toBe(array_sum(array_map(fn (int $at): int => count($claims($at)), range(1, $messages))));

    return count(DB::getQueryLog());
}

it('počet dotazů neroste s délkou historie ani s počtem tvrzení, jen s druhy v ní', function (int $messages, int $perMessage, bool $sameJob) {
    // Dva termíny na zprávu, každý jiný; bez $sameJob má každý i svou zakázku.
    $ids = array_map(function (int $at) use ($sameJob): string {
        $job = $sameJob ? $this->scene->jobId : Jobs::create($this->scene->company, $this->scene->customerId, "Zakázka {$at}");
        $scene = new Appointments($this->scene->company, $this->scene->workerId, $this->scene->customerId, $job);

        return $scene->agreed(Appointments::slot(sprintf('2026-11-%02d %02d:00', 11 + intdiv($at, 3), 8 + 3 * ($at % 3))));
    }, range(0, $messages * $perMessage - 1));

    $queries = earlierQueries($messages, fn (int $at): array => array_map(
        fn (string $id): array => ['kind' => 'appointment', 'appointment_id' => $id],
        array_slice($ids, ($at - 1) * $perMessage, $perMessage),
    ));

    expect($queries)->toBe(EARLIER_QUERIES);
})->with([1, 5, 10])->with([1, 2])->with(['různé zakázky' => false, 'tatáž zakázka' => true]);

it('další druh tvrzení v historii přidá nejvýš jeden dotaz', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));

    expect(earlierQueries(5, fn (): array => [['kind' => 'appointment', 'appointment_id' => $id], ['kind' => 'accepted_time', 'appointment_id' => $id]]))->toBe(EARLIER_QUERIES + 1);
});
