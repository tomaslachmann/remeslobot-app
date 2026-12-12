<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationHistory;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\JobBriefEdits\JobBriefEdits;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * Postřeh „co řemeslník doplnil k poptávce“ (#1217, smyčka učení #1207): řádek `job_brief_edits` ve složce zakázky,
 * člověka a místnosti, když zápis poptávky přepsal řemeslník nebo parťák za něj. Znění před je vstup předchozího
 * příkazu zakázky, nic se neukládá navíc.
 *
 * | Situace | Ve složce (`observations.job_brief_edits`) |
 * |---|---|
 * | řemeslník přepíše zápis, který napsala Bára | řádek se zněním před i po, aktér, označení z kódu, odkaz na zakázku |
 * | první zápis zakázky je od řemeslníka | řádek bez `before` |
 * | parťák píše za řemeslníka | řádek, aktér `assistant` |
 * | zápis píše Bára v rozhovoru se zákazníkem; přepis stejného textu | bez řádku |
 * | Bára po řemeslníkovi přepíše znovu | řádek řemeslníka zůstává, jako před je jeho znění nezměněné |
 * | zápis starší než 14 dní, ale předchozí znění z doby před oknem | řádek jen za změny v okně, před je ze starší doby |
 * | dlouhé znění | zkrácené s příznakem |
 * | víc změn, než je limit zdroje | nejnovější |
 * | limit 0 | nic |
 * | produkční dotaz na historii příkazů | plán používá index `action_invocations_job_history` |
 * | zakázka bez zápisu; složka firmy | bez části |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

function briefEdit(Appointments $scene, ?Actor $actor, string $about, string $open = '', BriefSide $side = BriefSide::Customer): void
{
    Appointments::ok(Jobs::run($scene->company, new KeepEnquiryBrief($scene->jobId, $about, $open, $side), actor: $actor));
}

/** @return list<array<string, mixed>> */
function briefEditsOf(Appointments $scene, string $type, string $id): array
{
    return Dossiers::of($scene->company, $type, $id)['observations'][JobBriefEdits::NAME] ?? [];
}

it('řemeslník přepíše zápis Báry: řádek nese znění před a po, aktéra a označení', function () {
    briefEdit($this->scene, $this->scene->assistant(), 'Vinyl do obýváku.', 'Fotky od zákazníka.');
    $this->travelTo(Appointments::at('2026-11-09 11:00'));
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl do obýváku, 24 m2, zákazník je při práci.', '');

    $rows = briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'ref' => 'jobs/'.$this->scene->jobId,
            'by' => 'tradesman',
            'source' => EnquiryBrief::SOURCE,
            'before' => ['about' => 'Vinyl do obýváku.', 'open' => 'Fotky od zákazníka.'],
            'after' => ['about' => 'Vinyl do obýváku, 24 m2, zákazník je při práci.', 'open' => ''],
        ])
        ->and($rows[0]['at'])->toStartWith('2026-11-09T11:00:00');
});

it('strany zápisu se v historii neslučují: před je znění téže strany a označení patří straně (#1580)', function () {
    briefEdit($this->scene, $this->scene->customer(), 'Vinyl do obýváku.', 'Fotky od zákazníka.');
    briefEdit($this->scene, $this->scene->tradesman(), 'Interní: zákazník tlačí cenu.', '', BriefSide::Company);
    briefEdit($this->scene, $this->scene->tradesman(), 'Interní: zákazník tlačí cenu, sleva do 5 %.', '', BriefSide::Company);
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl do obýváku, 24 m2.', 'Fotky od zákazníka.');

    $rows = briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId);

    expect($rows)->toHaveCount(3)
        ->and($rows[0])->toMatchArray(['source' => EnquiryBrief::COMPANY_SOURCE, 'after' => ['about' => 'Interní: zákazník tlačí cenu.', 'open' => '']])->not->toHaveKey('before')
        ->and($rows[1])->toMatchArray(['source' => EnquiryBrief::COMPANY_SOURCE, 'before' => ['about' => 'Interní: zákazník tlačí cenu.', 'open' => '']])
        ->and($rows[2])->toMatchArray(['source' => EnquiryBrief::SOURCE, 'before' => ['about' => 'Vinyl do obýváku.', 'open' => 'Fotky od zákazníka.'], 'after' => ['about' => 'Vinyl do obýváku, 24 m2.', 'open' => 'Fotky od zákazníka.']]);
});

it('složka člověka i místnost zákazníka řádek mají, složka firmy ne', function () {
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl do obýváku.');

    expect(briefEditsOf($this->scene, CueSubject::ROOM, $this->room))->toHaveCount(1)
        ->and(briefEditsOf($this->scene, CueSubject::COMPANY, $this->scene->company->id))->toBe([]);
});

it('první zápis zakázky od řemeslníka nemá znění před; parťák za něj je aktér assistant', function () {
    briefEdit($this->scene, $this->scene->assistantFor(), 'Vinyl do obýváku.');

    $row = briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId)[0];

    expect($row)->not->toHaveKey('before')
        ->and($row['by'])->toBe('assistant')
        ->and($row['after']['about'])->toBe('Vinyl do obýváku.');
});

it('zápis z rozhovoru se zákazníkem a přepis stejného textu řádek nemají', function () {
    briefEdit($this->scene, $this->scene->assistant(), 'Vinyl do obýváku.');
    briefEdit($this->scene, $this->scene->customer(), 'Vinyl do obýváku a chodby.');
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl do obýváku a chodby.');

    expect(briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId))->toBe([]);
});

it('Bára po řemeslníkovi přepíše znovu: řádek řemeslníka zůstává a neslučuje se s dalším', function () {
    briefEdit($this->scene, $this->scene->assistant(), 'Vinyl.');
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl, 24 m2.');
    briefEdit($this->scene, $this->scene->assistant(), 'Vinyl, 24 m2, termín v pátek.');
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl, 24 m2, termín v pátek, zákazník doma.');

    $rows = briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['before']['about'])->toBe('Vinyl.')
        ->and($rows[0]['after']['about'])->toBe('Vinyl, 24 m2.')
        ->and($rows[1]['before']['about'])->toBe('Vinyl, 24 m2, termín v pátek.');
});

it('změna před oknem chybí, znění před je ze starší doby', function () {
    $this->travelTo(Appointments::at('2026-10-20 10:00'));
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl.');
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl, 24 m2.');

    $rows = briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['before']['about'])->toBe('Vinyl.');
});

it('víc změn, než je limit zdroje, nechá nejnovější', function () {
    foreach (range(1, 4) as $n) {
        briefEdit($this->scene, $this->scene->tradesman(), "Verze {$n}");
    }
    $focus = CompanyContext::run($this->scene->company->id, fn () => app(DossierSubjects::class)->get(CueSubject::JOB)->focus($this->scene->jobId));

    $rows = CompanyContext::run($this->scene->company->id, fn () => app(JobBriefEdits::class)->of($focus, CarbonImmutable::now()->subDays(Dossier::DAYS), $this->scene->company->timezone, 2));

    expect(array_map(fn (array $row) => $row['after']['about'], $rows))->toBe(['Verze 3', 'Verze 4']);
});

it('dlouhé znění se zkrátí a nese příznak', function () {
    briefEdit($this->scene, $this->scene->tradesman(), str_repeat('a', Dossier::BODY_LENGTH + 50));

    $after = briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId)[0]['after'];

    expect(mb_strlen($after['about']))->toBeLessThanOrEqual(Dossier::BODY_LENGTH)
        ->and($after['about_truncated'])->toBeTrue();
});

it('limit 0 nevrátí nic', function () {
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl.');
    $focus = CompanyContext::run($this->scene->company->id, fn () => app(DossierSubjects::class)->get(CueSubject::JOB)->focus($this->scene->jobId));

    $rows = CompanyContext::run($this->scene->company->id, fn () => app(JobBriefEdits::class)->of($focus, CarbonImmutable::now()->subDays(Dossier::DAYS), $this->scene->company->timezone, 0));

    expect($rows)->toBe([]);
});

it('produkční dotaz na historii příkazů používá index (pod RLS firmy)', function () {
    briefEdit($this->scene, $this->scene->tradesman(), 'Vinyl.');

    $plan = CompanyContext::run($this->scene->company->id, fn () => DB::transaction(function () {
        DB::statement('set local enable_seqscan = off');
        $rows = DB::select('explain '.InvocationHistory::sql(1, true), ['side', 'customer', KeepEnquiryBrief::class, $this->scene->jobId, CarbonImmutable::now()->subDays(Dossier::DAYS)]);

        return implode("\n", array_map(fn ($row) => $row->{'QUERY PLAN'}, $rows));
    }));

    expect($plan)->toContain('action_invocations_job_history');
});

it('zakázka bez zápisu řádek nemá', function () {
    expect(briefEditsOf($this->scene, CueSubject::JOB, $this->scene->jobId))->toBe([]);
});
