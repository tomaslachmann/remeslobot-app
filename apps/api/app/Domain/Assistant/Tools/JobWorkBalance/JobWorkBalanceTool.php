<?php

namespace App\Domain\Assistant\Tools\JobWorkBalance;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\SumsMoney;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Drawer\Records\OfferedRecords;
use App\Domain\Jobs\Finances\JobWorkBalance;
use App\Support\Tenancy\CompanyContext;

/**
 * Čtecí nástroj `job_work_balance(job_id)` (#1467, story #65 UC-7, „kolik mi u Nováka zbývá na práci“): kolik je u zakázky
 * vyfakturováno, kolik jsou zapsané náklady a kolik zbývá na práci. Počítá kód ({@see JobWorkBalance}, jediná definice, kterou
 * čte i detail zakázky), Bára nic nepřepočítává; částky dostane jen ve tvaru k vyslovení a odpověď jde přes kontrolu
 * částek ({@see SumsMoney}). Výsledek říká použitý základ (u plátce bez DPH, jinak celkem), příznak „nic nevyfakturováno“
 * a neúplnost; věty o tom si Bára formuluje sama. Náklady vidí jen vlastník; zakázku z `job_id` ověřuje
 * {@see JobPerson::knownJobId()}. Jen režim řemeslník, zákazník nástroj nemá. U zakázky vymazaného zákazníka s doklady
 * nic nespočítá (#297, {@see self::ERASED}); detail zakázky v aplikaci čte {@see JobWorkBalance} dál celý.
 */
final readonly class JobWorkBalanceTool implements Free, SumsMoney
{
    public const string NAME = 'job_work_balance';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Spočítá u zakázky, kolik je vyfakturováno, kolik jsou zapsané náklady a kolik zbývá na práci (vyfakturováno minus náklady). '
        .'Použij ho na otázku, kolik řemeslníkovi u zakázky zbývá na práci nebo jak na tom zakázka je. Počítá kód, ty nic nepřepočítávej. '
        .'job_id je id zakázky z search_records nebo list_records nad druhem jobs nebo z výsledku jiného nástroje. '
        .'Hodiny nevymáhej a žádné si nedomýšlej; když řemeslník sám řekne hodiny u zakázky (třeba „6 hodin u Nováků“), i v dalším tahu po přečtení zůstatku, ukaž navíc skutečnou hodinovku: '
        .'zavolej job_work_balance a remaining dělené těmi hodinami spočítej nástrojem calculate, ne z hlavy, jen z kladného remaining; jinak řekni, že na práci nic nezbývá; když je complete false, je neúplná i hodinovka. '
        .'Jiný zisk než zbývá na práci neslibuj.';

    /** TODO(#746): text pro model bez evalu. */
    private const string USE = 'Spočítal to kód, ty nic nepřepočítávej ani nezaokrouhluj; částky řekni tak, jak jsou. basis říká, z čeho se počítalo: without_vat částky bez DPH, with_vat celkové částky; řekni to. '
        .'Když je nothing_invoiced, nic zatím není vyfakturováno a remaining jsou jen náklady se záporným znaménkem. Když complete je false, výsledek je neúplný: gaps říká, kolik nákladů nemá jistou částku (unclear_costs) '
        .'nebo kolik účtenek nemá zapsané DPH a vstoupily celou částkou (costs_without_vat_base); řekni to. Náklady v jiných měnách (other_currencies) v rozdílu nejsou, řekni je zvlášť. '
        .'Přehled je pro řemeslníka, ne pro daně; daně řeší účetní.';

    public const string NOT_OWNER = 'Náklady a peníze zakázky vidí jen vlastník firmy, nic se nespočítalo. Řekni řemeslníkovi, že tohle vidí jen vlastník; neříkej, že nic není.';

    /**
     * Zakázka vymazaného zákazníka (#297): doklady Bára sama nesčítá, takže zůstatek nespočítá a řekne, kolik dokladů
     * v něm chybí ({@see OfferedRecords::HIDDEN}); řemeslník má čísla v detailu zakázky. TODO(#746): text pro model bez evalu.
     */
    public const string ERASED = 'Zůstatek zakázky se nespočítal, protože by byl bez jejích dokladů; řemeslník ho má v aplikaci v detailu zakázky. ';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":"string","description":"ID zakázky z search_records nebo list_records nad druhem jobs."}'
        .'},"required":["job_id"]}';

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
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ToolOutcome {
            $jobId = JobPerson::knownJobId($call, $run->turn);
            if ($jobId === null) {
                return ToolOutcome::error('Nic se nespočítalo: '.JobPerson::NOT_FOUND);
            }
            if (! CompanyRoles::ownerActs($run->actor())) {
                return ToolOutcome::error(self::NOT_OWNER);
            }

            $hidden = ErasedCustomerDocuments::of(Document::query()->where('job_id', $jobId)->where('state', Document::ISSUED))->count();
            if ($hidden > 0) {
                return ToolOutcome::error(self::ERASED.sprintf(OfferedRecords::HIDDEN, $hidden));
            }

            try {
                $balance = JobWorkBalance::of($run->actor(), $jobId)->spoken();
            } catch (Rejection $failure) {
                return ToolOutcome::error('Nic se nespočítalo: '.$failure->getMessage());
            }

            // Mezi zprávami může přijít doklad, platba nebo náklad: výsledek se v paměti nástrojů nepřehraje (#1663).
            return SourcedResult::of(self::NAME, [...$balance, 'use' => self::USE])->inputOnly();
        });
    }
}
