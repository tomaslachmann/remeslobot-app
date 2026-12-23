<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Dokumenty při výmazu a sloučení lidí (#2297), šev 1: `ErasePerson` a `MergePersons`. Zámek dokumentu zapíše až podpis
 * (#2289), tady ho nastaví přímý příkaz SQL.
 *
 * | Dokument | Po výmazu člověka |
 * |---|---|
 * | nezamčený na něm, na sloučeném do něj nebo u jeho zakázky, i zahozený | smazaný se všemi verzemi, ve vstupech příkazů není název ani text |
 * | zamčený | beze změny i s verzemi, ze vstupů příkazů název a text zmizí |
 * | u zakázky, která přešla na jiného zákazníka, poslední verze je psaná pro vymazaného, i zahozený | smazaný celý |
 * | takový, ale po přesunu upravený | zůstanou jen verze psané po přesunu a text ve vstupech z té doby |
 * | jiného zákazníka nebo firmy | beze změny |
 * | příkaz odmítnutý dřív, než se na vymazaného dostane (obě vazby, cizí aktér) | název ani text se do vstupu neuloží |
 * | úprava nebo založení po výmazu | 404 nebo `person_erased`, název ani text se do vstupu neuloží |
 *
 * | Dokument | Po sloučení lidí |
 * |---|---|
 * | nezamčený na sloučeném, i zahozený | patří výslednému a má další verzi agregátu, stará úprava je konflikt |
 * | zamčený na sloučeném | patří výslednému, jinak beze změny |
 * | u zakázky, jiného člověka, jiné firmy | beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek');
    $this->customer = People::create($this->company, 'Jana Horáková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna');
    $this->run = fn (Action $action, ?string $key = null, ?Company $company = null): Result => CompanyActions::run(
        $company ?? $this->company, $action, $key, Actor::tradesman(($company ?? $this->company)->id, '0190a000-0000-7000-8000-000000000001'),
    );
    $this->blocks = fn (string $name): array => [['type' => 'paragraph', 'slots' => ['text' => "Záruka pro {$name}."]]];
    /** Dokument se dvěma verzemi, obě jmenují zákazníka `$name`. */
    $this->paper = function (?string $jobId, ?string $personId, string $name = 'Horákovou', ?Company $company = null): string {
        $id = CompanyActions::string(($this->run)(new CreatePaper($jobId, $personId, "List pro {$name}", ($this->blocks)($name)), company: $company)->data['paper_id'] ?? null, 'Dokument nevznikl.');
        expect(($this->run)(new EditPaper($id, 1, "Záruka pro {$name}", ($this->blocks)("{$name} a rodinu")), company: $company)->ok())->toBeTrue();

        return $id;
    };
    $this->lock = fn (string $id) => CompanyActions::run($this->company, new RunStatement('update papers set locked_at = now() where id = ?', [$id]));
    $this->rows = fn (string $table, ?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => DB::table($table)->orderBy('id')->get()->keyBy('id')->map(fn (object $row) => (array) $row)->all());
    /** Dokumenty, verze a vstupy příkazů nad dokumenty tak, jak jsou v databázi. */
    $this->state = fn (?Company $company = null): array => [
        'papers' => ($this->rows)('papers', $company),
        'versions' => ($this->rows)('paper_versions', $company),
        'inputs' => array_filter(($this->rows)('action_invocations', $company), fn (array $row) => in_array($row['command_type'], [CreatePaper::class, EditPaper::class], true)),
    ];
    $this->versionsOf = fn (string $id): array => CompanyContext::run($this->company->id, fn () => PaperVersion::query()->where('paper_id', $id)->orderBy('number')->get()->all());
    $this->text = fn (array $rows): string => implode("\n", array_map(fn (array $row) => (string) json_encode(array_map(fn (mixed $value) => is_string($value) ? json_decode($value, true) ?? $value : $value, $row), JSON_UNESCAPED_UNICODE), $rows));
    $this->moveJob = function (string $to): void {
        expect(($this->run)(new ChangeJobCustomer($this->job, $to, Jobs::load($this->company, $this->job)->version))->ok())->toBeTrue();
    };
});

it('výmaz smaže nezamčené dokumenty člověka, sloučeného i jeho zakázek se všemi verzemi a text ze vstupů příkazů', function () {
    $merged = People::create($this->company, 'Jana H.', '+420602555999');
    $papers = [
        ($this->paper)($this->job, null), ($this->paper)(null, $this->customer), ($this->paper)(null, $merged),
        ($this->paper)(Jobs::create($this->company, $merged, 'Kuchyně'), null), $discarded = ($this->paper)(null, $this->customer),
    ];
    ($this->run)(new DiscardPaper($discarded, 2));
    // Odmítnuté pokusy nesou text taky: zahozený dokument a neplatný obsah.
    expect(($this->run)(new EditPaper($discarded, 3, 'Horáková znovu'))->outcome)->toBe(Outcome::Rejected)
        ->and(($this->run)(new CreatePaper($this->job, null, 'Pro Horákovou', []))->outcome)->toBe(Outcome::Rejected)
        ->and(($this->run)(new CreatePaper(null, strtoupper($this->customer), 'Pro Horákovou', []))->outcome)->toBe(Outcome::Rejected);
    People::merge($this->company, $merged, $this->customer);
    $before = ($this->state)();
    expect($before['papers'])->toHaveCount(5)->and($before['versions'])->toHaveCount(10)->and($before['inputs'])->toHaveCount(13);

    expect(($this->run)(new ErasePerson($this->customer))->data['erased'] ?? null)->toBeTrue();

    $after = ($this->state)();
    expect($after['papers'])->toBe([])->and($after['versions'])->toBe([])->and($after['inputs'])->toHaveCount(13);
    foreach ($after['inputs'] as $id => $row) {
        $input = json_decode($row['input'], true);
        $original = json_decode($before['inputs'][$id]['input'], true);
        // ID, verze, výsledek i důvod zůstávají jako auditní stopa.
        expect($input)->toBe([...$original, 'title' => null, 'blocks' => null])
            ->and([$row['outcome'], $row['result'], $row['reason']])->toBe([$before['inputs'][$id]['outcome'], $before['inputs'][$id]['result'], $before['inputs'][$id]['reason']]);
    }
    foreach ($papers as $id) {
        expect(fn () => CompanyContext::run($this->company->id, fn () => Papers::find($id)))->toThrow(ModelNotFoundException::class);
    }
});

it('zamčený dokument výmaz nezmění ani ve verzích, ze vstupů příkazů text zmizí', function (bool $onJob) {
    $id = $onJob ? ($this->paper)($this->job, null) : ($this->paper)(null, $this->customer);
    ($this->lock)($id);
    $before = ($this->state)();

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue();

    $after = ($this->state)();
    expect($after['papers'])->toBe($before['papers'])
        ->and($after['versions'])->toBe($before['versions'])->toHaveCount(2)
        ->and(($this->text)($after['inputs']))->not->toContain('Horák')
        ->and(($this->run)(new EditPaper($id, 2, 'Horáková'))->data['code'] ?? null)->toBe('person_erased')
        ->and(($this->text)(($this->state)()['inputs']))->not->toContain('Horák');
})->with(['u zakázky' => [true], 'na člověku' => [false]]);

it('dokument jiného zákazníka a jiné firmy výmaz nezmění', function () {
    $other = People::create($this->company, 'Petr Malý', '+420602555333');
    ($this->paper)(null, $other, 'Malého');
    ($this->paper)(Jobs::create($this->company, $other, 'Terasa'), null, 'Malého');
    $foreign = Companies::create('Novák');
    $foreignCustomer = People::create($foreign, 'Jana Horáková', '+420602555111');
    ($this->paper)(null, $foreignCustomer, company: $foreign);
    ($this->paper)(Jobs::create($foreign, $foreignCustomer, 'Koupelna'), null, company: $foreign);
    $before = [($this->state)(), ($this->state)($foreign)];
    ($this->paper)($this->job, null);

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue();

    $after = ($this->state)();
    expect($after['papers'])->toBe($before[0]['papers'])
        ->and($after['versions'])->toBe($before[0]['versions'])
        ->and(array_intersect_key($after['inputs'], $before[0]['inputs']))->toBe($before[0]['inputs'])
        ->and(($this->state)($foreign))->toBe($before[1])
        ->and(fn () => ($this->run)(new ErasePerson($this->customer), company: $foreign))->toThrow(ModelNotFoundException::class)
        ->and(($this->state)($foreign))->toBe($before[1]);
});

it('dokumentu zakázky, která přešla na jiného zákazníka, zůstanou jen verze psané po přesunu', function () {
    $other = People::create($this->company, 'Petr Malý', '+420602555333');
    $id = ($this->paper)($this->job, null);
    // Neprovedené založení dokument nemá, pozná se jen podle zakázky a období.
    expect(($this->run)(new CreatePaper($this->job, null, 'Pro Horákovou', []))->outcome)->toBe(Outcome::Rejected);
    ($this->moveJob)($other);
    expect(($this->run)(new EditPaper($id, 2, 'Záruka pro Malého', ($this->blocks)('Malého')))->ok())->toBeTrue()
        ->and(($this->run)(new CreatePaper($this->job, null, 'Pro Malého', []))->outcome)->toBe(Outcome::Rejected);
    $latest = array_last(($this->versionsOf)($id));

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue();

    $versions = ($this->versionsOf)($id);
    expect($versions)->toHaveCount(1)
        ->and($versions[0]->getAttributes())->toBe($latest->getAttributes())
        ->and(CompanyContext::run($this->company->id, fn () => Papers::find($id))->only(['title', 'version']))->toBe(['title' => 'Záruka pro Malého', 'version' => 3])
        ->and(($this->text)(($this->state)()['versions']))->not->toContain('Horák')
        ->and(($this->text)(($this->state)()['inputs']))->not->toContain('Horák')->toContain('Záruka pro Malého')->toContain('Pro Malého')
        ->and(CompanyActions::events($this->company, 'paper.edited'))->toHaveCount(2);
    // Dokument jde dál upravit.
    expect(($this->run)(new EditPaper($id, 3, 'Záruční list'))->data)->toMatchArray(['number' => 4, 'version' => 4]);
});

it('dokument psaný pro vymazaného u zakázky, která přešla na jiného zákazníka, se smaže celý i s jeho jménem v textu', function () {
    ($this->paper)($this->job, null);
    ($this->moveJob)(People::create($this->company, 'Petr Malý', '+420602555333'));
    expect(($this->text)(($this->state)()['versions']))->toContain('Záruka pro Horákovou a rodinu.');

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue();

    $after = ($this->state)();
    expect($after['papers'])->toBe([])->and($after['versions'])->toBe([])
        ->and($after['inputs'])->toHaveCount(2)
        ->and(($this->text)($after['inputs']))->not->toContain('Horák');
});

it('snímek sloučeného najde výmaz výsledného i v dokumentu zakázky, která mezitím přešla jinam', function () {
    $merged = People::create($this->company, 'Jana H.', '+420602555999');
    $other = People::create($this->company, 'Petr Malý', '+420602555333');
    $this->job = Jobs::create($this->company, $merged, 'Kuchyně');
    $id = ($this->paper)($this->job, null, 'zákazníka');
    ($this->moveJob)($other);
    expect(($this->run)(new EditPaper($id, 2, 'Záruka pro Malého'))->ok())->toBeTrue();
    People::merge($this->company, $merged, $this->customer);

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue()
        ->and(array_map(fn (PaperVersion $version) => [$version->number, $version->parties['customer']['person_id']], ($this->versionsOf)($id)))->toBe([[3, $other]]);
});

it('dokument zakázky, která na vymazaného přešla až po poslední verzi, se smaže', function () {
    $this->job = Jobs::create($this->company, People::create($this->company, 'Petr Malý', '+420602555333'), 'Terasa');
    $id = ($this->paper)($this->job, null);
    ($this->moveJob)($this->customer);

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue()
        ->and(($this->versionsOf)($id))->toBe([])
        ->and(($this->state)()['papers'])->toBe([]);
});

it('zahozený dokument zakázky, která přešla na jiného zákazníka, se smaže a zamčený zůstane', function () {
    $discarded = ($this->paper)($this->job, null);
    $locked = ($this->paper)($this->job, null);
    ($this->run)(new DiscardPaper($discarded, 2));
    ($this->lock)($locked);
    ($this->moveJob)(People::create($this->company, 'Petr Malý', '+420602555333'));
    expect(($this->run)(new EditPaper($locked, 2, 'Záruka pro Malého'))->ok())->toBeFalse();

    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue()
        ->and(($this->versionsOf)($discarded))->toBe([])
        ->and(($this->versionsOf)($locked))->toHaveCount(2)
        ->and(array_keys(($this->state)()['papers']))->toBe([$locked])
        ->and(($this->text)(($this->state)()['inputs']))->not->toContain('Horák')->toContain('Záruka pro Malého');
});

it('úprava dokumentu, který výmaz smazal, je 404 a text neuloží; opakování dopadne stejně', function () {
    $id = ($this->paper)($this->job, null);
    $edit = new EditPaper($id, 2, 'Horáková podruhé', ($this->blocks)('Horákovou'));
    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue();

    expect(fn () => ($this->run)($edit, 'uprava'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => ($this->run)($edit, 'uprava'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => ($this->run)(new EditPaper((string) Str::uuid7(), 2), 'uprava'))->toThrow(IdempotencyKeyConflict::class)
        ->and(($this->run)(new CreatePaper($this->job, null, 'Pro Horákovou', ($this->blocks)('Horákovou')))->data['code'] ?? null)->toBe('person_erased')
        ->and(($this->state)()['inputs'])->toHaveCount(5)
        ->and(($this->text)(($this->state)()['inputs']))->not->toContain('Horák');
});

it('příkaz k vymazanému, který se odmítne ještě před ním, text neuloží', function () {
    $locked = ($this->paper)($this->job, null);
    ($this->lock)($locked);
    $gone = ($this->paper)(null, $this->customer);
    $other = People::create($this->company, 'Petr Malý', '+420602555333');
    $otherJob = Jobs::create($this->company, $other, 'Terasa');
    expect(($this->run)(new ErasePerson($this->customer))->ok())->toBeTrue();
    $create = fn (?string $jobId, ?string $personId, string $name) => new CreatePaper($jobId, $personId, "Pro {$name}", ($this->blocks)($name));

    // Obě vazby najednou: vymazaný je zákazník zakázky, nebo člověk.
    expect(($this->run)($create($this->job, $other, 'Horákovou'))->ok())->toBeFalse()
        ->and(($this->run)($create($otherJob, $this->customer, 'Horákovou'))->ok())->toBeFalse();
    // Bára za někoho, kdo ve firmě není: odmítne ji už jádro příkazů.
    $stranger = Actor::assistantFor($this->company->id, (string) Str::uuid7());
    foreach ([$create($this->job, null, 'Horákovou'), $create(null, $this->customer, 'Horákovou'), new EditPaper($locked, 2, 'Horáková'), new EditPaper($gone, 2, 'Horáková')] as $action) {
        expect(CompanyActions::run($this->company, $action, actor: $stranger)->ok())->toBeFalse();
    }
    expect(($this->state)()['inputs'])->toHaveCount(10)
        ->and(($this->text)(($this->state)()['inputs']))->not->toContain('Horák');

    // Text o jiném zákazníkovi v odmítnutém příkazu zůstane.
    expect(($this->run)($create($otherJob, $other, 'Malého'))->data['code'] ?? null)->toBe('owner_required')
        ->and(CompanyActions::run($this->company, $create($otherJob, null, 'Malého'), actor: $stranger)->ok())->toBeFalse()
        ->and(substr_count(($this->text)(($this->state)()['inputs']), 'Záruka pro Malého'))->toBe(2);
});

it('sloučení převede dokumenty sloučeného na výsledného, zamčenému změní jen zařazení', function () {
    $from = People::create($this->company, 'Jana H.', '+420602555999');
    $open = ($this->paper)(null, $from);
    $discarded = ($this->paper)(null, $from);
    ($this->run)(new DiscardPaper($discarded, 2));
    $locked = ($this->paper)(null, $from);
    ($this->lock)($locked);
    $onJob = ($this->paper)(Jobs::create($this->company, $from, 'Kuchyně'), null);
    $theirs = ($this->paper)(null, $this->customer);
    $foreign = Companies::create('Novák');
    ($this->paper)(null, People::create($foreign, 'Jana H.', '+420602555999'), company: $foreign);
    $before = ($this->state)();
    $foreignBefore = ($this->state)($foreign);

    People::merge($this->company, $from, $this->customer);

    $after = ($this->state)();
    $placed = fn (string $id): array => [$after['papers'][$id]['person_id'], $after['papers'][$id]['version']];
    expect($placed($open))->toBe([$this->customer, 3])
        ->and($placed($discarded))->toBe([$this->customer, 4])
        ->and($after['papers'][$locked])->toBe([...$before['papers'][$locked], 'person_id' => $this->customer, 'updated_at' => $after['papers'][$locked]['updated_at']])
        ->and($after['papers'][$onJob])->toBe($before['papers'][$onJob])
        ->and($after['papers'][$theirs])->toBe($before['papers'][$theirs])
        ->and($after['versions'])->toBe($before['versions'])
        ->and(($this->state)($foreign))->toBe($foreignBefore)
        ->and(CompanyContext::run($this->company->id, fn () => Papers::ofPerson($from)->modelKeys()))->toBe([$theirs, $onJob, $locked, $open])
        ->and(($this->run)(new EditPaper($open, 2, 'Pozdě'))->outcome)->toBe(Outcome::Conflict)
        ->and(($this->run)(new EditPaper($open, 3, 'Včas'))->ok())->toBeTrue()
        ->and(array_last(($this->versionsOf)($open))->parties['customer']['person_id'])->toBe($this->customer);
});
