<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Rules\Actions\AgreeRule;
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
 * Šev 1 (#1570, díl „dohody, nabídky, náklady a Zápisník“): redakce vstupů příkazů přes `ErasePerson`.
 *
 * | Vstup příkazu | Po výmazu zákazníka |
 * |---|---|
 * | věta a parametry dohody s rozsahem člověka, sloučeného nebo jeho zakázky, i neuzavřené | pole `null` |
 * | podepsaná dohoda (`AgreeSignedRule`): vložená dohoda a zpráva souhlasu | pole `null` |
 * | důvod odmítnutí nabídky u jeho zakázky | pole `null` |
 * | popis nákladu u jeho zakázky a jeho oprava, i nákladu, který k zakázce přešel později | pole `null` |
 * | seznam a text záznamu Zápisníku u jeho zakázky | pole `null` |
 * | dohoda firmy, náklad a záznam bez zakázky, jiný zákazník, jiná firma | beze změny |
 */

const DOMAIN_INPUT_COMMANDS = [AgreeRule::class, AgreeSignedRule::class, DeclineQuote::class, RecordCost::class, CorrectCost::class, AddNotebookEntry::class];

/** @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: mixed, reason: mixed}> */
function domainInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', DOMAIN_INPUT_COMMANDS)->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => $row->result, 'reason' => $row->reason,
        ]])->all());
}

/** Řemeslník s členstvím ve firmě: náklady a Zápisník zapisuje jen vlastník. */
function domainInputsOwner(Company $company): Actor
{
    $member = Companies::user();
    Companies::addMember($company, $member);

    return Actor::tradesman($company->id, (string) $member->id);
}

/** Každý příkaz s volnými slovy o zákazníkovi `$name`, k němu nebo k jeho zakázce s nabídkou; vrátí ID zakázky. */
function wordsAboutCustomer(Company $company, Actor $owner, string $name, string $phone): string
{
    $quote = Quotes::create($company, $phone);
    $job = Quotes::load($company, $quote)->job_id;
    $customer = Jobs::load($company, $job)->customer_person_id;
    $run = fn (Action $action) => CompanyActions::run($company, $action, actor: $owner);
    $rule = fn (string $scope, string $id, string $kind = 'free') => new AgreeRule($kind, $scope, $id, "{$name} vykej.", 'sentence', $kind === 'free' ? [] : ['note' => $name]);
    $cost = new RecordCost(CostOrigin::Spoken, null, $job, null, null, 50000, 'CZK', null, [], description: "cesta k {$name}");
    foreach ([$rule('person', $customer), $rule('job', strtoupper($job)), $cost, new AddNotebookEntry("Pro {$name}", "lepidlo pro {$name}", null, null, $job, 'conversation')] as $action) {
        $result = $run($action);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));
    }
    // Náklad zapsaný bez zakázky k ní přejde až opravou.
    $moved = CompanyActions::string($run(new RecordCost(CostOrigin::Spoken, null, null, null, null, 70000, 'CZK', null, [], description: "dlažba {$name}"))->data['cost_id'] ?? null, 'Akce nevrátila ID nákladu.');
    foreach ([new CorrectCost($moved, 1, description: "obklad {$name}"), new CorrectCost($moved, 2, jobId: $job)] as $action) {
        $result = $run($action);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));
    }
    // Neprovedené pokusy nesou text taky: neznámý druh dohody, dohoda bez podpisu a odmítnutí nabídky mimo portál.
    $approved = new ApprovedCommand($company->id, (string) $owner->id, (string) Str::uuid7(), hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
    expect($run($rule('person', $customer, 'nesmysl'))->outcome)->toBe(Outcome::Rejected)
        ->and($run(AgreeSignedRule::fromApproved($approved, $rule('job', $job)))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($run(new DeclineQuote($quote, Quotes::revision($company, $quote)->id, "{$name} na to nemá."))->outcome)->toBe(Outcome::Rejected);

    return $job;
}

it('volná slova o vymazaném i sloučeném zmizí ze vstupů příkazů dohod, nabídek, nákladů a Zápisníku', function () {
    [$a, $b] = Companies::two();
    $owner = domainInputsOwner($a);
    $from = Jobs::load($a, wordsAboutCustomer($a, $owner, 'Horákové', '+420777000222'))->customer_person_id;
    $into = Jobs::load($a, wordsAboutCustomer($a, $owner, 'Horákové', '+420777000111'))->customer_person_id;
    $theirOwn = domainInvocations($a);
    wordsAboutCustomer($a, $owner, 'Malému', '+420777000333');
    foreach ([
        new AgreeRule('tone', 'company', null, 'Piš stručně.', 'sentence'),
        new RecordCost(CostOrigin::Spoken, null, null, null, null, 90000, 'CZK', null, [], description: 'vrtačka'),
        new AddNotebookEntry('Nákup', 'silikon', null, null, null, 'conversation'),
    ] as $action) {
        expect(CompanyActions::run($a, $action, actor: $owner)->ok())->toBeTrue($action::class);
    }
    wordsAboutCustomer($b, domainInputsOwner($b), 'Horákové', '+420777000111');
    People::merge($a, $from, $into);
    $before = domainInvocations($a);
    $theirs = domainInvocations($b);

    $erased = CompanyActions::run($a, new ErasePerson($into), actor: Actor::tradesman($a->id, (string) Str::uuid7()));

    expect($erased->ok())->toBeTrue($erased->reason ?? '');
    $after = domainInvocations($a);
    $redacted = array_intersect_key($after, $theirOwn);
    expect(json_encode($redacted, JSON_UNESCAPED_UNICODE))->not->toContain('Horákové')
        ->and(array_diff_key($after, $theirOwn))->toBe(array_diff_key($before, $theirOwn))
        ->and(domainInvocations($b))->toBe($theirs)
        ->and(array_unique(array_column($redacted, 'type')))->toHaveCount(count(DOMAIN_INPUT_COMMANDS));
    foreach ($redacted as $id => $invocation) {
        $personal = array_flip($invocation['type']::personalInput());
        // Zbytek vstupu, výsledek i důvod zůstávají jako auditní stopa.
        expect(array_filter(array_intersect_key($invocation['input'], $personal), fn (mixed $value) => $value !== null))->toBe([], $invocation['type'])
            ->and([...$invocation, 'input' => array_diff_key($invocation['input'], $personal)])
            ->toBe([...$before[$id], 'input' => array_diff_key($before[$id]['input'], $personal)]);
    }
});
