<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\GetAccountOverview\GetAccountOverviewTool;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Subscriptions;

/*
 * `get_account_overview` (#1631, story #82 UC-2): Bára odpoví na dotaz o účtu číslem z přehledu účtu (#1630, jeden dotaz
 * pro obrazovku i pro Báru), ve tvaru k vyslovení a jako zdroj čísla. Jen režim řemeslník. Pokyny pro model jsou v popisu
 * nástroje, který model vidí v každém tahu, ne ve výsledku.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „kolik mi zbývá minut“ | minuty v ceně; minuty se zatím nepočítají (#321), takže `counted: false` a `used` i `left` výslovně `null` (z výsledku nejde vyčíst „zbývá 30“) |
 * | „proč šetříš“ | `reduced_mode` a `extras_paused`, stav stropu, stav firmy a důvod z účtu |
 * | útrata bez kurzu ČNB | `spent` je `null`, nic se neodhaduje |
 * | platby vypnuté (pilot) | `payments_enabled: false`, řádek platby chybí |
 * | platby zapnuté | cena s DPH k vyslovení a konec zkoušky |
 * | zákazník se ptá na cenu Remeslobotu | nástroj nemá (jen režim řemeslník) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Subscriptions::payments();
    TradesmanTurns::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    $this->scene = Appointments::scene();
    Subscriptions::start($this->scene->company);
});

function accountBody(Appointments $scene): array
{
    $result = RecordTools::ask($scene, GetAccountOverviewTool::NAME, []);

    expect($result['error'])->toBeFalse();
    $decoded = json_decode($result['text'], true, flags: JSON_THROW_ON_ERROR);
    expect($decoded['source'])->toBe(GetAccountOverviewTool::NAME);

    return $decoded['body'];
}

it('minuty se zatím nepočítají: Bára dostane, kolik jich je v ceně, a že se nepočítají, ne nulu využitých', function () {
    $subscription = Subscriptions::of($this->scene->company);

    $body = accountBody($this->scene);

    expect($body['plan'])->toBe($subscription->plan)
        ->and($body['minutes'])->toBe(['included' => $subscription->minutes_included, 'used' => null, 'left' => null, 'counted' => false])
        ->and($body['overage_cap'])->toBe(number_format($subscription->overage_cap / 100, 0, ',', ' ').' Kč');
});

it('útrata modelu proti stropům a stav jdou ve tvaru k vyslovení, haléře modelu nejdou', function () {
    CompanySpends::spentToday($this->scene->company, 150);

    $result = RecordTools::ask($this->scene, GetAccountOverviewTool::NAME, []);
    $body = json_decode($result['text'], true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($body['model_spend'])->toBe(['spent' => '150 Kč', 'soft_cap' => '100 Kč', 'hard_cap' => '300 Kč', 'state' => 'soft'])
        ->and($body['mode'])->toBe('trial')->and($body['mode_reason'])->toBeNull()->and($body['extras_paused'])->toBeTrue()->and($body['reduced_mode'])->toBeFalse()
        ->and($result['text'])->not->toContain('15000')->not->toContain('30000');
});

it('úsporný režim z tvrdého stropu: stav firmy, důvod i stav stropu z účtu', function () {
    CompanyActions::run($this->scene->company, SwitchReducedMode::enter(HardCapReason::NAME));

    $body = accountBody($this->scene);

    expect($body['mode'])->toBe('reduced')->and($body['mode_reason'])->toBe('hard_cap')->and($body['model_spend']['state'])->toBe('hard')->and($body['reduced_mode'])->toBeTrue();
});

it('bez kurzu ČNB je útrata neznámá a nic se neodhaduje', function () {
    CompanySpends::spent($this->scene->company, (string) $this->scene->company->today(), 50 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);

    $body = accountBody($this->scene);

    // Útrata neznámá: strop je z opatrnosti `soft` a věci navíc jsou pozastavené, úsporný režim ale neplatí.
    expect($body['model_spend']['spent'])->toBeNull()->and($body['model_spend']['state'])->toBe('soft')->and($body['extras_paused'])->toBeTrue()->and($body['reduced_mode'])->toBeFalse();
});

it('pod stropy a ve zkušebním období nic nepozastaveno', function () {
    $body = accountBody($this->scene);

    expect($body['extras_paused'])->toBeFalse()->and($body['reduced_mode'])->toBeFalse();
});

it('úsporný režim z konce zkoušky: úsporný režim platí, věci navíc ale nejsou pozastavené', function () {
    CompanyActions::run($this->scene->company, SwitchReducedMode::enter(TrialEndReason::NAME));

    $body = accountBody($this->scene);

    expect($body['reduced_mode'])->toBeTrue()->and($body['extras_paused'])->toBeFalse()->and($body['model_spend']['state'])->toBe('below');
});

it('platby vypnuté (pilot): řádek platby chybí a nástroj to říká příznakem', function () {
    Subscriptions::payments(false);
    $body = accountBody($this->scene);

    expect($body['payments_enabled'])->toBeFalse()->and($body)->not->toHaveKey('payment');
});

it('platby zapnuté: cena s DPH k vyslovení a konec zkušebního období ve dni firmy', function () {
    $subscription = Subscriptions::of($this->scene->company);

    $body = accountBody($this->scene);

    expect($body['payments_enabled'])->toBeTrue()
        ->and($body['payment'])->toBe([
            'price_with_vat' => '603,79 Kč',
            'billing_period' => $subscription->billing_period,
            'trial_ends_on' => (string) $this->scene->company->timezone->localDate($subscription->trial_ends_at),
        ]);
});

it('firma bez předplatného: nástroj řekne, že účet nenačetl, a nic nehádá', function () {
    DB::connection(Connections::OWNER)->table('subscriptions')->where('company_id', $this->scene->company->id)->delete();

    $result = RecordTools::ask($this->scene, GetAccountOverviewTool::NAME, []);

    expect($result['error'])->toBeTrue()->and($result['text'])->toBe(GetAccountOverviewTool::NOT_LOADED);
});

it('pokyny pro model jsou v popisu nástroje, ne ve výsledku, a nástroj mají jen řemeslník', function () {
    $tool = new GetAccountOverviewTool;
    $description = $tool->definition()->description;
    $text = RecordTools::ask($this->scene, GetAccountOverviewTool::NAME, [])['text'];

    expect($description)->toContain('minutes.counted')->toContain('neměří')->not->toContain('aplikace to také neukazuje')->toContain('reduced_mode')->toContain('extras_paused')->toContain('mode_reason')->toContain('model_spend.spent')->toContain('payments_enabled')
        ->and($text)->not->toContain('řekni')->not->toContain('nehádej')
        ->and($tool->modes())->toBe([AssistantMode::Tradesman]);
});

it('výsledek se v dalším tahu nepřehraje: paměť nástrojů dostane jen vstup volání (útrata a stav firmy se mezi zprávami mění)', function () {
    $tool = new GetAccountOverviewTool;
    $call = new ToolCall('call_direct', GetAccountOverviewTool::NAME, '{}');
    $run = RecordTools::run($this->scene, AssistantMode::Tradesman, $this->scene->tradesman());
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });
    $outcome = $tool->run($call, $run);
    fwrite(STDERR, "\nSQL get_account_overview {$queries}\n");

    expect($outcome->isError)->toBeFalse()->and($outcome->memory->replaysInputOnly)->toBeTrue();
});
