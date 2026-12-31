<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

/*
 * Šev 1 (#1570, zakladatel 23. 12. 2026: „Ano, vyprázdnit i ta (Doporučeno)“): zakázka přepsaná před výmazem na jiného
 * zákazníka (`ChangeJobCustomer`).
 *
 * | Vstup příkazu k přepsané zakázce | Po výmazu původního zákazníka |
 * |---|---|
 * | volná slova zapsaná, dokud zakázka patřila jemu nebo sloučenému do něj, i u neprovedených pokusů | pole `null` |
 * | ID, částka, stav, výsledek a důvod odmítnutí téhož vstupu | beze změny |
 * | totéž zapsané před tím, než zakázka přešla k němu, nebo až po přepsání na jiného | beze změny |
 * | dohoda z karty z doby vymazaného, schválená nebo odmítnutá až po přepsání | pole `null` |
 * | dohoda z karty jiného zákazníka, schválená v době vymazaného | beze změny |
 * | náklad, který od zakázky odešel, dokud byla jeho | popis `null` ve vstupech z té doby, pozdější oprava zůstane |
 * | náklad, který k zakázce přišel až po přepsání, i když zase odešel | beze změny |
 * | jiná firma | beze změny |
 */

const MOVED_JOB_COMMANDS = [
    RenameJob::class, SetJobSite::class, KeepEnquiryBrief::class, OverrideJobStatus::class, AdvanceJobStatus::class, AddJobContact::class,
    AgreeRule::class, AgreeRules::class, AgreeSignedRule::class, DeclineQuote::class, RecordCost::class, CorrectCost::class, AddNotebookEntry::class,
];

/** @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: mixed, reason: mixed}> */
function movedJobInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', [CreateJob::class, ...MOVED_JOB_COMMANDS])->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => $row->result, 'reason' => $row->reason,
        ]])->all());
}

function movedJobOwner(Company $company): Actor
{
    $member = Companies::user();
    Companies::addMember($company, $member);

    return Actor::tradesman($company->id, (string) $member->id);
}

function movedJobOk(Company $company, Actor $owner, Action $action): array
{
    $result = CompanyActions::run($company, $action, actor: $owner);
    expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

    return $result->data;
}

function moveJobTo(Company $company, Actor $owner, string $job, string $customer): void
{
    movedJobOk($company, $owner, new ChangeJobCustomer($job, $customer, Jobs::load($company, $job)->version));
}

/** Každý příkaz s volnými slovy k zakázce `$job` se jménem `$name`; vrátí ID jejich záznamů. */
function wordsOnMovedJob(Company $company, Actor $owner, string $job, string $quote, string $name): array
{
    $before = movedJobInvocations($company);
    static $neighbours = 0;
    $neighbour = People::create($company, 'Soused', '+420606'.str_pad((string) ++$neighbours, 6, '0', STR_PAD_LEFT));
    $rule = new AgreeRule('free', 'job', $job, "{$name} vykej.", 'sentence', []);
    $cost = movedJobOk($company, $owner, new RecordCost(CostOrigin::Spoken, null, $job, null, null, 50000, 'CZK', null, [], description: "cesta k {$name}"))['cost_id'];
    foreach ([
        new CorrectCost($cost, 1, description: "dlažba {$name}"),
        new RenameJob($job, "Koupelna {$name}", Jobs::load($company, $job)->version),
        new SetJobSite($job, "{$name}, Dlouhá 3"),
        // ID zakázky od modelu může přijít velkými písmeny.
        new KeepEnquiryBrief(strtoupper($job), "{$name} chce kuchyň.", "{$name} pošle fotky.", BriefSide::Customer),
        new AddJobContact($job, $neighbour, "zná {$name}"),
        new AddNotebookEntry("Pro {$name}", "lepidlo pro {$name}", null, null, $job, 'conversation'),
        $rule,
    ] as $action) {
        movedJobOk($company, $owner, $action);
    }
    // Neprovedené pokusy nesou text taky.
    $approved = new ApprovedCommand($company->id, (string) $owner->id, (string) Str::uuid7(), hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
    foreach ([
        [new OverrideJobStatus($job, JobStatus::Lost, 999, CloseReason::Price, "{$name} našel levnějšího."), Outcome::Conflict],
        [new AdvanceJobStatus($job, JobStatus::Cancelled, CloseReason::Other, "{$name} nebere telefon."), Outcome::Rejected],
        [AgreeSignedRule::fromApproved($approved, $rule), Outcome::RejectedSignature],
        [new AgreeRules([new AgreeRule('free', 'company', null, 'Piš stručně.', 'sentence'), $rule], [0, 1], [], 'stará karta'), Outcome::Rejected],
        [new DeclineQuote($quote, Quotes::revision($company, $quote)->id, "{$name} na to nemá."), Outcome::Rejected],
    ] as [$action, $outcome]) {
        expect(CompanyActions::run($company, $action, actor: $owner)->outcome)->toBe($outcome, $action::class);
    }
    $written = array_diff_key(movedJobInvocations($company), $before);
    expect(array_unique(array_column($written, 'type')))->toEqualCanonicalizing(MOVED_JOB_COMMANDS);

    return array_keys($written);
}

/** Ze záznamů `$ids` zmizela jen označená pole, ostatní záznamy se nezměnily. */
function expectOnlyRedacted(array $before, array $after, array $ids): void
{
    $chosen = array_flip($ids);
    expect(array_diff_key($after, $chosen))->toBe(array_diff_key($before, $chosen))
        ->and(array_intersect_key($after, $chosen))->toHaveCount(count($ids));
    foreach ($ids as $id) {
        $personal = array_fill_keys($before[$id]['type']::personalInput(), null);
        expect($after[$id]['input'])->toEqual([...$before[$id]['input'], ...$personal], $before[$id]['type'])
            ->and([...$after[$id], 'input' => null])->toBe([...$before[$id], 'input' => null]);
    }
}

it('volná slova zapsaná, dokud zakázka patřila vymazanému, zmizí i po jejím přepsání na jiného zákazníka', function () {
    [$a, $b] = Companies::two();
    $jobs = [];
    $words = [];
    foreach ([$a, $b] as $company) {
        $owner = movedJobOwner($company);
        $erased = People::create($company, 'Jana Horáková', '+420777000111');
        $job = Jobs::create($company, $erased, 'Plot Horákové');
        $quote = (string) movedJobOk($company, $owner, new CreateQuote($job, Quotes::content()))['quote_id'];
        $hers = wordsOnMovedJob($company, $owner, $job, $quote, 'Horákové');
        moveJobTo($company, $owner, $job, People::create($company, 'Petr Malý', '+420777000333'));
        wordsOnMovedJob($company, $owner, $job, $quote, 'Malému');
        $jobs[$company->id] = [$owner, $erased, $job];
        $words[$company->id] = $hers;
    }
    [$owner, $erased, $job] = $jobs[$a->id];
    $before = movedJobInvocations($a);
    $theirs = movedJobInvocations($b);
    $version = Jobs::load($a, $job)->version;

    movedJobOk($a, $owner, new ErasePerson($erased));

    $after = movedJobInvocations($a);
    // Založení zakázky nese vymazaného ve vstupu, pozná se i bez období.
    expectOnlyRedacted($before, $after, [array_key_first($before), ...$words[$a->id]]);
    expect(json_encode($after, JSON_UNESCAPED_UNICODE))->not->toContain('Horákov')->toContain('Malému')
        ->and(movedJobInvocations($b))->toBe($theirs)
        // Zakázka patří novému zákazníkovi: sama se nemění ani nezavře.
        ->and(Jobs::load($a, $job)->only(['title', 'version', 'status']))->toBe(['title' => 'Koupelna Malému', 'version' => $version, 'status' => JobStatus::Enquiry]);
});

it('u zakázky, která prošla víc zákazníky, zmizí jen slova z období vymazaného a sloučeného do něj', function () {
    [$a] = Companies::two();
    $owner = movedJobOwner($a);
    $first = People::create($a, 'Petr Malý', '+420777000333');
    $merged = People::create($a, 'Jana H.', '+420777000222');
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $first, 'Plot Malého');
    $quote = (string) movedJobOk($a, $owner, new CreateQuote($job, Quotes::content()))['quote_id'];
    $hers = [];
    wordsOnMovedJob($a, $owner, $job, $quote, 'Malému');
    foreach ([[$merged, 'Horákové'], [$first, 'Malému znovu'], [$erased, 'Horákové znovu'], [$first, 'Malému potřetí']] as [$customer, $name]) {
        moveJobTo($a, $owner, $job, $customer);
        $written = wordsOnMovedJob($a, $owner, $job, $quote, $name);
        $hers = str_starts_with($name, 'Horákové') ? [...$hers, ...$written] : $hers;
    }
    People::merge($a, $merged, $erased);
    $before = movedJobInvocations($a);

    movedJobOk($a, $owner, new ErasePerson($erased));

    expectOnlyRedacted($before, movedJobInvocations($a), $hers);
});

it('u přepsané zakázky zmizí popis nákladů, které u ní v té době byly, a náklad přidaný až potom zůstane', function () {
    [$a] = Companies::two();
    $owner = movedJobOwner($a);
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $next = People::create($a, 'Petr Malý', '+420777000333');
    $job = Jobs::create($a, $erased);
    $otherJob = Jobs::create($a, $next);
    $cost = fn (?string $jobId, string $text): string => (string) movedJobOk($a, $owner, new RecordCost(CostOrigin::Spoken, null, $jobId, null, null, 50000, 'CZK', null, [], description: $text))['cost_id'];
    $correct = fn (CorrectCost $action) => movedJobOk($a, $owner, $action);

    // Dokud zakázka patřila Horákové: náklad, který hned odešel jinam, náklad, který odejde až po přepsání, a náklad cizí zakázky.
    $left = $cost($job, 'cesta k Horákové');
    $correct(new CorrectCost($left, 1, jobId: $otherJob));
    $leftLater = $cost($job, 'dlažba Horákové');
    $correct(new CorrectCost($leftLater, 1, description: 'obklad Horákové'));
    $cameLater = $cost($otherJob, 'beton Malého');
    $correct(new CorrectCost($cameLater, 1, description: 'písek Malého'));
    $visited = $cost($otherJob, 'štěrk Malého');
    moveJobTo($a, $owner, $job, $next);
    // Po přepsání: oprava odešlého nákladu, odchod druhého, příchod cizího a cizí, který přišel a zase odešel.
    $correct(new CorrectCost($left, 2, description: 'nafta Malého'));
    $correct(new CorrectCost($leftLater, 2, description: 'spára Malého'));
    $correct(new CorrectCost($leftLater, 3, jobId: $otherJob));
    $correct(new CorrectCost($cameLater, 2, jobId: $job));
    $correct(new CorrectCost($visited, 1, jobId: $job));
    $correct(new CorrectCost($visited, 2, jobId: $otherJob));

    movedJobOk($a, $owner, new ErasePerson($erased));

    $texts = array_map(fn (array $invocation) => $invocation['input']['description'], array_filter(movedJobInvocations($a), fn (array $invocation) => in_array($invocation['type'], [RecordCost::class, CorrectCost::class], true)));
    expect(array_values($texts))->toBe([null, null, null, null, 'beton Malého', 'písek Malého', 'štěrk Malého', 'nafta Malého', 'spára Malého', null, null, null, null])
        // Náklad patří zakázce nového zákazníka: řádek nákladu výmaz původního nemění.
        ->and(CompanyContext::run($a->id, fn () => DB::table('costs')->where('id', $leftLater)->value('description')))->toBe('spára Malého');
});

it('vstup příkazu z karty se počítá do doby, kdy vznikla karta, i u odmítnutého podepsaného pokusu', function () {
    [$a] = Companies::two();
    $owner = movedJobOwner($a);
    $next = People::create($a, 'Petr Malý', '+420777000333');
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $next, 'Plot');
    /** Schválení karty `$card` nepodepsané (projde) i podepsané bez platného podpisu (odmítne se); vrátí ID záznamů. */
    $approve = function (string $card, string $sentence) use ($a, $owner, $job): array {
        $before = movedJobInvocations($a);
        $rule = new AgreeRule('free', 'job', $job, $sentence, 'sentence', [], originRef: $card);
        $approved = new ApprovedCommand($a->id, (string) $owner->id, $card, hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
        movedJobOk($a, $owner, $rule);
        expect(CompanyActions::run($a, AgreeSignedRule::fromApproved($approved, $rule), actor: $owner)->outcome)->toBe(Outcome::RejectedSignature);

        return array_keys(array_diff_key(movedJobInvocations($a), $before));
    };
    $earlier = (string) Str::uuid7();
    moveJobTo($a, $owner, $job, $erased);
    $hers = (string) Str::uuid7();
    $approve($earlier, 'Malému tykej.');
    moveJobTo($a, $owner, $job, $next);
    $written = $approve($hers, 'Horákové vykej.');
    $approve((string) Str::uuid7(), 'Malému volej ráno.');
    $before = movedJobInvocations($a);

    movedJobOk($a, $owner, new ErasePerson($erased));

    expect($written)->toHaveCount(2);
    expectOnlyRedacted($before, movedJobInvocations($a), $written);
});
