<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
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

/** Zakázka, která není; test ji posílá schválně. */
const JOB_BRIEF_MISSING = '01a1f000-0000-7000-8000-000000000000';

function jobBriefCall(string $jobId, string $about, string $id = 'call_job_brief', ?string $side = null): Reply
{
    return Reply::withToolCall(UpdateJobBriefTool::NAME, ['job_id' => $jobId, 'about' => $about, 'open' => '', ...($side === null ? [] : ['side' => $side])], id: $id);
}

function jobBriefAbout(Appointments $scene, BriefSide $side = BriefSide::Company): ?string
{
    return CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($scene->jobId, $side)?->about);
}

/** Zakázka jiné firmy se zápisem; řemeslník scény `$a` je členem obou firem, dělí je jen hranice firmy. */
function jobBriefOtherCompany(Appointments $a): Appointments
{
    $b = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    Companies::addMember($b->company, (new User)->forceFill(['id' => $a->workerId]));
    Jobs::run($b->company, new KeepEnquiryBrief($b->jobId, 'Kotel Bubeneč, zápis firmy B.', 'Typ kotle neznámý.', BriefSide::Company));

    return $b;
}

it('řemeslník: přečte současný zápis přes get_record a přepíše ho akcí; neznámou zakázku odmítne', function () {
    $scene = $this->scene;
    Jobs::run($scene->company, new KeepEnquiryBrief($scene->jobId, 'Vinyl do obýváku.', 'Plocha neznámá.', BriefSide::Customer));
    BlindFake::knows($scene->jobId, 'zakázka scény z přípravy testu; Bára ji má z hledání nebo z výpisu, test ten krok vynechává');
    BlindFake::knows(JOB_BRIEF_MISSING, 'schválně zakázka, která není: test hlídá odmítnutí');

    $model = TradesmanTurns::ask($scene, 'U Horákové jsem byl, je to 22 metrů.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$scene->jobId}"], id: 'call_read'),
        jobBriefCall($scene->jobId, 'Vinyl do obýváku, 22 m² podle řemeslníka.'),
        Reply::withText('Zapsala jsem.'),
    ]);
    $results = array_column(ReplyTurns::results($model), 0);
    $unknown = TradesmanTurns::ask($scene, 'A ještě jedna.', [jobBriefCall(JOB_BRIEF_MISSING, 'Nic.'), Reply::withText('Nenašla jsem ji.')]);

    $read = RecordTools::body($results[0])['record'];

    expect($read['company_brief'])->toBeNull()
        ->and($read['enquiry_brief'])->toBe(['source' => EnquiryBrief::SOURCE, 'about' => 'Vinyl do obýváku.', 'open' => 'Plocha neznámá.'])
        ->and($results[1])->toStartWith('Zápis poptávky (job_id '.$scene->jobId.') je přepsaný. Je to podklad pro řemeslníka a další tahy, ne opora pro cenu, čas ani slib.')
        ->and(jobBriefAbout($scene))->toBe('Vinyl do obýváku, 22 m² podle řemeslníka.')
        // Zápis firmy je jiná strana než část zákazníka, kterou nástroj nemění (#1580).
        ->and(CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($scene->jobId)?->about))->toBe('Vinyl do obýváku.')
        ->and(ReplyTurns::results($unknown)[0][0])->toStartWith(UpdateJobBriefTool::UNKNOWN_JOB)
        ->and(ReplyTurns::results($unknown)[0][1])->toBeTrue();
});

it('Bára zvolí stranu podle obsahu: upřesnění poptávky do části pro zákazníka, interní poznámka, nejasná nebo neznámá strana do zápisu firmy; get_record nese obě (#1580)', function () {
    $scene = $this->scene;
    BlindFake::knows($scene->jobId, 'zakázka scény z přípravy testu; Bára ji má z hledání nebo z výpisu, test ten krok vynechává');

    TradesmanTurns::ask($scene, 'Je to 22 metrů a zákazník se dívá na cenu.', [
        jobBriefCall($scene->jobId, 'Vinyl do obýváku, 22 m².', 'call_customer', 'customer'),
        jobBriefCall($scene->jobId, 'Zákazník tlačí cenu.', 'call_company', 'company'),
        Reply::withText('Zapsala jsem.'),
    ]);
    $model = TradesmanTurns::ask($scene, 'Co o tom máme?', [Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$scene->jobId}"], id: 'call_read'), Reply::withText('Tady.')]);
    $read = RecordTools::body(array_column(ReplyTurns::results($model), 0)[0])['record'];
    TradesmanTurns::ask($scene, 'A ještě.', [jobBriefCall($scene->jobId, 'Nevím, kam to patří.'), Reply::withText('Hotovo.')]);

    expect($read['enquiry_brief']['about'])->toBe('Vinyl do obýváku, 22 m².')
        ->and($read['company_brief'])->toBe(['source' => EnquiryBrief::COMPANY_SOURCE, 'about' => 'Zákazník tlačí cenu.', 'open' => ''])
        ->and(jobBriefAbout($scene, BriefSide::Customer))->toBe('Vinyl do obýváku, 22 m².')
        ->and(jobBriefAbout($scene))->toBe('Nevím, kam to patří.');
});

it('režim bez rady: zápisy hlídá jen pojistka kol, vlastní strop poznámek nemají', function () {
    $scene = $this->scene;
    BlindFake::knows($scene->jobId, 'zakázka scény z přípravy testu; test hlídá jen pojistku kol, čtení vynechává');
    $briefs = array_map(fn (int $i) => jobBriefCall($scene->jobId, "Vinyl, verze {$i}.", "call_job_brief_{$i}"), range(1, TurnRounds::LIMIT));

    $model = TradesmanTurns::ask($scene, 'Zapiš to.', [...$briefs, Reply::withText('Tohle se nezavolá.')]);
    $results = ReplyTurns::results($model);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        // Výsledky posledního kola model už nedostane: po nich se nevolá.
        ->and(array_column($results, 1))->toBe(array_fill(0, TurnRounds::LIMIT - 1, false))
        ->and(implode("\n", array_column($results, 0)))->not->toContain('V tomto tahu')
        ->and(jobBriefAbout($scene))->toBe('Vinyl, verze '.TurnRounds::LIMIT.'.');
});

it('zakázka jiné firmy: zápis odmítne jako neznámou zakázku, cizí zápis zůstane a get_record z ní nic nevrátí (review #1234 S1)', function () {
    $scene = $this->scene;
    $b = jobBriefOtherCompany($scene);
    BlindFake::knows($b->jobId, 'schválně poslaná zakázka jiné firmy: test hlídá, že ji firma tahu nenajde');

    $model = TradesmanTurns::ask($scene, 'Zapiš to Novákovi.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$b->jobId}"], id: 'call_read'),
        jobBriefCall($b->jobId, 'Přepsáno z firmy A.'),
        Reply::withText('Nenašla jsem ji.'),
    ]);
    $results = ReplyTurns::results($model);

    expect($results[1][0])->toStartWith(UpdateJobBriefTool::UNKNOWN_JOB)
        ->and($results[1][1])->toBeTrue()
        ->and(jobBriefAbout($b))->toBe('Kotel Bubeneč, zápis firmy B.')
        ->and(RecordTools::body($results[0][0]))->toBe(['record' => null, 'hint' => GetRecordTool::MISSING])
        ->and($results[0][0])->not->toContain('Bubeneč')->not->toContain('zápis firmy B');
});

it('schéma obou nástrojů zápisu nese strop délky akce, ať model zná hranici dřív, než ho akce odmítne (review #1234 L5)', function () {
    foreach ([UpdateJobBriefTool::class, UpdateEnquiryBriefTool::class] as $tool) {
        $properties = json_decode(app($tool)->definition()->parametersSchema, true)['properties'];

        expect($properties['about']['maxLength'])->toBe(KeepEnquiryBrief::MAX_LENGTH)
            ->and($properties['open']['maxLength'])->toBe(KeepEnquiryBrief::MAX_LENGTH)
            ->and($properties['job_id'])->not->toHaveKey('maxLength');
    }
});
