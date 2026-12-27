<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\SendPush;
use App\Domain\Users\Actions\RegisterDevice;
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
use Tests\Support\Push\FakePushGateway;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): cesty mimo rozhodování nad dohodami. Co Bára dělá sama od sebe
 * z kódu (měsíční balík, push), se dnes dohod neptá. Samostatnost a zákaz u odeslání balíku účetní drží
 * `SendAccountantPackToolTest`, týdenní shrnutí `WeeklySummaryIgnoresAgreementsTest`.
 *
 * | Situace | Dnes | Cíl (ADR 0051) | Etapa |
 * |---|---|---|---|
 * | „Jsem v paušálu, balíky nepotřebuju.“ (volná), zákaz psát o podkladech pro účetní, „u podkladů se ptej“ | balík se prvního ráno složí a řemeslník dostane oznámení | činnost vypnutá: nic se neskládá (scénář 1) | 3 (#2538) |
 * | „O víkendu mi nepiš.“ (volná), v sobotu vznikne oznámení | telefon zabzučí | v pilotu volná dohoda s přiznáním; okno pro push po pilotu (scénáře 33, 42) | 4 (#2539), 5 (#2541) |
 * | „ve všem jednej sama“ (`alone`), vznikne oznámení | telefon zabzučí | `notify: log` jen do deníku, bez push | 4 (#2539) |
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
it('prvního ráno se balík pro účetní složí a oznámí, i když řemeslník řekl, že ho nechce, a o podkladech psát zakázal', function () {
    Queue::fake([BuildExport::class]);
    Rules::id(Rules::agree($this->company, 'free', 'company', null, 'Jsem v paušálu, balíky pro účetní nepotřebuju.'));
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'accountant_pack']));
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'accountant_pack']));
    AccountantPacks::cost($this->company);

    $this->travelTo(CarbonImmutable::parse('2026-11-01 06:00Z'));
    $this->artisan('exports:monthly-pack')->assertSuccessful();
    $export = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole());
    AccountantPacks::build($this->company, $export->id);

    expect([$export->kind, $export->month, $export->requested_by])->toBe(['accountant_pack', '2026-10-01', $this->owner])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->pluck('type', 'subject_id')->all()))->toBe([$export->id => 'notice']);
})->group('agreements-today');

// DNES, změní etapy 4 (#2539) a 5 (#2541): push posílá kód a žádnou dohodu nečte.
it('oznámení řemeslníkovi zabzučí v telefonu v sobotu večer i při dohodě „o víkendu mi nepiš“ a „ve všem jednej sama“', function (string $kind, string $sentence, array $params) {
    Queue::fake();
    $ios = new FakePushGateway('ios');
    app()->instance(PushGateways::class, new PushGateways([$ios, new FakePushGateway('android')]));
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($this->owner), new RegisterDevice($device, 'ios', 'token-1'), 'device-'.$device);
    Rules::id(Rules::agree($this->company, $kind, 'company', null, $sentence, $params));
    $this->travelTo(CarbonImmutable::parse('2026-10-24 19:30Z'));
    app(EventConsumers::class)->run();

    Proposals::raise($this->company, 'notice', ['text' => 'Balík pro účetní za září je připravený.'], Proposals::room($this->company));
    app(EventConsumers::class)->run();
    foreach (Queue::pushed(SendPush::class) as $job) {
        app()->call([$job, 'handle']);
    }

    expect(array_map(fn (array $sent): string => $sent['message']->body, $ios->sent))->toBe(['Balík pro účetní za září je připravený.']);
})->with([
    'volná dohoda o víkendu' => ['free', 'O víkendu mi nepiš.', []],
    '„ve všem jednej sama“' => ['autonomy', Rules::COMPOSED, ['level' => 'alone']],
])->group('agreements-today');
