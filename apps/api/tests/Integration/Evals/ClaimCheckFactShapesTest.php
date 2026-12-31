<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Company\Company;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Podklady v případech `claim-check-*` mají tvar, který kontrole doopravdy dají nástroje (#137): když se výstup nástroje
 * změní, spadne tenhle test a případy se doplní. Jinak by sada měřila kontrolu nad vstupem, který v aplikaci není.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

/** Klíče a druhy hodnot podkladu bez hodnot samých; druh a nástroj zůstávají, ať se srovnává stejné se stejným. */
function factShape(mixed $value): mixed
{
    return match (true) {
        ! is_array($value) => get_debug_type($value),
        array_is_list($value) => array_values(array_unique(array_map(factShape(...), $value), SORT_REGULAR)),
        default => array_map(factShape(...), $value),
    };
}

/** Výsledek nástroje: údaje tvarem, věta doslova bez id. */
function resultShape(mixed $result): mixed
{
    return is_string($result) ? preg_replace('/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/', '…', $result) : factShape($result);
}

/**
 * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
 * @return list<string>
 */
function factShapes(array $facts): array
{
    return array_values(array_unique(array_map(fn (array $fact): string => json_encode([
        $fact['kind'], $fact['content']['tool'] ?? null, array_key_exists(ClaimCheck::JOB_TITLE, $fact['content']),
        $fact['kind'] === ClaimCheck::TOOL_RESULT ? resultShape($fact['content']['result']) : factShape($fact['content']),
    ], JSON_THROW_ON_ERROR), $facts)));
}

/**
 * Podklady, které kontrola dostane po tahu, ve kterém Bára zavolala nástroje `$calls`.
 *
 * @param  list<array{string, array<string, mixed>}>  $calls
 * @return list<array{kind: string, content: array<string, mixed>}>
 */
function factsAfter(Company $company, string $room, array $calls): array
{
    $model = FakeModel::swap([
        ...array_map(fn (array $call, int $at): Reply => Reply::withToolCall($call[0], $call[1], id: "call_{$room}_{$at}"), $calls, array_keys($calls)),
        ReplyTurns::call('Ověřím to a ozvu se.'), ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $room);

    return ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'];
}

it('podklady případů claim-check-* mají tvar skutečných výstupů nástrojů', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $room = HoldTurns::room($scene);
    // Mapa v evalech neběží, proto adresu ani tady nejde ověřit.
    app(FakeGeocoding::class)->unavailable();
    $hold = fn (string $at): array => [CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot($at), $scene->jobId)];

    $real = factsAfter($scene->company, $room, [
        [FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11']],
        [SaveJobAddressTool::NAME, ['address' => 'Lipová 12, Kolín']],
        [SaveCustomerContactTool::NAME, ['phone' => '+420777123456']],
        $hold('2026-11-11 09:00'),
    ]);
    Rooms::sms($scene->company, '777123456', 'Radši až v deset.');
    $real = [...$real, ...factsAfter($scene->company, $room, [
        [WithdrawHeldTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00', 'job_id' => $scene->jobId]],
        $hold('2026-11-11 10:00'),
    ])];
    Rooms::sms($scene->company, '777123456', 'Ještě jinak, v jedenáct.');
    $real = [...$real, ...factsAfter($scene->company, $room, [
        [ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-11T10:00:00+01:00', 'job_id' => $scene->jobId, 'parts' => HoldTurns::input(Appointments::slot('2026-11-11 11:00'), null)['parts']]],
    ])];

    $moving = Appointments::scene(Companies::create('Přesun'));
    $moving->agreed(Appointments::slot('2026-11-12 09:00'));
    $real = [...$real, ...factsAfter($moving->company, HoldTurns::room($moving), [
        [ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-12T09:00:00+01:00', 'job_id' => $moving->jobId, 'parts' => HoldTurns::input(Appointments::slot('2026-11-12 14:00'), null)['parts']]],
    ])];

    $cancelling = Appointments::scene(Companies::create('Zrušení'));
    $cancelling->agreed(Appointments::slot('2026-11-12 09:00'));
    $real = [...$real, ...factsAfter($cancelling->company, HoldTurns::room($cancelling), [
        [CancelAgreedTimeTool::NAME, ['starts_at' => '2026-11-12T09:00:00+01:00', 'job_id' => $cancelling->jobId]],
    ])];

    $new = Companies::create('Poptávka');
    $real = [...$real, ...factsAfter($new, ReplyTurns::room($new), [
        [OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false]],
        [AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Kolik to bude stát?']],
    ])];

    // S povolením oblasti je termín domluvený rovnou.
    $granted = Appointments::scene(Companies::create('Povolení'));
    GrantedAreas::install(true);
    $real = [...$real, ...factsAfter($granted->company, HoldTurns::room($granted), [
        [CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $granted->jobId)],
    ])];

    $shapes = factShapes($real);
    $unknown = [];
    foreach ((array) glob(dirname(__DIR__, 3).'/evals/cases/claim-check-*.yaml') as $file) {
        $other = array_values(array_diff(factShapes(Yaml::parseFile((string) $file)['subject']['facts']), $shapes));
        $unknown += $other === [] ? [] : [basename((string) $file, '.yaml') => $other];
    }

    expect($unknown)->toBe([]);
});
