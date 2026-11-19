<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;

/*
 * Zápis poptávky na straně firmy (#1197 část 2B, ADR 0041 upřesnění #1197 část 2B): Bára u řemeslníka a Hlídače
 * současný zápis přečte ve čtení zakázky (`get_record`) a přepíše ho nástrojem `update_job_brief` stejnou akcí
 * jako strana zákazníka. Zápis pracovní rozpočet tahu nebere ani v režimu bez rady (řemeslník 8); proti
 * zacyklení má vlastní pojistku se stropem režimu.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
});

afterEach(fn () => Turns::repairInserts());

function jobBriefCall(string $jobId, string $about, string $id = 'call_job_brief'): Reply
{
    return Reply::withToolCall(UpdateJobBriefTool::NAME, ['job_id' => $jobId, 'about' => $about, 'open' => ''], id: $id);
}

function jobBriefAbout(Appointments $scene): ?string
{
    return CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($scene->jobId)?->about);
}

/** Zakázka jiné firmy se zápisem; řemeslník scény `$a` je členem obou firem, dělí je jen hranice firmy. */
function jobBriefOtherCompany(Appointments $a): Appointments
{
    $b = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    Companies::addMember($b->company, (new User)->forceFill(['id' => $a->workerId]));
    Jobs::run($b->company, new KeepEnquiryBrief($b->jobId, 'Kotel Bubeneč, zápis firmy B.', 'Typ kotle neznámý.'));

    return $b;
}

it('řemeslník: přečte současný zápis přes get_record a přepíše ho akcí; neznámou zakázku odmítne', function () {
    $scene = $this->scene;
    Jobs::run($scene->company, new KeepEnquiryBrief($scene->jobId, 'Vinyl do obýváku.', 'Plocha neznámá.'));

    $model = TradesmanTurns::ask($scene, 'U Horákové jsem byl, je to 22 metrů.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$scene->jobId}"], id: 'call_read'),
        jobBriefCall($scene->jobId, 'Vinyl do obýváku, 22 m² podle řemeslníka.'),
        Reply::withText('Zapsala jsem.'),
    ]);
    $results = array_column(ReplyTurns::results($model), 0);
    $unknown = TradesmanTurns::ask($scene, 'A ještě jedna.', [jobBriefCall('01a1f000-0000-7000-8000-000000000000', 'Nic.'), Reply::withText('Nenašla jsem ji.')]);

    $read = RecordTools::body(strstr($results[0], "\n\nV tomto tahu", true))['record'];

    expect($read['enquiry_brief'])->toBe(['source' => EnquiryBrief::SOURCE, 'about' => 'Vinyl do obýváku.', 'open' => 'Plocha neznámá.'])
        ->and($results[1])->toStartWith('Zápis poptávky (job_id '.$scene->jobId.') je přepsaný. Je to podklad pro řemeslníka a další tahy, ne opora pro cenu, čas ani slib.')
        ->and(jobBriefAbout($scene))->toBe('Vinyl do obýváku, 22 m² podle řemeslníka.')
        ->and(ReplyTurns::results($unknown)[0][0])->toStartWith(UpdateJobBriefTool::UNKNOWN_JOB)
        ->and(ReplyTurns::results($unknown)[0][1])->toBeTrue();
});

it('režim bez rady: zápisy rozpočet neberou, nad strop režimu je odmítne vlastní pojistka', function () {
    $scene = $this->scene;
    $limit = 8;
    $briefs = array_map(fn (int $i) => jobBriefCall($scene->jobId, "Vinyl, verze {$i}.", "call_job_brief_{$i}"), range(1, $limit + 1));

    $model = TradesmanTurns::ask($scene, 'Zapiš to.', [...$briefs, Reply::withText('Hotovo.')]);
    $results = ReplyTurns::results($model);

    expect($results[$limit - 1][0])->toEndWith("V tomto tahu ti zbývá volání nástrojů: {$limit}.")
        ->and($results[$limit][0])->toStartWith(ToolCalls::NOTES_OVER_LIMIT)
        ->and($results[$limit][1])->toBeTrue()
        ->and(jobBriefAbout($scene))->toBe("Vinyl, verze {$limit}.");
});

it('zakázka jiné firmy: zápis odmítne jako neznámou zakázku, cizí zápis zůstane a get_record z ní nic nevrátí (review #1234 S1)', function () {
    $scene = $this->scene;
    $b = jobBriefOtherCompany($scene);

    $model = TradesmanTurns::ask($scene, 'Zapiš to Novákovi.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$b->jobId}"], id: 'call_read'),
        jobBriefCall($b->jobId, 'Přepsáno z firmy A.'),
        Reply::withText('Nenašla jsem ji.'),
    ]);
    $results = ReplyTurns::results($model);

    expect($results[1][0])->toStartWith(UpdateJobBriefTool::UNKNOWN_JOB)
        ->and($results[1][1])->toBeTrue()
        ->and(jobBriefAbout($b))->toBe('Kotel Bubeneč, zápis firmy B.')
        ->and(RecordTools::body(strstr($results[0][0], "\n\nV tomto tahu", true)))->toBe(['record' => null, 'hint' => GetRecordTool::MISSING])
        ->and($results[0][0])->not->toContain('Bubeneč')->not->toContain('zápis firmy B');
});

it('poznámky bez konce: odmítnutá poznámka bere pracovní strop, tah skončí po 2L voláních a model se víc nevolá (review #1234 S2)', function () {
    $scene = $this->scene;
    $limit = 8;
    $briefs = array_map(fn (int $i) => jobBriefCall($scene->jobId, "Vinyl, verze {$i}.", "call_job_brief_{$i}"), range(1, 2 * $limit + 3));

    $model = TradesmanTurns::ask($scene, 'Zapiš to.', [...$briefs, Reply::withText('Hotovo.')]);
    $gates = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')
        ->where('tool_name', UpdateJobBriefTool::NAME)->orderBy('reply_seq')->pluck('gate_decision')->all());

    expect(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))->toHaveCount(2 * $limit)
        ->and($model->remaining())->toBe(4)
        ->and($gates)->toBe([...array_fill(0, $limit, 'execute'), ...array_fill(0, $limit, 'reject')])
        ->and(jobBriefAbout($scene))->toBe("Vinyl, verze {$limit}.");
});

it('schéma obou nástrojů zápisu nese strop délky akce, ať model zná hranici dřív, než ho akce odmítne (review #1234 L5)', function () {
    foreach ([UpdateJobBriefTool::class, UpdateEnquiryBriefTool::class] as $tool) {
        $properties = json_decode(app($tool)->definition()->parametersSchema, true)['properties'];

        expect($properties['about']['maxLength'])->toBe(KeepEnquiryBrief::MAX_LENGTH)
            ->and($properties['open']['maxLength'])->toBe(KeepEnquiryBrief::MAX_LENGTH)
            ->and($properties['job_id'])->not->toHaveKey('maxLength');
    }
});
