<?php

use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Appointments\Offers\TimeOffers;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TimeOfferFixtures;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Šev 1 (#1113, D3a): nabídnutý čas je záznam o zprávě, která už odešla, takže se pro sloučeného
 * neodmítá, ale přesměruje na výsledného (rozhodnutí koordinátora 22. 11. 2026). Potvrzení času
 * u výsledného ho pak najde, i když nabídka běžela souběžně se sloučením.
 */

uses(CleanDatabase::class);

const OFFER_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'time_offer_merge_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::system($argv[1]),
        new App\Domain\Appointments\Offers\RecordTimeOffers($argv[2], $argv[3], $argv[4], json_decode($argv[5], true)),
    );
    echo json_encode(['outcome' => $result->outcome->value]);
    PHP;

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Kdy nabídnutý čas `$during` prošel lhůtou u člověka `$personId`; `null` = nabídnutý mu nebyl. */
function mergedOfferReached(Appointments $scene, string $personId, TimeRange $during): ?CarbonImmutable
{
    return CompanyContext::run($scene->company->id, fn () => app(TimeOffers::class)->earliestReached(
        $personId, $scene->workerId, AppointmentKind::Survey, AppointmentTimes::of([$during], Company::current()->timezone),
    ));
}

/** @return array{0: Appointments, 1: string, 2: string} scéna (výsledný je zákazník scény), sloučený a odeslaná zpráva */
function mergedOfferScene(): array
{
    $scene = Appointments::scene();
    $from = People::create($scene->company, 'Jana H.', '+420777000999');
    $message = RecordingOutbound::write($scene->company, HoldTurns::room($scene));
    TimeOfferFixtures::markStatus($message, 'sent');

    return [$scene, $from, $message];
}

it('nabídka přes ID sloučeného se zapíše na výsledného a potvrzení času ji u něj najde', function () {
    [$scene, $from, $message] = mergedOfferScene();
    People::merge($scene->company, $from, $scene->customerId);
    $during = Appointments::slot('2026-11-11 08:00');

    $result = CompanyActions::run($scene->company, new RecordTimeOffers(strtoupper($from), $message, CarbonImmutable::now()->toIso8601String(), TimeOfferFixtures::rows($scene, $during)));

    expect($result->ok())->toBeTrue()
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('time_offers')->pluck('person_id')->all()))->toBe([$scene->customerId])
        ->and(mergedOfferReached($scene, $scene->customerId, $during))->not->toBeNull();
});

it('nabídka souběžná se sloučením počká na jeho konec a skončí na výsledném', function () {
    [$scene, $from, $message] = mergedOfferScene();
    $during = Appointments::slot('2026-11-11 08:00');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        // Rozběhnuté sloučení: drží zámek sloučeného jako `MergePersons` a jeho záznam ještě nikdo nevidí.
        $owner->select('select id from persons where id = ? for no key update', [$from]);
        $owner->table('person_merges')->insert(['id' => (string) Str::uuid(), 'company_id' => $scene->company->id, 'from_person_id' => $from, 'into_person_id' => $scene->customerId, 'merged_by' => $scene->workerId, 'created_at' => now(), 'updated_at' => now()]);
        $process = AppProcess::start(OFFER_SCRIPT, [$scene->company->id, $from, $message, CarbonImmutable::now()->toIso8601String(), json_encode(TimeOfferFixtures::rows($scene, $during), JSON_THROW_ON_ERROR)]);
        AppProcess::waitUntilBlocked('time_offer_merge_test', 1, [$process]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }

    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(json_decode($process->getOutput(), true))->toBe(['outcome' => 'ok'])
        ->and($owner->table('time_offers')->pluck('person_id')->all())->toBe([$scene->customerId])
        ->and(mergedOfferReached($scene, $scene->customerId, $during))->not->toBeNull();
});
