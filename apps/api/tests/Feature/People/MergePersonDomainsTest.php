<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\JobContact;
use App\Domain\Memories\Memory;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Merge\MergeSteps;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Šev 1 (#1111): kroky sloučení lidí v doménách, které na člověka odkazují. Po sloučení patří
 * zakázky, kontakty zakázek, nabídnuté časy a paměť výslednému člověku, bez duplicit.
 */

function mergeDomains(Company $company, string $from, string $into): void
{
    $result = CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

/** @return list<array{job_id: string, person_id: string, note: string|null}> */
function mergeContacts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => JobContact::query()->orderBy('job_id')->orderBy('person_id')
        ->get(['job_id', 'person_id', 'note'])->map(fn (JobContact $contact) => $contact->only(['job_id', 'person_id', 'note']))->all());
}

it('zakázky sloučeného dostanou výsledného zákazníka a posunou verzi', function () {
    $scene = Appointments::scene();
    $into = People::create($scene->company, 'Jana Horáková', '+420602000111');
    $version = Jobs::load($scene->company, $scene->jobId)->version;

    mergeDomains($scene->company, $scene->customerId, $into);

    $job = Jobs::load($scene->company, $scene->jobId);
    expect($job->customer_person_id)->toBe($into)
        ->and($job->version)->toBe($version + 1);
});

it('kontakty zakázek přejdou bez duplicit, zakázky posunou verzi a časová osa sloučení ukáže', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $from = People::create($company, 'Jana H.', '+420602000111');
    $into = People::create($company, 'Jana Horáková', '+420602000222');
    $both = Jobs::create($company, $scene->customerId, 'Obě jako kontakt');
    $bare = Jobs::create($company, $scene->customerId, 'Výsledná bez poznámky');
    $only = Jobs::create($company, $scene->customerId, 'Jen sloučená');
    $own = Jobs::create($company, $into, 'Výsledná je zákaznicí');
    $untouched = Jobs::create($company, $scene->customerId, 'Bez kontaktů');
    foreach ([[$both, $from, 'předseda'], [$both, $into, 'paní Horáková'], [$bare, $from, 'předseda'], [$bare, $into, null], [$only, $from, 'klíče'], [$own, $from, null]] as [$job, $person, $note]) {
        expect(Jobs::run($company, new AddJobContact($job, $person, $note))->ok())->toBeTrue();
    }
    $versions = fn () => array_map(fn (string $job) => Jobs::load($company, $job)->version, [$both, $bare, $only, $own, $untouched]);
    $before = $versions();
    $eventsBefore = count(CompanyActions::events($company, 'job.contact_'));

    mergeDomains($company, $from, $into);

    $expected = [
        ['job_id' => $both, 'person_id' => $into, 'note' => 'paní Horáková'],
        ['job_id' => $bare, 'person_id' => $into, 'note' => 'předseda'],
        ['job_id' => $only, 'person_id' => $into, 'note' => 'klíče'],
    ];
    usort($expected, fn (array $a, array $b) => $a['job_id'] <=> $b['job_id']);
    $events = array_map(fn (array $event) => [$event['type'], $event['aggregate_id'], $event['payload']['person_id']], array_slice(CompanyActions::events($company, 'job.contact_'), $eventsBefore));
    expect(mergeContacts($company))->toBe($expected)
        ->and($versions())->toBe([$before[0] + 1, $before[1] + 1, $before[2] + 1, $before[3] + 1, $before[4]])
        ->and($events)->toEqualCanonicalizing([
            ['job.contact_removed', $both, $from],
            ['job.contact_removed', $bare, $from],
            ['job.contact_removed', $only, $from],
            ['job.contact_added', $only, $into],
            ['job.contact_removed', $own, $from],
        ]);
});

it('kontakt na zakázce sloučeného zákazníka zmizí, když je to výsledný člověk', function () {
    $scene = Appointments::scene();
    $into = People::create($scene->company, 'Jana Horáková', '+420602000111');
    expect(Jobs::run($scene->company, new AddJobContact($scene->jobId, $into, 'manželka'))->ok())->toBeTrue();

    mergeDomains($scene->company, $scene->customerId, $into);

    expect(mergeContacts($scene->company))->toBe([])
        ->and(Jobs::load($scene->company, $scene->jobId)->customer_person_id)->toBe($into);
});

it('nabídnuté časy a paměť o sloučeném patří výslednému člověku', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    $message = CompanyContext::run($company->id, fn () => (string) DB::table('room_messages')->value('id'));
    CompanyActions::run($company, new InsertRow('time_offers', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'person_id' => $scene->customerId, 'worker_user_id' => $scene->workerId,
        'message_id' => $message, 'kind' => 'survey', 'starts_at' => '2026-11-10 09:00:00+01', 'ends_at' => '2026-11-10 10:00:00+01',
        'offered_at' => '2026-11-09 10:00:00+01', 'hold_deadline' => '2026-11-09 12:00:00+01',
    ]));
    $original = Memories::id(Memories::remember($company, 'Zvonit jednou.', 'person', $scene->customerId));
    $memory = Memories::id(Memories::remember($company, 'Zvonit dvakrát, mají psa.', 'person', $scene->customerId, supersedes: $original));
    $forgotten = Memories::id(Memories::remember($company, 'Klíče jsou u sousedů.', 'person', $scene->customerId));
    Memories::forget($company, $forgotten);

    mergeDomains($company, $scene->customerId, $into);

    expect(CompanyContext::run($company->id, fn () => DB::table('time_offers')->pluck('person_id')->all()))->toBe([$into])
        ->and(CompanyContext::run($company->id, fn () => Memory::query()->whereIn('id', [$original, $memory, $forgotten])->pluck('person_id')->unique()->values()->all()))->toBe([$into]);
});

/** Verze dohod s rozsahem člověka, od nejstarší. */
function mergeRuleVersions(Company $company, string $personId): array
{
    return CompanyContext::run($company->id, fn () => DB::table('rule_versions')->where('scope_type', 'person')->where('scope_id', $personId)
        ->orderBy('id')->get(['id', 'rule_id', 'kind', 'params', 'canonical_sentence', 'origin', 'origin_ref', 'confirmed_by', 'supersedes_id', DB::raw('upper_inf(valid_during) as open')])
        ->map(fn (object $row) => (array) $row)->all());
}

it('dohody sloučeného se ukončí a vzniknou nové na výsledném s původem ve sloučení', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    $never = Rules::id(Rules::agree($company, 'never_initiate', 'person', $scene->customerId, 'Paní Horákové sama nepiš.', ['forbids' => true]));
    $older = Rules::id(Rules::agree($company, 'tone', 'person', $scene->customerId, 'Paní Horákové piš krátce.'));
    $tone = Rules::id(Rules::agree($company, 'tone', 'person', $scene->customerId, 'Paní Horákové vykej.', supersedes: $older));
    $ended = (string) Str::uuid7();
    CompanyActions::run($company, new InsertRow('rule_versions', [...Rules::row($company, Rules::identity($company, RuleState::Ended), 'tone', 'Paní Horákové posílej fotky.', '[2026-11-01 00:00:00+00,)', 'person', $scene->customerId), 'id' => $ended]));
    $before = collect(mergeRuleVersions($company, $scene->customerId))->keyBy('id');
    $ownTone = Rules::id(Rules::agree($company, 'tone', 'person', $into, 'Paní Horákové tykej.'));
    $merger = (string) Str::uuid7();

    expect(CompanyActions::run($company, new MergePersons($scene->customerId, $into), actor: Actor::tradesman($company->id, $merger))->ok())->toBeTrue();

    $merge = CompanyContext::run($company->id, fn () => (string) DB::table('person_merges')->value('id'));
    $old = mergeRuleVersions($company, $scene->customerId);
    $moved = array_values(array_filter(mergeRuleVersions($company, $into), fn (array $row) => $row['id'] !== $ownTone));
    expect(array_column($old, 'id'))->toBe([$never, $older, $tone, $ended])
        ->and(array_column($old, 'open'))->toBe([false, false, false, true])
        ->and(collect($old)->keyBy('id')->only([$older, $ended])->all())->toBe($before->only([$older, $ended])->all())
        ->and(array_map(fn (array $row) => array_intersect_key($row, array_flip(['kind', 'canonical_sentence', 'origin', 'origin_ref', 'confirmed_by', 'supersedes_id', 'open'])), $moved))->toBe([
            ['kind' => 'never_initiate', 'canonical_sentence' => 'Paní Horákové sama nepiš.', 'origin' => 'person_merge', 'origin_ref' => $merge, 'confirmed_by' => $merger, 'supersedes_id' => $never, 'open' => true],
            ['kind' => 'tone', 'canonical_sentence' => 'Paní Horákové vykej.', 'origin' => 'person_merge', 'origin_ref' => $merge, 'confirmed_by' => $merger, 'supersedes_id' => $tone, 'open' => true],
        ])
        ->and(json_decode($moved[0]['params'], true))->toBe(['forbids' => true])
        ->and(array_column($moved, 'rule_id'))->toBe([$old[0]['rule_id'], $old[2]['rule_id']])
        ->and(collect(mergeRuleVersions($company, $into))->firstWhere('id', $ownTone)['open'])->toBeTrue();
});

it('dvě vynucené dohody stejného druhu s jiným nastavením sloučení odmítnou a nic se nezmění', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    Rules::agree($company, 'never_initiate', 'person', $scene->customerId, 'Paní H. sama nepiš.', ['forbids' => true]);
    Rules::agree($company, 'never_initiate', 'person', $into, 'Paní Horákové klidně piš.', ['forbids' => false]);
    $before = [mergeRuleVersions($company, $scene->customerId), mergeRuleVersions($company, $into)];

    $result = CompanyActions::run($company, new MergePersons($scene->customerId, $into), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->rejectionCode(''))->toBe('merge_rule_conflict')
        ->and($result->reason)->toBe('Oba mají vlastní dohodu stejného druhu s jiným nastavením. Uprav jednu tak, ať jsou stejné, a slouč znovu.')
        ->and($result->data['kind'])->toBe('never_initiate')
        ->and([mergeRuleVersions($company, $scene->customerId), mergeRuleVersions($company, $into)])->toBe($before)
        ->and(People::count($company, 'person_merges'))->toBe(0)
        ->and(Jobs::load($company, $scene->jobId)->customer_person_id)->toBe($scene->customerId);
});

it('shodná vynucená dohoda obou není konflikt: verze sloučeného skončí a platí dohoda výsledného', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    $from = Rules::id(Rules::agree($company, 'never_initiate', 'person', $scene->customerId, 'Paní H. sama nepiš.', ['forbids' => true]));
    $own = Rules::id(Rules::agree($company, 'never_initiate', 'person', $into, 'Paní Horákové sama nepiš.', ['forbids' => true]));

    mergeDomains($company, $scene->customerId, $into);

    expect(array_map(fn (array $row) => [$row['id'], $row['open']], mergeRuleVersions($company, $scene->customerId)))->toBe([[$from, false]])
        ->and(array_map(fn (array $row) => [$row['id'], $row['open']], mergeRuleVersions($company, $into)))->toBe([[$own, true]])
        ->and(Rules::inEffect($company, 'never_initiate', Rules::customer($into))?->sentence)->toBe('Paní Horákové sama nepiš.');
});

it('verze, kterou mezitím ukončil jiný zápis, sloučení odmítne a nespadne', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    Rules::agree($company, 'tone', 'person', $scene->customerId, 'Paní Horákové vykej.');
    app()->instance(MergeSteps::class, new MergeSteps([new class implements MergeStep
    {
        public function name(): string
        {
            return 'stale_rules';
        }

        public function merge(ActionContext $context, Person $from, Person $into): void
        {
            $version = RuleVersion::query()->where('scope_id', $from->id)->sole();
            DB::update("update rule_versions set valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 second', '[)') where id = ?", [$version->id]);
            $merge = PersonMerge::query()->where('from_person_id', $from->id)->sole();
            RuleRecords::move($context, $version, RuleDraft::movedTo($version, $into->id, RuleOrigin::PersonMerge, $merge->id));
        }
    }]));

    $result = CompanyActions::run($company, new MergePersons($scene->customerId, $into), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->rejectionCode(''))->toBe('rule_version_not_current')
        ->and(People::count($company, 'person_merges'))->toBe(0);
});
