<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules\AgreementCards;

/*
 * Šev 1 (#1570, zakladatel 23. 12. 2026 k viditelným textům přepsané zakázky: „Ano, v samostatném dílu (Doporučeno)“):
 * zakázka přepsaná před výmazem na jiného zákazníka (`ChangeJobCustomer`).
 *
 * | Text u přepsané zakázky | Po výmazu původního zákazníka |
 * |---|---|
 * | název, adresa, zápis poptávky, poznámka ke kontaktní osobě a popis nákladu z doby vymazaného | vyprázdněné, název neutrální |
 * | záznam Zápisníku a dohoda z doby vymazaného | smazané, platná dohoda skončí |
 * | dohoda z karty založené v době vymazaného, kterou řemeslník schválil až po přepsání | smazaná |
 * | dohoda z karty jiného zákazníka, kterou řemeslník schválil v době vymazaného | beze změny |
 * | paměť k zakázce z doby vymazaného; její oprava pro nového zákazníka | smazaná i ze vstupu; zůstane odpojená |
 * | cokoli z toho napsané nebo přepsané pro jiného zákazníka, před ním i po něm | beze změny |
 * | dohoda jiného zákazníka, kterou vymazaný nahradil svou | smazaná celá, rozhoduje poslední verze |
 * | zakázka, její stav a zákazník, náklad s částkou | zůstanou |
 * | jiná firma | beze změny |
 *
 * Výmaz současného zákazníka vyprázdní celou jeho zakázku, i texty z doby předchozího („Ano, nechat (Doporučeno)“).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    [$this->company, $this->other] = Companies::two();
    $this->actors = [];
    foreach ([$this->company, $this->other] as $company) {
        $member = Companies::user();
        Companies::addMember($company, $member);
        $this->actors[$company->id] = Actor::tradesman($company->id, (string) $member->id);
    }
    $this->ok = function (Action $action, ?Company $company = null): array {
        $company ??= $this->company;
        $result = CompanyActions::run($company, $action, actor: $this->actors[$company->id]);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $this->move = fn (string $job, string $customer, ?Company $company = null) => ($this->ok)(new ChangeJobCustomer($job, $customer, Jobs::load($company ?? $this->company, $job)->version), $company);
    $this->erase = fn (string $person) => ($this->ok)(new ErasePerson($person));

    /** Napíše k zakázce všechny její viditelné texty se jménem `$name`; vrátí ID dohody a nákladu. */
    $this->write = function (string $job, string $name, ?Company $company = null): array {
        static $contacts = 0;
        $company ??= $this->company;
        $contact = People::create($company, 'Soused', '+420606'.str_pad((string) ++$contacts, 6, '0', STR_PAD_LEFT));
        ($this->ok)(new RenameJob($job, "Koupelna {$name}", Jobs::load($company, $job)->version), $company);
        foreach ([
            new SetJobSite($job, "{$name}, Dlouhá 3", offeredPlaceIds: ['misto-1']),
            new KeepEnquiryBrief($job, "{$name} chce kuchyň.", "{$name} pošle fotky.", BriefSide::Customer),
            new KeepEnquiryBrief($job, "{$name} smlouvá.", '', BriefSide::Company),
            new AddJobContact($job, $contact, "zná {$name}"),
            new AddNotebookEntry('Nákup', "lepidlo pro {$name}", null, null, $job, 'conversation'),
        ] as $action) {
            ($this->ok)($action, $company);
        }

        return [
            'rule' => ($this->ok)(new AgreeRule('free', 'job', $job, "{$name} vykej.", 'sentence', []), $company)['rule_version_id'],
            'cost' => ($this->ok)(new RecordCost(CostOrigin::Spoken, null, $job, null, null, 50000, 'CZK', null, [], description: "cesta k {$name}"), $company)['cost_id'],
        ];
    };

    /** Všechny viditelné texty zakázky; prázdné se vynechají. */
    $this->texts = fn (string $job, ?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, function () use ($job): array {
        $row = DB::table('jobs')->where('id', $job)->first();
        $of = fn (string $table, string $column, string $key = 'job_id'): array => DB::table($table)->where($key, $job)->whereNotNull($column)->orderBy('id')->pluck($column)->all();

        return [
            'title' => $row->title, 'site' => $row->job_site_address, 'place' => $row->job_site_place_id, 'offered' => $row->job_site_offered_place_ids,
            'about' => $of('enquiry_briefs', 'about'), 'contacts' => $of('job_contacts', 'note'), 'notebook' => $of('notebook_entries', 'text'),
            'rules' => $of('rule_versions', 'canonical_sentence', 'scope_id'), 'costs' => $of('costs', 'description'),
        ];
    });
    $this->empty = ['title' => Job::ERASED_TITLE, 'site' => null, 'place' => null, 'offered' => null, 'about' => [], 'contacts' => [], 'notebook' => [], 'rules' => [], 'costs' => []];

    $this->erased = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->next = People::create($this->company, 'Petr Malý', '+420777000333');
});

it('texty, které vznikly pro vymazaného a nikdo je nepřepsal, z přepsané zakázky zmizí; zakázka zůstane', function () {
    $job = Jobs::create($this->company, $this->erased);
    $cost = ($this->write)($job, 'Horákové')['cost'];
    ($this->move)($job, $this->next);
    $foreignJob = Jobs::create($this->other, People::create($this->other, 'Jana Horáková', '+420777000111'));
    ($this->write)($foreignJob, 'Horákové', $this->other);
    ($this->move)($foreignJob, People::create($this->other, 'Petr Malý', '+420777000333'), $this->other);
    $foreign = ($this->texts)($foreignJob, $this->other);
    $before = Jobs::load($this->company, $job);
    expect(($this->texts)($job)['site'])->toBe('Horákové, Dlouhá 3');

    ($this->erase)($this->erased);

    $after = Jobs::load($this->company, $job);
    expect(($this->texts)($job))->toBe($this->empty)
        ->and($after->only(['status', 'customer_person_id', 'close_reason']))->toBe(['status' => JobStatus::Enquiry, 'customer_person_id' => $this->next, 'close_reason' => null])
        ->and($after->version)->toBe($before->version + 1)
        ->and(CompanyContext::run($this->company->id, fn () => (array) DB::table('costs')->where('id', $cost)->first(['total', 'job_id', 'version'])))->toBe(['total' => 50000, 'job_id' => $job, 'version' => 2])
        ->and(CompanyActions::events($this->company, 'rule.ended'))->toHaveCount(1)
        ->and(($this->texts)($foreignJob, $this->other))->toBe($foreign);
});

it('název a adresa ze založení zakázky zmizí taky, i když je od té doby nikdo neměnil', function () {
    $job = Jobs::create($this->company, $this->erased, 'Plot Horákové', 'Horáková, Krátká 1');
    ($this->move)($job, $this->next);

    ($this->erase)($this->erased);

    expect(($this->texts)($job))->toBe($this->empty);
});

it('co někdo napsal nebo přepsal až pro nového zákazníka, zůstane, a zmizí jen zbytek z doby vymazaného', function () {
    $job = Jobs::create($this->company, $this->erased);
    $hers = ($this->write)($job, 'Horákové');
    ($this->move)($job, $this->next);
    ($this->ok)(new CorrectCost($hers['cost'], 1, description: 'spára Malého'));
    ($this->ok)(new AgreeRule('free', 'job', $job, 'Malému tykej.', 'sentence', [], supersedes: $hers['rule']));
    ($this->write)($job, 'Malému');

    ($this->erase)($this->erased);

    expect(($this->texts)($job))->toBe([
        'title' => 'Koupelna Malému', 'site' => 'Malému, Dlouhá 3', 'place' => null, 'offered' => '["misto-1"]',
        'about' => ['Malému chce kuchyň.', 'Malému smlouvá.'], 'contacts' => ['zná Malému'], 'notebook' => ['lepidlo pro Malému'],
        // Starší znění nahrazené dohody drží novější verze; dohoda zůstane celá.
        'rules' => ['Horákové vykej.', 'Malému tykej.', 'Malému vykej.'], 'costs' => ['spára Malého', 'cesta k Malému'],
    ])->and(CompanyActions::events($this->company, 'rule.ended'))->toBe([]);
});

it('u nákladu, kterému nový zákazník změnil jen částku, popis z doby vymazaného zmizí; náklad, který přišel až potom, zůstane', function () {
    $job = Jobs::create($this->company, $this->erased);
    $otherJob = Jobs::create($this->company, $this->next);
    $cost = ($this->write)($job, 'Horákové')['cost'];
    $came = ($this->ok)(new RecordCost(CostOrigin::Spoken, null, $otherJob, null, null, 50000, 'CZK', null, [], description: 'beton Malého'))['cost_id'];
    ($this->move)($job, $this->next);
    ($this->ok)(new CorrectCost($cost, 1, total: 60000));
    ($this->ok)(new CorrectCost($came, 1, jobId: $job));

    ($this->erase)($this->erased);

    expect(($this->texts)($job)['costs'])->toBe(['beton Malého']);
});

it('ověření adresy pro nového zákazníka její text nemění, takže adresa z doby vymazaného zmizí', function () {
    $job = Jobs::create($this->company, $this->erased);
    ($this->write)($job, 'Horákové');
    ($this->move)($job, $this->next);
    ($this->ok)(new SetJobSite($job, null, 'misto-1'));
    expect(($this->texts)($job)['place'])->toBe('misto-1');

    ($this->erase)($this->erased);

    expect(($this->texts)($job))->toBe($this->empty);
});

it('texty z doby před vymazaným zůstanou, když se zakázka vrátila předchozímu zákazníkovi', function () {
    $job = Jobs::create($this->company, $this->next);
    ($this->write)($job, 'Malému');
    $before = ($this->texts)($job);
    ($this->move)($job, $this->erased);
    ($this->ok)(new AddNotebookEntry('Nákup', 'dřez pro Horákovou', null, null, $job, 'conversation'));
    ($this->move)($job, $this->next);
    $version = Jobs::load($this->company, $job)->version;

    ($this->erase)($this->erased);

    expect(($this->texts)($job))->toBe($before)
        ->and(Jobs::load($this->company, $job)->version)->toBe($version);
});

it('dohoda jiného zákazníka, kterou vymazaný nahradil svou, zmizí celá; dohoda, kterou nenahradil, zůstane', function () {
    $job = Jobs::create($this->company, $this->next);
    $agree = fn (string $sentence, ?string $supersedes = null): string => ($this->ok)(new AgreeRule('free', 'job', $job, $sentence, 'sentence', [], supersedes: $supersedes))['rule_version_id'];
    $replaced = $agree('Malému tykej.');
    $agree('Malému volej ráno.');
    ($this->move)($job, $this->erased);
    $agree('Horákové vykej.', $replaced);
    ($this->move)($job, $this->next);

    ($this->erase)($this->erased);

    expect(($this->texts)($job)['rules'])->toBe(['Malému volej ráno.'])
        ->and(CompanyActions::events($this->company, 'rule.ended'))->toHaveCount(1);
});

it('texty z doby člověka sloučeného do vymazaného zmizí taky', function () {
    $merged = People::create($this->company, 'J. Horáková', '+420777000222');
    $job = Jobs::create($this->company, $merged);
    ($this->write)($job, 'Horákové');
    ($this->move)($job, $this->next);
    People::merge($this->company, $merged, $this->erased);

    ($this->erase)($this->erased);

    expect(($this->texts)($job))->toBe($this->empty);
});

it('výmaz nového zákazníka vyprázdní celou jeho zakázku, i texty z doby původního', function () {
    $job = Jobs::create($this->company, $this->erased);
    ($this->write)($job, 'Horákové');
    ($this->move)($job, $this->next);

    ($this->erase)($this->next);

    expect(($this->texts)($job))->toBe($this->empty)
        ->and(Jobs::load($this->company, $job)->status)->toBe(JobStatus::Lost);
});

it('dohoda z karty patří tomu, za koho karta vznikla, ne tomu, komu zakázka patřila při schválení', function () {
    $user = (string) $this->actors[$this->company->id]->id;
    $job = Jobs::create($this->company, $this->next);
    $card = fn (string $sentence): string => Proposals::id(Proposals::raise($this->company, 'approval', [
        'command' => ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'free', 'scope_type' => 'job', 'scope_id' => $job, 'sentence' => $sentence]],
    ], $user, subjectType: 'conversation'));
    $approve = function (string $card) use ($user): void {
        expect(Proposals::answer($this->company, $user, $card, AgreementCards::approval($this->company, $card))->ok())->toBeTrue();
        app(EventConsumers::class)->run();
    };
    $earlier = $card('Malému tykej.');
    ($this->move)($job, $this->erased);
    $approve($earlier);
    $hers = $card('Horákové vykej.');
    ($this->move)($job, $this->next);
    $approve($hers);
    $approve($card('Malému volej ráno.'));
    expect(($this->texts)($job)['rules'])->toBe(['Malému tykej.', 'Horákové vykej.', 'Malému volej ráno.']);

    ($this->erase)($this->erased);

    $inputs = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', AgreeRules::class)->orderBy('id')->pluck('input')->all());
    expect(($this->texts)($job)['rules'])->toBe(['Malému tykej.', 'Malému volej ráno.'])
        ->and(array_map(fn (string $input) => json_decode($input, true)['parts'][0]['canonicalSentence'] ?? null, $inputs))->toBe(['Malému tykej.', null, 'Malému volej ráno.'])
        ->and(CompanyActions::events($this->company, 'rule.ended'))->toHaveCount(1);
});

it('paměť k přepsané zakázce z doby vymazaného zmizí i ze vstupu příkazu, paměť jiného zákazníka a oprava pro něj zůstanou', function () {
    $job = Jobs::create($this->company, $this->next);
    $remember = fn (string $text, ?string $supersedes = null): string => Memories::id(Memories::remember($this->company, $text, 'job', $job, supersedes: $supersedes));
    $earlier = $remember('Malý má klíče u sousedky.');
    ($this->move)($job, $this->erased);
    $remember('Horáková je doma až po páté.');
    $corrected = $remember('Horáková parkuje na dvoře.');
    ($this->move)($job, $this->next);
    $correction = $remember('Malý parkuje před domem.', $corrected);
    $later = $remember('Malý má psa.');

    ($this->erase)($this->erased);

    $inputs = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', RememberMemory::class)->orderBy('id')->pluck('input')->all());
    expect(array_column(Memories::all($this->company), 'text', 'id'))->toBe([
        $earlier => 'Malý má klíče u sousedky.', $correction => 'Malý parkuje před domem.', $later => 'Malý má psa.',
    ])->and(Memories::stored($this->company, $correction)['supersedes_id'])->toBeNull()
        ->and(array_map(fn (string $input) => json_decode($input, true)['text'] ?? null, $inputs))
        ->toBe(['Malý má klíče u sousedky.', null, null, 'Malý parkuje před domem.', 'Malý má psa.']);
});
