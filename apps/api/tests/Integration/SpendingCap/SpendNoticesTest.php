<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Spending\WatchCompanySpend;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Spending\SpendWatch;
use App\Domain\Ai\Usage;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\SpendingCap\SpendingCapServiceProvider;
use App\Domain\SpendingCap\Thresholds\SpendThreshold;
use App\Domain\SpendingCap\Thresholds\SpendThresholds;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Memories;
use Tests\Support\ModelCallRecords;
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Subscriptions;

/*
 * Oznámení firmě a alarm provozovateli u stropů útraty (#1120, návrh §1.6): po zápisu útraty
 * hlídání ({@see SpendWatch}) pozná dosažené hranice (měkký strop, 80 % tvrdého, tvrdý strop), každé
 * aktivní člence a členovi napíše Bára jednou větou nejvyšší dosažené hranice, nejvýš jednou za
 * měsíc a hranici; tvrdý strop přepne firmu do úsporného režimu a pošle alarm provozovateli.
 * Kurz 20 Kč/USD: 50 000 mikro-USD = 1 Kč.
 */

uses(CleanDatabase::class);

/**
 * Věty oznámení schválené zakladatelem 17. 11. 2026 („Schvaluji“, #1120): bez částek, jen procenta
 * měsíčního objemu = tvrdého stropu („spíše procenta“). Věta o myšlení při 80 % je z 18. 11. 2026 (#1138).
 */
const SPEND_NOTICES = [
    'soft_cap' => [
        'informal' => 'Z mého měsíčního objemu je tenhle měsíc pryč už 33 %, tak šetřím: diktát zpracuju až po domluvení a práci na pozadí omezím, zákazníkům ale odpovídám dál jako obvykle.',
        'formal' => 'Z mého měsíčního objemu je tenhle měsíc pryč už 33 %, tak šetřím: diktát zpracuju až po domluvení a práci na pozadí omezím, zákazníkům ale odpovídám dál jako obvykle.',
    ],
    'near_hard_cap' => [
        'informal' => 'Z mého měsíčního objemu je tenhle měsíc pryč už 80 %, a až dojde celý, budu do konce měsíce zákazníkům jen potvrzovat příjem zpráv a předávat ti je. Abych ušetřila, dívám se teď na novinky jednou za půl hodiny.',
        'formal' => 'Z mého měsíčního objemu je tenhle měsíc pryč už 80 %, a až dojde celý, budu do konce měsíce zákazníkům jen potvrzovat příjem zpráv a předávat vám je. Abych ušetřila, dívám se teď na novinky jednou za půl hodiny.',
    ],
    'hard_cap' => [
        'informal' => 'Z mého měsíčního objemu je tenhle měsíc pryč už 100 %, takže do konce měsíce zákazníkům jen potvrdím příjem zpráv a předám ti je; začátkem dalšího měsíce zase pojedu naplno.',
        'formal' => 'Z mého měsíčního objemu je tenhle měsíc pryč už 100 %, takže do konce měsíce zákazníkům jen potvrdím příjem zpráv a předám vám je; začátkem dalšího měsíce zase pojedu naplno.',
    ],
];

/** Věty parťáka v mužském rodě a tykání (liší se jen věta při 80 %). */
const SPEND_NOTICES_MALE_PARTNER = [
    'Z mého měsíčního objemu je tenhle měsíc pryč už 33 %, tak šetřím: diktát zpracuju až po domluvení a práci na pozadí omezím, zákazníkům ale odpovídám dál jako obvykle.',
    'Z mého měsíčního objemu je tenhle měsíc pryč už 80 %, a až dojde celý, budu do konce měsíce zákazníkům jen potvrzovat příjem zpráv a předávat ti je. Abych ušetřil, dívám se teď na novinky jednou za půl hodiny.',
    'Z mého měsíčního objemu je tenhle měsíc pryč už 100 %, takže do konce měsíce zákazníkům jen potvrdím příjem zpráv a předám ti je; začátkem dalšího měsíce zase pojedu naplno.',
];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->colleague = Companies::user();
    Companies::addMember($this->company, $this->colleague, 'member');
});

function spendNoticeCrowns(Company $company, string $day, int $crownsTimesHundred, string $mode = 'customer'): void
{
    CompanySpends::spent($company, $day, intdiv($crownsTimesHundred * CompanySpends::MICRO_USD_PER_CROWN_AT_20, 100), $mode);
}

function spendNoticeWatch(Company $company): void
{
    app(SpendWatch::class)->recorded($company->id);
}

/**
 * Texty Báry v rozhovoru člena, v pořadí zápisu.
 *
 * @return list<string>
 */
function spendNoticeTexts(Company $company, string $userId): array
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')
        ->where('company_id', $company->id)->where('user_id', $userId)->where('kind', 'text_assistant')
        ->orderBy('seq')->pluck('body')
        ->map(fn (string $body) => json_decode($body, true)['text'])->all();
}

/**
 * Útrata roste přes všechny tři hranice (100, 240, 300 Kč) a po každé hlídání: firma dostane každou
 * větu, jak hranici dosáhne. Každý krok má vlastní režim, ať se řádky téhož dne nesčítají v testu.
 */
function spendNoticeSteps(Company $company, int $soft = 10_000, int $nearHard = 24_000, int $hard = 30_000): void
{
    foreach (['customer' => $soft, 'tradesman' => $nearHard - $soft, 'watcher' => $hard - $nearHard] as $mode => $step) {
        spendNoticeCrowns($company, '2026-11-20', $step, $mode);
        spendNoticeWatch($company);
    }
}

/**
 * Placené volání modelu zapisuje útratu ke dni, který určí databáze z jejího skutečného času
 * (`now()` v SQL), ne z času zmrazeného `travelTo`. Test s voláním proto čas rozmrazí a útratu
 * nasype na dnešek firmy; jinak by volání spadlo do jiného dne než hlídání (past z 21. 11. 2026).
 * Volání stojí 2 000 mikro-USD, takže s ním je útrata přesně 100 Kč (měkký strop).
 */
function spendNoticeUnderSoftCapByOneCall(Company $company): void
{
    test()->travelBack();
    CompanySpends::spent($company, (string) $company->today(), 5_000_000 - 2_000);
}

/** @return list<string> */
function spendNoticesOf(string ...$thresholds): array
{
    return array_map(fn (string $threshold) => SPEND_NOTICES[$threshold]['informal'], $thresholds);
}

/** @return array{CompanyMode, string|null, CompanyMode|null} */
function spendNoticeMode(Company $company): array
{
    $fresh = Companies::find($company->id);

    return [$fresh->mode, $fresh->mode_reason, $fresh->previous_mode];
}

/** @return list<string> zprávy alarmů o tvrdém stropu */
function spendNoticeHardAlarms(ArrayObject $alarms): array
{
    return array_values(array_filter(array_column($alarms->getArrayCopy(), 0), fn (string $message) => str_contains($message, 'tvrdého stropu')));
}

it('registr má tři hranice a útrata je dosáhne od nejnižší částky, včetně', function () {
    $thresholds = app(SpendThresholds::class);

    expect($thresholds->names())->toEqualCanonicalizing(['soft_cap', 'near_hard_cap', 'hard_cap'])
        ->and(array_map(fn ($threshold) => [$threshold->name(), $threshold->hellers()], $thresholds->reachedBy(30_000)))
        ->toBe([['soft_cap', 10_000], ['near_hard_cap', 24_000], ['hard_cap', 30_000]])
        ->and($thresholds->reachedBy(9_999))->toBe([]);
});

it('oznámí firmě jen nejvyšší dosaženou hranici podle útraty za měsíc', function (int $crownsTimesHundred, array $thresholds, CompanyMode $mode) {
    CompanySpends::rate('2026-10-01', 20_000);
    spendNoticeCrowns($this->company, '2026-11-20', $crownsTimesHundred);

    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf(...$thresholds))
        ->and(spendNoticeTexts($this->company, $this->colleague->id))->toBe(spendNoticesOf(...$thresholds))
        ->and(spendNoticeMode($this->company)[0])->toBe($mode);
})->with([
    '99,99 Kč' => [9_999, [], CompanyMode::Trial],
    'přesně 100 Kč' => [10_000, ['soft_cap'], CompanyMode::Trial],
    '239,99 Kč' => [23_999, ['soft_cap'], CompanyMode::Trial],
    'přesně 240 Kč' => [24_000, ['near_hard_cap'], CompanyMode::Trial],
    '299,99 Kč' => [29_999, ['near_hard_cap'], CompanyMode::Trial],
    'přesně 300 Kč' => [30_000, ['hard_cap'], CompanyMode::Reduced],
]);

it('útrata, která roste přes hranice postupně, dostane každou větu, jak hranici dosáhne', function () {
    CompanySpends::rate('2026-10-01', 20_000);

    spendNoticeSteps($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap', 'near_hard_cap', 'hard_cap'));
});

it('sečte útratu celého měsíce firmy, minulý měsíc se nepočítá', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    spendNoticeCrowns($this->company, '2026-10-31', 50_000);
    spendNoticeCrowns($this->company, '2026-11-01', 6_000);
    spendNoticeCrowns($this->company, '2026-11-20', 4_000);

    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap'));
});

it('věty oznámení podle oslovení řemeslníka', function (TradesmanAddress $address, AssistantGender $gender) {
    FixedPersonas::use(new AssistantPersona('Bára', $gender, $address));
    CompanySpends::rate('2026-10-01', 20_000);

    spendNoticeSteps($this->company);

    // Věta o myšlení je v rodě parťáka: „ušetřila“ / „ušetřil“.
    $expected = $gender === AssistantGender::Male ? SPEND_NOTICES_MALE_PARTNER : array_column(SPEND_NOTICES, $address->value);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe($expected);
})->with([
    'tykání' => [TradesmanAddress::Informal, AssistantGender::Female],
    'vykání' => [TradesmanAddress::Formal, AssistantGender::Female],
    'tykání, parťák v mužském rodě' => [TradesmanAddress::Informal, AssistantGender::Male],
]);

it('procenta ve větách berou hranice z konfigurace stropů, ne natvrdo', function () {
    config(['ai.spending_caps.soft_crowns' => 100, 'ai.spending_caps.hard_crowns' => 500]);
    CompanySpends::rate('2026-10-01', 20_000);

    spendNoticeSteps($this->company, 10_000, 40_000, 50_000);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe([
        str_replace('33 %', '20 %', SPEND_NOTICES['soft_cap']['informal']),
        SPEND_NOTICES['near_hard_cap']['informal'],
        SPEND_NOTICES['hard_cap']['informal'],
    ]);
});

it('každé oznámení nejvýš jednou za měsíc a hranici, v dalším měsíci znovu', function () {
    CompanySpends::rate('2026-10-01', 20_000);

    spendNoticeSteps($this->company);
    spendNoticeCrowns($this->company, '2026-11-20', 5_000, 'unattributed');
    spendNoticeWatch($this->company);
    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap', 'near_hard_cap', 'hard_cap'));

    // 1. 12. v Praze: nový měsíc firmy, oznámení hranice platí znovu.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Europe/Prague'));
    spendNoticeCrowns($this->company, '2026-12-01', 10_000);
    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap', 'near_hard_cap', 'hard_cap', 'soft_cap'));
});

it('oznámení dostanou jen aktivní členové firmy s útratou', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    $invited = Companies::user();
    app(Actions::class)->run(Actor::system($this->company->id), new AddMember($invited->id, 'member'));
    $other = Companies::create('Novák instalace');
    $stranger = Companies::user();
    Companies::addMember($other, $stranger);
    spendNoticeCrowns($this->company, '2026-11-20', 10_000);

    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap'))
        ->and(spendNoticeTexts($this->company, $invited->id))->toBe([])
        ->and(spendNoticeTexts($other, $stranger->id))->toBe([]);
});

it('tvrdý strop přepne firmu do úsporného režimu s důvodem hard_cap a provozovateli pošle jeden alarm', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    $alarms = CompanySpends::captureAlarms();
    spendNoticeCrowns($this->company, '2026-11-20', 31_000);

    spendNoticeWatch($this->company);
    spendNoticeWatch($this->company);

    expect(spendNoticeMode($this->company))->toBe([CompanyMode::Reduced, 'hard_cap', CompanyMode::Trial])
        ->and(CompanyActions::events($this->company, 'company.reduced_mode_switched'))->toHaveCount(1)
        ->and(spendNoticeHardAlarms($alarms))->toHaveCount(1)
        ->and($alarms[0][1])->toBe(['company_id' => $this->company->id, 'month' => '2026-11-01', 'hellers' => 31_000, 'mode_reason' => 'hard_cap']);
});

it('člen, který přibude po tvrdém stropu, dostane jen větu tvrdého stropu', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    spendNoticeSteps($this->company);
    $newcomer = Companies::user();
    Companies::addMember($this->company, $newcomer, 'member');
    spendNoticeCrowns($this->company, '2026-11-20', 1_000, 'unattributed');

    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $newcomer->id))->toBe(spendNoticesOf('hard_cap'))
        ->and(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap', 'near_hard_cap', 'hard_cap'));
});

it('firma v úsporném režimu z jiného důvodu v něm zůstane a žádnou větu nedostane, alarm s jejím důvodem ano', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    Subscriptions::payments();
    app(Actions::class)->run(Actor::system($this->company->id), SwitchReducedMode::enter(TrialEndReason::NAME));
    $alarms = CompanySpends::captureAlarms();
    spendNoticeCrowns($this->company, '2026-11-20', 30_000);

    spendNoticeWatch($this->company);
    spendNoticeWatch($this->company);

    // Jediný příkaz přepínače je ruční vstup do konce zkušebního období: hlídání žádný nezapsalo.
    expect(spendNoticeMode($this->company))->toBe([CompanyMode::Reduced, 'trial_end', CompanyMode::Trial])
        ->and(Memories::inputs($this->company, SwitchReducedMode::class))->toHaveCount(1)
        ->and(spendNoticeTexts($this->company, $this->owner->id))->toBe([])
        ->and(spendNoticeHardAlarms($alarms))->toHaveCount(1)
        ->and($alarms[0][1])->toBe(['company_id' => $this->company->id, 'month' => '2026-11-01', 'hellers' => 30_000, 'mode_reason' => 'trial_end']);
});

it('odmítnuté přepnutí po tvrdém stropu hlídání vyhodí: bez alarmu s falešným stavem a bez věty', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    // Registr důvodů bez tvrdého stropu: přepínač vstup odmítne (neznámý důvod).
    app()->instance(ReducedModeReasons::class, new ReducedModeReasons([app(TrialEndReason::class)]));
    $alarms = CompanySpends::captureAlarms();
    spendNoticeCrowns($this->company, '2026-11-20', 30_000);

    expect(fn () => spendNoticeWatch($this->company))->toThrow(RuntimeException::class, 'nepřešla po tvrdém stropu')
        ->and(spendNoticeMode($this->company))->toBe([CompanyMode::Trial, null, null])
        ->and(spendNoticeHardAlarms($alarms))->toBe([])
        ->and(spendNoticeTexts($this->company, $this->owner->id))->toBe([]);
});

it('přepínač vázaný na měsíc útraty firmu v dalším měsíci nepřepne', function () {
    // 1. 12. 00:00:01 v Praze: měsíc firmy je už prosinec.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:01', 'Europe/Prague'));
    $actions = app(Actions::class);

    $late = $actions->run(Actor::system($this->company->id), SwitchReducedMode::enter(HardCapReason::NAME, LocalDate::fromString('2026-11-01')));

    expect($late->data['switched'])->toBeFalse()
        ->and(spendNoticeMode($this->company))->toBe([CompanyMode::Trial, null, null]);

    $current = $actions->run(Actor::system($this->company->id), SwitchReducedMode::enter(HardCapReason::NAME, LocalDate::fromString('2026-12-01')));

    expect($current->data['switched'])->toBeTrue()
        ->and(spendNoticeMode($this->company))->toBe([CompanyMode::Reduced, 'hard_cap', CompanyMode::Trial]);
});

it('hlídání, které doběhne až po přelomu měsíce, firmu nepřepne ani jí nic neoznámí', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    // Nejnižší hranice posune čas přes půlnoc konce měsíce mezi výpočtem útraty a přepnutím.
    $turn = new readonly class(fn () => $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:01', 'Europe/Prague'))) implements SpendThreshold
    {
        public function __construct(private Closure $travel) {}

        public function name(): string
        {
            return 'month_turn';
        }

        public function hellers(): int
        {
            return 1;
        }

        public function reached(string $companyId, LocalDate $month, int $hellers): void
        {
            ($this->travel)();
        }

        public function notice(AssistantPersona $persona): string
        {
            return 'Přelom měsíce.';
        }
    };
    app()->instance('test.month_turn', $turn);
    app()->tag(['test.month_turn'], SpendingCapServiceProvider::THRESHOLDS);
    app()->forgetInstance(SpendThresholds::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 23:59:59', 'Europe/Prague'));
    spendNoticeCrowns($this->company, '2026-11-30', 30_000);

    spendNoticeWatch($this->company);

    expect(spendNoticeMode($this->company))->toBe([CompanyMode::Trial, null, null])
        ->and(spendNoticeTexts($this->company, $this->owner->id))->toBe([]);
});

it('bez kurzu ČNB je útrata neznámá: nic neoznámí ani nepřepne a nevyhodí', function () {
    $alarms = CompanySpends::captureAlarms();
    spendNoticeCrowns($this->company, '2026-11-20', 30_000);

    spendNoticeWatch($this->company);

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe([])
        ->and(spendNoticeMode($this->company)[0])->toBe(CompanyMode::Trial)
        ->and($alarms)->toHaveCount(1)
        ->and($alarms[0][0])->toContain('Chybí kurz');
});

it('placené volání modelu zařadí hlídání a oznámení přijde až z fronty, mimo volání', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    spendNoticeUnderSoftCapByOneCall($this->company);

    expect(ModelCallRecords::callFor($this->company)->text())->toBe('ok')
        ->and(spendNoticeTexts($this->company, $this->owner->id))->toBe([])
        ->and(CompanySpends::queue()->count())->toBe(1);

    CompanySpends::work();

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap'))
        ->and(CompanySpends::queue()->count())->toBe(0);
});

it('hlídání přežije rollback tahu: zařazuje se mimo jeho transakci', function () {
    CompanySpends::rate('2026-10-01', 20_000);
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    spendNoticeUnderSoftCapByOneCall($this->company);

    DB::beginTransaction();
    ModelCallRecords::callFor($this->company);
    DB::rollBack();
    CompanySpends::work();

    expect(spendNoticeTexts($this->company, $this->owner->id))->toBe(spendNoticesOf('soft_cap'));
});

it('volání bez útraty hlídání nezařadí', function () {
    FakeModel::swap([Reply::withText('ok')]);

    ModelCallRecords::callFor($this->company);

    expect(CompanySpends::queue()->count())->toBe(0);
});

it('hlídání, které nejde zařadit, neshodí volání modelu: jen alarm', function () {
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    $alarms = CompanySpends::captureAlarms();
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table queue_jobs rename to queue_jobs_off');

    try {
        $reply = ModelCallRecords::callFor($this->company);
    } finally {
        $owner->statement('alter table queue_jobs_off rename to queue_jobs');
    }

    expect($reply->text())->toBe('ok')
        ->and(CompanySpends::costOf($this->company))->toBe(2000)
        ->and(array_column($alarms->getArrayCopy(), 0))->toHaveCount(1)
        ->and($alarms[0][0])->toContain('nezařadilo')
        ->and($alarms[0][1])->toMatchArray(['company_id' => $this->company->id]);
});

it('hlídání, které selže i po opakování, pošle alarm provozovateli', function () {
    $alarms = CompanySpends::captureAlarms();

    (new WatchCompanySpend($this->company->id))->failed(new RuntimeException('databáze spadla'));

    expect($alarms)->toHaveCount(1)
        ->and($alarms[0][0])->toContain('selhalo')
        ->and($alarms[0][1])->toBe(['company_id' => $this->company->id, 'failure' => RuntimeException::class]);
});

it('pilotní firma po tvrdém stropu přejde do úsporného režimu a další měsíc je opět aktivní', function () {
    Subscriptions::start($this->company);
    CompanySpends::spentToday($this->company, 300);
    spendNoticeWatch($this->company);

    expect(spendNoticeMode($this->company))->toBe([CompanyMode::Reduced, 'hard_cap', CompanyMode::Active]);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 01:00', 'Europe/Prague'));
    $this->artisan('companies:reduced-mode-return')->assertSuccessful();
    expect(spendNoticeMode($this->company))->toBe([CompanyMode::Active, null, null]);
});
