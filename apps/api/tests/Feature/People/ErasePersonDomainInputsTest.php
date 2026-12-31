<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
 * | karta s víc dohodami (`AgreeRules`), zákazník jen v některé části | pole `null` |
 * | podepsaná dohoda (`AgreeSignedRule`): vložená dohoda a zpráva souhlasu | pole `null` |
 * | důvod odmítnutí nabídky u jeho zakázky | pole `null` |
 * | popis nákladu u jeho zakázky a jeho oprava, i nákladu, který k zakázce přešel později | pole `null` |
 * | popis a jeho opravy u nákladu, který od jeho zakázky mezitím přešel jinam, i opravy až po přesunu | pole `null` |
 * | seznam a text záznamu Zápisníku u jeho zakázky | pole `null` |
 * | nový příkaz k vymazanému, který neprojde dřív, než výmaz pozná (chybí podpis, cizí aktér, starší verze) | uloží se bez textu, opakování se stejným klíčem dopadne stejně |
 * | nový příkaz k vymazanému, který skončí `not_found` | uloží se bez textu, opakování je zase 404 |
 * | příkaz bez zákazníka k věci, která ve firmě není (`not_found`) | uloží se bez textu, opakování je zase 404 |
 * | dohoda firmy, náklad a záznam bez zakázky, jiný zákazník, jiná firma | beze změny |
 */

const DOMAIN_INPUT_COMMANDS = [AgreeRule::class, AgreeRules::class, AgreeSignedRule::class, DeclineQuote::class, RecordCost::class, CorrectCost::class, AddNotebookEntry::class];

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

/** Schválená karta, ke které příkaz nedostane platný podpis. */
function approvedByOwner(Company $company, Actor $owner): ApprovedCommand
{
    return new ApprovedCommand($company->id, (string) $owner->id, (string) Str::uuid7(), hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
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
    // Karta s víc dohodami (#2538): o zákazníkovi je až druhá část.
    $rules = new AgreeRules([new AgreeRule('free', 'company', null, 'Piš stručně.', 'sentence'), $rule('job', $job)], [0, 1], [], 'stará karta');
    // Neprovedené pokusy nesou text taky: neznámý druh dohody, dohoda bez podpisu a odmítnutí nabídky mimo portál.
    $approved = approvedByOwner($company, $owner);
    expect($run($rule('person', $customer, 'nesmysl'))->outcome)->toBe(Outcome::Rejected)
        ->and($run(AgreeSignedRule::fromApproved($approved, $rule('job', $job)))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($run($rules)->outcome)->toBe(Outcome::Rejected)
        ->and($run(AgreeSignedRule::fromApproved($approved, $rules))->outcome)->toBe(Outcome::RejectedSignature)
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
    // Zpráva souhlasu jméno nést nemusí, takže ji kontrola jména výš neuhlídá.
    $consents = fn (array $invocations) => array_column(array_column(array_filter($invocations, fn (array $invocation) => $invocation['type'] === AgreeSignedRule::class), 'input'), 'approvedMessage');
    expect($consents($theirOwn))->toHaveCount(4)->not->toContain(null)
        ->and($consents($redacted))->toBe([null, null, null, null]);
    foreach ($redacted as $id => $invocation) {
        $personal = array_flip($invocation['type']::personalInput());
        // Zbytek vstupu, výsledek i důvod zůstávají jako auditní stopa.
        expect(array_filter(array_intersect_key($invocation['input'], $personal), fn (mixed $value) => $value !== null))->toBe([], $invocation['type'])
            ->and([...$invocation, 'input' => array_diff_key($invocation['input'], $personal)])
            ->toBe([...$before[$id], 'input' => array_diff_key($before[$id]['input'], $personal)]);
    }
});

it('popis nákladu, který od zakázky vymazaného přešel jinam, zmizí ze vstupů taky', function () {
    [$a] = Companies::two();
    $owner = domainInputsOwner($a);
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $erased);
    $otherJob = Jobs::create($a, People::create($a, 'Petr Malý', '+420777000333'));
    $run = fn (Action $action) => CompanyActions::run($a, $action, actor: $owner);
    $cost = fn (?string $jobId, string $text) => CompanyActions::string($run(new RecordCost(CostOrigin::Spoken, null, $jobId, null, null, 50000, 'CZK', null, [], description: $text))->data['cost_id'] ?? null, 'Akce nevrátila ID nákladu.');
    $moved = $cost(null, 'cesta k Horákové');
    $cost($otherJob, 'beton pro Malého');
    foreach ([new CorrectCost($moved, 1, jobId: $job), new CorrectCost($moved, 2, description: 'dlažba Horákové'), new CorrectCost($moved, 3, jobId: $otherJob), new CorrectCost($moved, 4, description: 'obklad po Horákové')] as $action) {
        $result = $run($action);
        expect($result->ok())->toBeTrue($result->reason ?? '');
    }

    expect($run(new ErasePerson($erased))->ok())->toBeTrue()
        ->and(array_values(array_map(fn (array $invocation) => $invocation['input']['description'], domainInvocations($a))))->toBe([null, 'beton pro Malého', null, null, null, null]);
});

it('příkaz, který u vymazaného neprojde dřív, než výmaz pozná, se uloží bez textu a opakování dopadne stejně', function () {
    [$a] = Companies::two();
    $owner = domainInputsOwner($a);
    $quote = Quotes::create($a, '+420777000111');
    $job = Quotes::load($a, $quote)->job_id;
    $customer = Jobs::load($a, $job)->customer_person_id;
    $revision = Quotes::revision($a, $quote)->id;
    // Přijatou nabídku výmaz nechá, příkaz k ní tedy dál najde, čeho se týká.
    expect(Quotes::run($a, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    Quotes::setState($a, $quote, 'accepted');
    // Zákazník měl portál otevřený, když řemeslník jeho údaje vymazal.
    $links = app(PortalLinks::class);
    $token = $links->issue($owner, $job, $customer);
    $link = CompanyContext::run($a->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
    $approved = approvedByOwner($a, $owner);
    $attempts = [
        [AgreeSignedRule::fromApproved($approved, new AgreeRule('free', 'person', $customer, 'Horákové vykej.', 'sentence')), $owner, Outcome::RejectedSignature],
        [SetSignedPersonBillingDetails::fromApproved($approved, SetPersonBillingDetails::withoutSignature($customer, 'Horáková interiéry', new BusinessAddress('Lipová', '12', 'Kolín', '28002', 'CZ'), null, 'CZ7801011234', 1)), $owner, Outcome::RejectedSignature],
        [new DeclineQuote($quote, $revision, 'Horáková na to nemá.'), $owner, Outcome::Rejected],
        [new DeclineQuote($quote, $revision, 'Horáková na to nemá.', 99), $link, Outcome::Conflict],
    ];
    $inputs = fn () => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->whereIn('command_type', [AgreeSignedRule::class, SetSignedPersonBillingDetails::class, DeclineQuote::class])->orderBy('id')->pluck('input')->all());
    $try = function (string $key) use ($a, $attempts): void {
        foreach ($attempts as $i => [$action, $actor, $outcome]) {
            expect(CompanyActions::run($a, $action, "{$key}:{$i}", $actor)->outcome)->toBe($outcome, $action::class);
        }
    };

    // Dokud výmaz neproběhl, neprovedený příkaz si vstup nechá.
    $try('pred');
    expect(array_filter($inputs(), fn (string $input) => ! str_contains(json_encode(json_decode($input), JSON_UNESCAPED_UNICODE), 'Horákov')))->toBe([]);

    expect(CompanyActions::run($a, new ErasePerson($customer), actor: $owner)->ok())->toBeTrue();
    $try('po');
    $try('po');
    // Příkaz z doby před výmazem má vstup redigovaný výmazem a opakování ho pozná.
    $try('pred');

    expect(json_encode(array_map(fn (string $input) => json_decode($input), $inputs()), JSON_UNESCAPED_UNICODE))->not->toContain('Horákov')->not->toContain('Lipová')
        ->and($inputs())->toHaveCount(14);
});

it('důvod odmítnutí poslaný z otevřeného portálu k nabídce, kterou výmaz smazal, se uloží bez textu a opakování je zase 404', function () {
    [$a] = Companies::two();
    $owner = domainInputsOwner($a);
    $quote = Quotes::create($a, '+420777000111');
    expect(Quotes::run($a, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $job = Quotes::load($a, $quote)->job_id;
    $customer = Jobs::load($a, $job)->customer_person_id;
    $links = app(PortalLinks::class);
    $token = $links->issue($owner, $job, $customer);
    $link = CompanyContext::run($a->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
    $decline = new DeclineQuote($quote, Quotes::revision($a, $quote)->id, 'Horáková na to nemá.');
    expect(CompanyActions::run($a, new ErasePerson($customer), actor: $owner)->ok())->toBeTrue()
        ->and(CompanyActions::count($a, 'quotes'))->toBe(0);

    foreach (['první pokus', 'opakování'] as $attempt) {
        expect(fn () => CompanyActions::run($a, $decline, 'odmitnuti', $link))->toThrow(ModelNotFoundException::class);
    }

    expect(array_values(array_map(fn (array $invocation) => $invocation['input']['reason'], domainInvocations($a))))->toBe([null, null]);
});

it('příkaz k zakázce vymazaného, který skončí not_found, se uloží bez textu a opakování je zase 404', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $customer);
    $contact = fn (string $jobId) => new AddJobContact($jobId, (string) Str::uuid7(), 'švagr Horákové');
    $otherContact = $contact(Jobs::create($a, People::create($a, 'Petr Malý', '+420777000333')));
    $erasedContact = $contact($job);
    expect(CompanyActions::run($a, new ErasePerson($customer), actor: Actor::tradesman($a->id, (string) Str::uuid7()))->ok())->toBeTrue();

    foreach ([$erasedContact, $erasedContact, $otherContact] as $action) {
        expect(fn () => CompanyActions::run($a, $action, $action->jobId))->toThrow(ModelNotFoundException::class);
    }

    $notes = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', AddJobContact::class)->orderBy('id')->pluck('input')->all());
    expect(array_map(fn (string $input) => json_decode($input, true)['note'], $notes))->toBe([null, null, 'švagr Horákové']);
});

it('oprava nákladu a záznam k zakázce, které ve firmě nejsou, se uloží bez textu a opakování je zase 404', function () {
    [$a, $b] = Companies::two();
    $owner = domainInputsOwner($a);
    $foreignJob = Jobs::create($b, People::create($b, 'Jana Horáková', '+420777000111'));
    $attempts = [
        'naklad' => new CorrectCost((string) Str::uuid7(), 1, description: 'cesta k Horákové'),
        'zapisnik' => new AddNotebookEntry('Pro Horákovou', 'lepidlo pro Horákovou', null, null, $foreignJob, 'conversation'),
    ];

    foreach ($attempts as $key => $action) {
        foreach (['první pokus', 'opakování'] as $attempt) {
            expect(fn () => CompanyActions::run($a, $action, $key, $owner))->toThrow(ModelNotFoundException::class);
        }
    }

    $invocations = domainInvocations($a);
    expect($invocations)->toHaveCount(4)
        ->and(json_encode($invocations, JSON_UNESCAPED_UNICODE))->not->toContain('Horákov');
});
