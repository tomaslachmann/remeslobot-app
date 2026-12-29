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

/*
 * Charakterizace dnešního chování (#2536, epik #2533): cesty mimo rozhodování nad dohodami. Co Bára dělá sama od sebe
 * z kódu (měsíční balík, push), se dnes dohod neptá. Samostatnost a zákaz u odeslání balíku účetní drží
 * `SendAccountantPackToolTest`, týdenní shrnutí `WeeklySummaryIgnoresAgreementsTest`.
 *
 * | Situace | Dnes | Cíl (ADR 0051) | Etapa |
 * |---|---|---|---|
 * | „Jsem v paušálu, balíky nepotřebuju.“ (volná) | balík se prvního ráno složí a řemeslník dostane oznámení | `activity` vypnutá: nic se neskládá (scénář 1) | 3 (#2538) |
 * | zákaz psát o podkladech pro účetní (`never_initiate`) | totéž | skládání řídí `activity`, ne zákaz zpráv | 3 (#2538) |
 * | „u podkladů se ptej“ (`autonomy` `ask`) | totéž: složí se a oznámí | složí se; poslání účetní na kartu (scénář 3) | 3 (#2538) |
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

// DNES, změní etapa 3 (#2538): měsíční balík nejde dohodou vypnout, žádná z těchto dohod ho nezastaví.
it('prvního ráno se balík pro účetní složí a oznámí, ať o něm řemeslník dohodl cokoli', function (string $kind, string $sentence, array $params) {
    Queue::fake([BuildExport::class]);
    Rules::id(Rules::agree($this->company, $kind, 'company', null, $sentence, $params));
    AccountantPacks::cost($this->company);

    $this->travelTo(CarbonImmutable::parse('2026-11-01 06:00Z'));
    $this->artisan('exports:monthly-pack')->assertSuccessful();
    $export = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole());
    AccountantPacks::build($this->company, $export->id);

    expect([$export->kind, $export->month, $export->requested_by])->toBe(['accountant_pack', '2026-10-01', $this->owner])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->pluck('type', 'subject_id')->all()))->toBe([$export->id => 'notice']);
})->with([
    'volná dohoda „balíky nepotřebuju“' => ['free', 'Jsem v paušálu, balíky pro účetní nepotřebuju.', []],
    'zákaz psát o podkladech pro účetní' => ['never_initiate', Rules::COMPOSED, ['forbids' => true, 'topic' => 'accountant_pack']],
    '„u podkladů se ptej“' => ['autonomy', Rules::COMPOSED, ['level' => 'ask', 'area' => 'accountant_pack']],
])->group('agreements-today');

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
