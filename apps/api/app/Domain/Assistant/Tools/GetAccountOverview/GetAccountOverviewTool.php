<?php

namespace App\Domain\Assistant\Tools\GetAccountOverview;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\SumsMoney;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Domain\Subscriptions\Overview\AccountOverview;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Čtecí nástroj `get_account_overview` (#1631, story #82 UC-2, „kolik mi zbývá minut“, „proč šetříš“): Bára odpoví
 * na dotaz o účtu číslem z přehledu účtu ({@see AccountOverview}, jediný dotaz, který čte i obrazovka Účet, #1630),
 * nic si nevymýšlí ani nepřepočítává. Výsledek jde ve tvaru k vyslovení ({@see AccountSpoken}) jako zdroj čísla
 * ({@see SourcedResult}) a odpověď jde přes kontrolu částek ({@see SumsMoney}). Pokyny pro model jsou v popisu nástroje,
 * ne ve výsledku: popis model vidí v každém tahu, výsledek jen v tom, kde ho nástroj vrátil. Argument nemá, účet je
 * vždy firmy tahu. Čtení nic nezapisuje; role se nerozlišují (účet čte každý uživatel firmy). Jen režim řemeslník,
 * zákazník nástroj nemá.
 */
final readonly class GetAccountOverviewTool implements Free, SumsMoney
{
    public const string NAME = 'get_account_overview';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Přečte účet firmy řemeslníka: tarif, kolik minut je v ceně, strop doplatku, kolik Bára tento měsíc stála proti stropům útraty a jestli Bára šetří a proč. '
        .'Použij ho na otázku řemeslníka na jeho účet (třeba „kolik mi zbývá minut“, „proč šetříš“, „kolik jsi mě stála“, „jaký mám tarif“); číslo o účtu neříkej odjinud ani z hlavy. '
        .'Nic nepřepočítávej ani nezaokrouhluj, částky řekni tak, jak jsou. Odpověz číslem a jednou větou, co z něj plyne, a u jiných údajů než minuty odkaž řemeslníka na stránku Účet v aplikaci. '
        .'Když je minutes.counted false, minuty se zatím nepočítají a nikdo neví, kolik jich zbývá ani kolik jich padlo (used a left jsou null): využití se zatím neměří, řekni to a řekni jen, kolik jich je v ceně (included); na Účet u minut neodkazuj. '
        .'model_spend.spent je kolik Bára tento měsíc stála; null znamená, že se zatím nedá spočítat, řekni to a částku si nedomýšlej. '
        .'model_spend.state: below je pod stropy, soft je měkký strop překročený nebo útrata neznámá, hard je tvrdý strop. '
        .'reduced_mode true znamená úsporný režim, který platí i pro obsluhu zákazníků; jen tehdy ho smíš říct. extras_paused true znamená, že Bára teď nedělá některé věci navíc, protože je útrata nad měkkým stropem nebo ji nezná. '
        .'Když je spent null, neříkej, že je strop překročený, a úsporný režim nezmiňuj, pokud reduced_mode není true: řekni, že některé věci navíc teď nedělá, protože útratu nezná. '
        .'mode je stav firmy: trial je zkušební období, active běží, reduced je úsporný režim. Na otázku, proč Bára šetří, řekni stav a důvod z mode_reason: '
        .'trial_end je konec zkušebního období, hard_cap tvrdý strop útraty za model, payment_failed neprošlá platba, account_deletion účet ke smazání; bez mode_reason ho nevymýšlej. '
        .'Když payments_enabled je false, platby v aplikaci se zatím neplatí a o ceně předplatného nemluv. Nástroj nic nemění, strop doplatku ani tarif jím nezměníš.';

    public const string NOT_LOADED = 'Účet se nenačetl, řekni řemeslníkovi, že ho teď nevidíš, a žádné číslo nehádej.';

    private const string SCHEMA = '{"type":"object","properties":{}}';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return CompanyContext::run($run->turn->companyId, function (): ToolOutcome {
            $company = Company::current();

            try {
                $account = app(AccountOverview::class)->of($company);
            } catch (Rejection|ModelNotFoundException) {
                return ToolOutcome::error(self::NOT_LOADED);
            }

            // Mezi zprávami se může změnit útrata i stav firmy: výsledek se v paměti nástrojů nepřehraje (#1663).
            return SourcedResult::of(self::NAME, AccountSpoken::of($account, $company->timezone, app(ReducedModeInEffect::class)->for($company->id)))->inputOnly();
        });
    }
}
