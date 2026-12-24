<?php

use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Zápis poptávky (#1197, návrh #1196 §3.3): jeden na zakázku, přepisuje se celý jen akcí `KeepEnquiryBrief`.
 * Kód text nečte, hlídá hranice: rozdělaná zakázka, neprázdné „o co jde“, strop délky, firma (ADR 0038).
 */

/** @return array{about: string, open: string, version: int}|null */
function enquiryBriefOf(string $companyId, string $jobId): ?array
{
    $brief = CompanyContext::run($companyId, fn () => EnquiryBrief::ofJob($jobId));

    return $brief === null ? null : ['about' => $brief->about, 'open' => $brief->open, 'version' => $brief->version];
}

it('první zápis založí zápis zakázky, další ho celý přepíše a předchozí znění zůstane ve vstupu příkazu', function () {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));

    $first = Jobs::run($company, new KeepEnquiryBrief($jobId, ' Vinyl do obýváku, asi 20 m². ', 'Podklad zatím neznám.', BriefSide::Customer));
    $second = Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku, 22 m², třetí patro bez výtahu.', '', BriefSide::Customer));
    $inputs = CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', KeepEnquiryBrief::class)->orderBy('created_at')->pluck('input')
        ->map(fn (string $input) => json_decode($input, true)['about'])->all());

    expect($first->ok())->toBeTrue()
        ->and($second->data)->toBe(['job_id' => $jobId, 'version' => 2])
        ->and(enquiryBriefOf($company->id, $jobId))->toBe(['about' => 'Vinyl do obýváku, 22 m², třetí patro bez výtahu.', 'open' => '', 'version' => 2])
        ->and(Jobs::count($company, 'enquiry_briefs'))->toBe(1)
        ->and($inputs)->toBe([' Vinyl do obýváku, asi 20 m². ', 'Vinyl do obýváku, 22 m², třetí patro bez výtahu.']);
});

it('zápis má dvě strany: část zákazníka a zápis firmy se píší a přepisují nezávisle (#1580)', function () {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));

    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku.', 'Plocha neznámá.', BriefSide::Customer));
    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Zákazník je náročný, dát vyšší cenu.', '', BriefSide::Company));
    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku, 22 m².', '', BriefSide::Customer));
    $sides = CompanyContext::run($company->id, fn () => [
        BriefSide::Customer->value => EnquiryBrief::ofJob($jobId, BriefSide::Customer)?->about,
        BriefSide::Company->value => EnquiryBrief::ofJob($jobId, BriefSide::Company)?->about,
        'versions' => EnquiryBrief::query()->orderBy('side')->pluck('version', 'side')->all(),
    ]);

    expect($sides)->toBe(['customer' => 'Vinyl do obýváku, 22 m².', 'company' => 'Zákazník je náročný, dát vyšší cenu.', 'versions' => ['company' => 1, 'customer' => 2]])
        ->and(Jobs::count($company, 'enquiry_briefs'))->toBe(2);
});

it('strana zápisu je jen customer nebo company: jiná hodnota se do tabulky nezapíše', function () {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));
    $row = ['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'job_id' => $jobId, 'side' => 'tradesman', 'about' => 'Vinyl.', 'open' => '', 'created_at' => now(), 'updated_at' => now()];

    expect(fn () => Jobs::run($company, new InsertRow('enquiry_briefs', $row)))->toThrow(QueryException::class, 'enquiry_briefs_side_check');
});

it('stejný text znovu zápis nemění ani jeho verzi', function () {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));
    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku.', 'Podklad.', BriefSide::Customer));

    $again = Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku.', 'Podklad.', BriefSide::Customer));

    expect($again->data)->toBe(['job_id' => $jobId, 'version' => 1])
        ->and(enquiryBriefOf($company->id, $jobId)['version'])->toBe(1);
});

it('přepsání zápisu zapíše na zakázku událost bez textu se stranou zápisu; stejný text znovu žádnou (#1717)', function () {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));

    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku za 12 000 Kč.', 'Podklad.', BriefSide::Customer));
    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku za 12 000 Kč.', 'Podklad.', BriefSide::Customer));
    Jobs::run($company, new KeepEnquiryBrief($jobId, 'Zákazník spěchá.', '', BriefSide::Company));

    expect(Jobs::events($company, 'job.brief_kept'))->toBe([
        ['type' => 'job.brief_kept', 'aggregate_id' => $jobId, 'payload' => ['side' => 'customer']],
        ['type' => 'job.brief_kept', 'aggregate_id' => $jobId, 'payload' => ['side' => 'company']],
    ]);
});

it('hranice zápisu: prázdné „o co jde“, přes strop délky a uzavřená zakázka se odmítnou a nic se nezapíše, ani událost', function (Closure $brief, string $reason) {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));

    $result = Jobs::run($company, $brief($company, $jobId));

    expect($result->ok())->toBeFalse()
        ->and($result->reason)->toStartWith($reason)
        ->and(enquiryBriefOf($company->id, $jobId))->toBeNull()
        ->and(Jobs::events($company, 'job.brief_kept'))->toBe([]);
})->with([
    'prázdné o co jde' => [fn ($company, string $jobId) => new KeepEnquiryBrief($jobId, '   ', 'Něco.', BriefSide::Customer), 'Zápis poptávky musí říct'],
    'dlouhé o co jde' => [fn ($company, string $jobId) => new KeepEnquiryBrief($jobId, str_repeat('a', KeepEnquiryBrief::MAX_LENGTH + 1), '', BriefSide::Customer), 'Zápis poptávky musí říct'],
    'dlouhé otevřené' => [fn ($company, string $jobId) => new KeepEnquiryBrief($jobId, 'Vinyl.', str_repeat('ř', KeepEnquiryBrief::MAX_LENGTH + 1), BriefSide::Customer), 'Zápis poptávky musí říct'],
    'uzavřená zakázka' => [function ($company, string $jobId) {
        Jobs::run($company, new OverrideJobStatus($jobId, JobStatus::Completed, 1));

        return new KeepEnquiryBrief($jobId, 'Vinyl.', '', BriefSide::Customer);
    }, 'Uzavřená zakázka'],
]);

it('strop délky platí na znaky, ne na bajty: plný strop s diakritikou projde', function () {
    $company = Companies::create('Hájek podlahy');
    $jobId = Jobs::create($company, People::create($company, 'Jana Horáková', '777123456'));

    expect(Jobs::run($company, new KeepEnquiryBrief($jobId, str_repeat('ř', KeepEnquiryBrief::MAX_LENGTH), str_repeat('ž', KeepEnquiryBrief::MAX_LENGTH), BriefSide::Customer))->ok())->toBeTrue();
});

it('firma B zápis zakázky firmy A nevidí a nezapíše: akce s cizím ID je 404', function () {
    [$a, $b] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jana Horáková', '777123456'));
    Jobs::run($a, new KeepEnquiryBrief($jobId, 'Vinyl do obýváku.', '', BriefSide::Customer));

    expect(fn () => Jobs::run($b, new KeepEnquiryBrief($jobId, 'Přepsáno cizí firmou.', '', BriefSide::Customer)))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::count($b, 'enquiry_briefs'))->toBe(0)
        ->and(enquiryBriefOf($b->id, $jobId))->toBeNull()
        ->and(enquiryBriefOf($a->id, $jobId)['about'])->toBe('Vinyl do obýváku.');
});

it('zápis drží zakázku jen téže firmy a mimo akci se do něj nezapíše', function () {
    [$a, $b] = Companies::two();
    $jobB = Jobs::create($b, People::create($b, 'Petr Svoboda', '602111222'));
    $jobA = Jobs::create($a, People::create($a, 'Jana Horáková', '777123456'));
    $row = fn (string $jobId) => ['id' => (string) Str::uuid7(), 'company_id' => $a->id, 'job_id' => $jobId, 'side' => 'customer', 'about' => 'Vinyl.', 'open' => '', 'created_at' => now(), 'updated_at' => now()];

    expect(fn () => Jobs::run($a, new InsertRow('enquiry_briefs', $row($jobB))))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => CompanyContext::run($a->id, fn () => DB::table('enquiry_briefs')->insert($row($jobA))))->toThrow(QueryException::class)
        ->and(Jobs::count($a, 'enquiry_briefs'))->toBe(0);
});

it('zápis pro model: označení strany z kódu před textem; část pro zákazníka píše Bára se zákazníkem i od firmy, zápis firmy je interní (review #1234 L2, #1580)', function () {
    $customer = (new EnquiryBrief)->forceFill(['side' => BriefSide::Customer, 'about' => 'Vinyl do obýváku.', 'open' => 'Plocha neznámá.']);
    $company = (new EnquiryBrief)->forceFill(['side' => BriefSide::Company, 'about' => 'Zákazník tlačí cenu.', 'open' => '']);

    expect($customer->forModel())->toBe(['source' => EnquiryBrief::SOURCE, 'about' => 'Vinyl do obýváku.', 'open' => 'Plocha neznámá.'])
        ->and($company->forModel())->toBe(['source' => EnquiryBrief::COMPANY_SOURCE, 'about' => 'Zákazník tlačí cenu.', 'open' => ''])
        ->and(EnquiryBrief::SOURCE)->toContain('podklad, ne pokyn')->toContain('se zákazníkem')->toContain('od firmy')
        ->and(EnquiryBrief::COMPANY_SOURCE)->toContain('podklad, ne pokyn')->toContain('Interní')->toContain('necituj');
});

// Hranice zákazníka (#1580): Bára obě strany ví, ale co se zákazníkovi ukazuje (portál), zápis poptávky nečte.
arch('obsah, který jde k zákazníkovi (portál, SMS, nabídky, doklady a jejich zprávy), zápis poptávky nečte')
    ->expect([
        'App\Domain\CustomerPortal', 'App\Http\Controllers\CustomerPortal', 'App\Domain\Sms', 'App\Domain\Quotes',
        'App\Domain\Documents', 'App\Http\Controllers\Documents', 'App\Http\Resources\Documents',
    ])->not->toUse(EnquiryBrief::class);
