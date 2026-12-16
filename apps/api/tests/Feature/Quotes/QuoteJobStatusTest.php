<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\CustomerAnswer\CustomerAnswer;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Stav zakázky podle nabídky (#1534, ADR 0002): odeslání posune zakázku na `quoted`, přijetí na `agreed`, jen dopředu
 * (`JobStatusPolicy::allows`). Ztracená zakázka převede čekající (odeslané) nabídky na `declined`.
 *
 * | stav zakázky před | událost nabídky | stav zakázky po | nabídka |
 * |---|---|---|---|
 * | enquiry | první odeslání | quoted (`job.status_changed`) | sent |
 * | quoted | další verze / druhá nabídka | quoted (beze změny) | sent |
 * | enquiry, quoted | přijetí | agreed | accepted |
 * | agreed, in_progress, completed | odeslání (vícepráce) | beze změny | sent |
 * | agreed, in_progress | přijetí (vícepráce) | beze změny | accepted |
 * | lost | odeslání | quoted (otevře, #2050) | sent |
 * | cancelled (z agreed / in_progress) | odeslání | agreed / in_progress (stav před zrušením, #2050) | sent |
 * | cancelled (nabídka čekala) | přijetí | agreed (otevře, #2050) | accepted |
 * | quoted | odmítnutí zákazníkem, stažení řemeslníkem | quoted (beze změny) | declined / withdrawn |
 * | enquiry, quoted → lost | ztráta zakázky (ručně i automaticky) | lost | sent → declined; koncept, stažená zůstanou |
 * | agreed → cancelled | zrušení | cancelled | sent zůstane |
 * | lost → quoted | znovuotevření | quoted | declined zůstane |
 */

// Nabídka z `Quotes::content()` platí do 5. 12. 2026.
beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/** Koncept nabídky u nové zakázky ve stavu `$status`; vrací firmu, nabídku a zakázku. */
function jobStatusQuoteScene(JobStatus $status = JobStatus::Enquiry, ?CloseReason $reason = null): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    $job = Quotes::load($company, $id)->job_id;
    // Zrušit jde až domluvenou zakázku.
    $steps = $status === JobStatus::Cancelled ? [[JobStatus::Agreed, null], [$status, $reason]] : [[$status, $reason]];
    foreach ($status === JobStatus::Enquiry ? [] : $steps as [$to, $why]) {
        expect(Jobs::run($company, new OverrideJobStatus($job, $to, Jobs::load($company, $job)->version, $why, $why === null ? null : 'Zákazník si to rozmyslel.'))->ok())->toBeTrue();
    }

    return [$company, $id, $job];
}

/** Odmítnutí nebo přijetí zákazníkem přes jeho odkaz na verzi, kterou vidí. */
function jobStatusCustomerRun(Company $company, string $job, AcceptQuote|DeclineQuote $action): Result
{
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($company), $job, Jobs::load($company, $job)->customer_person_id);
    $actor = CompanyContext::run($company->id, fn (): Actor => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));

    return app(Actions::class)->run($actor, $action);
}

function jobStatusAccept(Company $company, string $id, string $job): Result
{
    return jobStatusCustomerRun($company, $job, new AcceptQuote($id, Quotes::revision($company, $id)->id));
}

/** @return list<array{previous_status: string, status: string}> */
function jobStatusChanges(Company $company, string $job): array
{
    $changes = array_filter(CompanyActions::events($company, 'job.status_changed'), fn (array $event) => $event['aggregate_id'] === $job);

    return array_values(array_map(fn (array $event) => ['previous_status' => $event['payload']['previous_status'], 'status' => $event['payload']['status']], $changes));
}

it('první odeslání posune poptávku na nabídnuto s podnětem změny stavu, další verze už stav nemění', function () {
    [$company, $id, $job] = jobStatusQuoteScene();

    $sent = Quotes::run($company, SendQuote::direct($id, 1));
    $events = CompanyActions::events($company, '');

    expect($sent->ok())->toBeTrue()
        ->and($sent->data)->toMatchArray(['quote_id' => $id, 'version' => 2])
        ->and(Jobs::load($company, $job))->status->toBe(JobStatus::Quoted)->status_overridden->toBeFalse()->version->toBe(2)
        ->and(array_slice(array_column($events, 'type'), -2))->toBe(['quote.sent', 'job.status_changed'])
        ->and(end($events)['payload'])->toEqual(['previous_status' => 'enquiry', 'status' => 'quoted', 'overridden' => false, 'close_reason' => null]);

    $second = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($second, 1))->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->status)->toBe(JobStatus::Quoted)
        ->and(jobStatusChanges($company, $job))->toBe([['previous_status' => 'enquiry', 'status' => 'quoted']]);
});

it('přijetí posune zakázku na domluveno, i když přeskočí nabídnuto', function (JobStatus $before) {
    [$company, $id, $job] = jobStatusQuoteScene();
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    if ($before === JobStatus::Enquiry) {
        expect(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Enquiry, 2))->ok())->toBeTrue();
    }

    $accepted = jobStatusAccept($company, $id, $job);

    expect($accepted->outcome)->toBe(Outcome::Ok)
        ->and($accepted->data)->toMatchArray(['quote_id' => $id, 'revision_no' => 1])
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED)
        ->and(Jobs::load($company, $job))->status->toBe(JobStatus::Agreed)->status_overridden->toBeFalse()
        ->and(array_slice(jobStatusChanges($company, $job), -1))->toBe([['previous_status' => $before->value, 'status' => 'agreed']]);
})->with(['nabídnuto' => [JobStatus::Quoted], 'poptávka' => [JobStatus::Enquiry]]);

it('zakázka, která je dál nebo je dokončená, se odesláním ani přijetím nemění a nabídka projde', function (JobStatus $status, ?CloseReason $reason) {
    [$company, $id, $job] = jobStatusQuoteScene($status, $reason);
    $changes = jobStatusChanges($company, $job);
    $version = Jobs::load($company, $job)->version;

    $sent = Quotes::run($company, SendQuote::direct($id, 1));
    $accepted = jobStatusAccept($company, $id, $job);

    expect($sent->ok())->toBeTrue()
        ->and($accepted->outcome)->toBe(Outcome::Ok)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED)
        ->and(Jobs::load($company, $job))->status->toBe($status)->version->toBe($version)
        ->and(jobStatusChanges($company, $job))->toBe($changes);
})->with([
    'domluveno' => [JobStatus::Agreed, null],
    'v práci' => [JobStatus::InProgress, null],
    'dokončeno' => [JobStatus::Completed, null],
]);

it('odeslání nabídky ztracenou zakázku otevře na nabídnuto a přijetí pak na domluveno', function (JobStatus $before) {
    [$company, $id, $job] = jobStatusQuoteScene($before);
    expect(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Lost, Jobs::load($company, $job)->version, CloseReason::Price, 'Moc drahé.'))->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->close_note)->toBe('Moc drahé.');
    $changes = jobStatusChanges($company, $job);

    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Jobs::load($company, $job))->status->toBe(JobStatus::Quoted)->close_reason->toBeNull()->close_note->toBeNull()->status_overridden->toBeFalse()
        ->and(jobStatusAccept($company, $id, $job)->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($company, $job)->status)->toBe(JobStatus::Agreed)
        ->and(array_slice(jobStatusChanges($company, $job), count($changes)))->toBe([
            ['previous_status' => 'lost', 'status' => 'quoted'],
            ['previous_status' => 'quoted', 'status' => 'agreed'],
        ]);
})->with(['z poptávky' => [JobStatus::Enquiry], 'z nabídnuto' => [JobStatus::Quoted]]);

it('odeslání nabídky zrušenou zakázku otevře do stavu před zrušením, ne níž', function (array $path) {
    [$company, $id, $job] = jobStatusQuoteScene();
    foreach ([...$path, JobStatus::Cancelled] as $to) {
        $reason = $to === JobStatus::Cancelled ? CloseReason::CustomerCancelled : null;
        expect(Jobs::run($company, new OverrideJobStatus($job, $to, Jobs::load($company, $job)->version, $reason, $reason === null ? null : 'Zákazník zrušil.'))->ok())->toBeTrue();
    }
    $before = end($path);

    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Jobs::load($company, $job))->status->toBe($before)->close_reason->toBeNull()->close_note->toBeNull()
        ->and(array_slice(jobStatusChanges($company, $job), -1))->toBe([['previous_status' => 'cancelled', 'status' => $before->value]]);
})->with([
    'domluveno' => [[JobStatus::Agreed]],
    'v práci' => [[JobStatus::Agreed, JobStatus::InProgress]],
]);

it('přijetí nabídky, která čekala u zrušené zakázky, ji otevře na domluveno; odkaz portálu po zrušení platí', function () {
    [$company, $id, $job] = jobStatusQuoteScene(JobStatus::Agreed);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Cancelled, 2, CloseReason::CustomerCancelled))->ok())->toBeTrue();

    $accepted = jobStatusAccept($company, $id, $job);

    expect($accepted->outcome)->toBe(Outcome::Ok)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED)
        ->and(Jobs::load($company, $job))->status->toBe(JobStatus::Agreed)->close_reason->toBeNull()->close_note->toBeNull()
        ->and(array_slice(jobStatusChanges($company, $job), -1))->toBe([['previous_status' => 'cancelled', 'status' => 'agreed']]);
});

it('odmítnutí zákazníkem ani stažení řemeslníkem stav zakázky nemění', function (bool $declined) {
    [$company, $id, $job] = jobStatusQuoteScene();
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

    $result = $declined
        ? jobStatusCustomerRun($company, $job, new DeclineQuote($id, Quotes::revision($company, $id)->id))
        : Quotes::run($company, new WithdrawQuote($id, 2));

    expect($result->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->status)->toBe(JobStatus::Quoted)
        ->and(jobStatusChanges($company, $job))->toBe([['previous_status' => 'enquiry', 'status' => 'quoted']]);
})->with(['odmítnutí' => [true], 'stažení' => [false]]);

it('ztracená zakázka odmítne čekající nabídky, koncept a staženou nechá a přijmout už nejde', function (bool $override) {
    [$company, $id, $job] = jobStatusQuoteScene();
    $create = fn (): string => CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    [$second, $withdrawn, $draft] = [$create(), $create(), $create()];
    foreach ([$id, $second, $withdrawn] as $quote) {
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    }
    expect(Quotes::run($company, new WithdrawQuote($withdrawn, 2))->ok())->toBeTrue();
    $tradesman = Actor::tradesman($company->id, (string) Str::uuid7());

    $lost = $override
        ? Jobs::run($company, new OverrideJobStatus($job, JobStatus::Lost, 2, CloseReason::CustomerRejected), actor: $tradesman)
        : Jobs::run($company, new AdvanceJobStatus($job, JobStatus::Lost, CloseReason::CustomerRejected), actor: $tradesman);
    $declined = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'quote.declined')->orderBy('seq')->get(['aggregate_id', 'actor_kind', 'payload'])->all());

    expect($lost->ok())->toBeTrue()
        ->and(array_map(fn (string $quote) => Quotes::load($company, $quote)->only(['state', 'version', 'decline_reason']), [$id, $second, $withdrawn, $draft]))->toBe([
            ['state' => Quote::DECLINED, 'version' => 3, 'decline_reason' => null],
            ['state' => Quote::DECLINED, 'version' => 3, 'decline_reason' => null],
            ['state' => Quote::WITHDRAWN, 'version' => 3, 'decline_reason' => null],
            ['state' => Quote::DRAFT, 'version' => 1, 'decline_reason' => null],
        ])
        ->and(array_column($declined, 'aggregate_id'))->toEqualCanonicalizing([$id, $second])
        ->and(array_unique(array_column($declined, 'actor_kind')))->toBe(['tradesman'])
        ->and(json_decode($declined[0]->payload, true))->toMatchArray(['job_id' => $job, 'revision_no' => 1]);

    $accepted = jobStatusAccept($company, $id, $job);
    expect($accepted->outcome)->toBe(Outcome::Rejected)->and($accepted->data['code'] ?? null)->toBe(CustomerAnswer::NOT_AWAITING);
})->with(['ručně' => [true], 'automaticky' => [false]]);

it('odeslaná nabídka po platnosti se při ztrátě zakázky taky odmítne', function () {
    [$company, $id, $job] = jobStatusQuoteScene();
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Europe/Prague'));

    expect(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Lost, 2, CloseReason::CustomerUnresponsive))->ok())->toBeTrue()
        ->and(Quotes::load($company, $id))->state->toBe(Quote::DECLINED)->version->toBe(3);
});

it('zrušení domluvené zakázky ani znovuotevření ztracené nabídky nemění', function () {
    [$company, $id, $job] = jobStatusQuoteScene(JobStatus::Agreed);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Cancelled, 2, CloseReason::CustomerCancelled))->ok())->toBeTrue()
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);

    [$company, $id, $job] = jobStatusQuoteScene();
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Lost, 2, CloseReason::Price))->ok())->toBeTrue()
        ->and(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Quoted, 3))->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->status)->toBe(JobStatus::Quoted)
        ->and(Quotes::load($company, $id))->state->toBe(Quote::DECLINED)->version->toBe(3);
});
