<?php

use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Proposals;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): cesty mimo rozhodování nad dohodami. Skládání měsíčního balíku řídí
 * jen dohoda o činnosti (#2538, `MonthlyPackAgreementsTest`), push se dnes dohod o čase neptá. Samostatnost a zákaz u odeslání balíku účetní drží
 * `SendAccountantPackToolTest`, týdenní shrnutí `WeeklySummaryIgnoresAgreementsTest`.
 *
 * | Situace | Dnes | Cíl (ADR 0051) | Etapa |
 * |---|---|---|---|
 * | volná dohoda, zákaz psát o podkladech (`never_initiate`), „u podkladů se ptej“ | balík zapnuté činnosti se složí a čeká na řemeslníka | stejně: skládání řídí `activity`, ne jiná dohoda (DRŽÍ) | 3 (#2538) |
 * | „O víkendu mi nepiš.“ (volná), v sobotu vznikne oznámení | telefon zabzučí | v pilotu stejně: volná dohoda s přiznáním; okno pro push po pilotu (scénáře 33, 42) | 5 (#2541) |
 * | ticho převedené z „ve všem jednej sama“ (`alone`; zúžené `notify` `log`), vznikne oznámení, které není o zprávě zahájené Bárou | telefon zabzučí | stejně: převod `alone` ztiší jen zprávy zahájené Bárou (DRŽÍ) | 2 (#2537) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/agreements-today-'.Str::uuid7()]);
    $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00Z'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

// DRŽÍ: vypnout skládání jde jen dohodou o činnosti (#2538), žádná z těchto dohod ho nezastaví.
it('měsíční balík zapnuté činnosti se složí a řemeslník se o něm dozví, ať o podkladech dohodl cokoli jiného', function (string $kind, string $sentence, array $params) {
    Queue::fake([BuildExport::class]);
    Rules::activity($this->company, true);
    Rules::id(Rules::agree($this->company, $kind, 'company', null, $sentence, $params));
    AccountantPacks::cost($this->company);

    $this->travelTo(CarbonImmutable::parse('2026-11-02 06:00Z'));
    ActivityRuns::minute();
    $export = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole());
    AccountantPacks::build($this->company, $export->id);

    expect([$export->kind, $export->month, $export->requested_by])->toBe(['accountant_pack', '2026-10-01', $this->owner])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->pluck('type', 'subject_id')->all()))->toBe([$export->id => 'notice']);
})->with([
    'volná dohoda o balících' => ['free', 'Jsem v paušálu, balíky pro účetní nepotřebuju.', []],
    'zákaz psát o podkladech pro účetní' => ['never_initiate', Rules::COMPOSED, ['forbids' => true, 'topic' => 'accountant_pack']],
    '„u podkladů se ptej“' => ['autonomy', Rules::COMPOSED, ['level' => 'ask', 'area' => 'accountant_pack']],
])->group('agreements-kept');

// Volná dohoda: DNES, okno pro push přinese až etapa 5 (#2541), v pilotu to DRŽÍ. Převedené `alone`: DRŽÍ i po etapě 2 (#2537).
it('oznámení řemeslníkovi zabzučí v telefonu v sobotu večer i při dohodě „o víkendu mi nepiš“ a při tichu jen o zprávách zahájených Bárou', function (string $kind, string $sentence, array $params) {
    Queue::fake();
    Rules::id(Rules::agree($this->company, $kind, 'company', null, $sentence, $params));
    $this->travelTo(CarbonImmutable::parse('2026-10-24 19:30Z'));
    $phone = TradesmanPhone::of($this->company->id, $this->owner);

    Proposals::raise($this->company, 'notice', ['text' => 'Balík pro účetní za září je připravený.'], Proposals::room($this->company));

    expect($phone->buzzed())->toBe(['Balík pro účetní za září je připravený.']);
})->with([
    'volná dohoda o víkendu' => ['free', 'O víkendu mi nepiš.', []],
    '„o zprávách, které zákazníkům píšeš sama, mi nedávej vědět“ (převedené `alone`)' => ['notify', Rules::COMPOSED, ['mode' => 'log', 'initiated_only' => true]],
])->group('agreements-kept');
