<?php

namespace App\Domain\Assistant\Tools\EnquiryBrief\Tradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EnquiryBrief\EnquiryBriefWrite;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápis poptávky ze strany firmy `update_job_brief(job_id, about, open, side)` (#1197 část 2, #1580): Bára přepíše zápis
 * rozdělané zakázky, když se o ní dozví od řemeslníka, nebo když Hlídač pozná, že se něco otevřeného uzavřelo.
 * Stranu zápisu (`side`) volí podle obsahu: věcné upřesnění poptávky patří do části pro zákazníka ({@see BriefSide::Customer}),
 * interní poznámky do zápisu firmy ({@see BriefSide::Company}); bez strany nebo s neznámou je to zápis firmy, ten zákazník nevidí.
 * Současné zápisy čte ve čtení zakázky `get_record` (druh záznamu zakázek, klíče `enquiry_brief` a `company_brief`), takže
 * nepřepisuje naslepo. Strana zákazníka má vlastní nástroj (#715); obě jdou společným {@see EnquiryBriefWrite}.
 * Zakázka je kterákoli zakázka firmy (RLS); uzavřenou odmítne akce.
 *
 * Řemeslník zápis vidí na kartě poptávky, nebo na kartě termínu, která ji zastupuje ({@see TurnEnquiryCards}, #1198).
 */
final readonly class UpdateJobBriefTool implements NotesTool
{
    public const string NAME = 'update_job_brief';

    public const string UNKNOWN_JOB = 'Takovou zakázku firma nemá. Zápis se neuložil; pošli job_id zakázky, o které je řeč.';

    private const string DESCRIPTION = 'Přepíše celý zápis u rozdělané zakázky: krátké poznámky o tom, o co jde a co je otevřené. '
        .'Zápis má dvě strany (side): část pro zákazníka (customer), kterou smí vidět, a zápis firmy (company), interní. '
        .'Současné zápisy jsou ve čtení zakázky (get_record, enquiry_brief a company_brief): přečti tu stranu, kterou píšeš, '
        .'a nech v ní, co dál platí, přepisuje se celá. '
        .'Volej ho až po ostatních nástrojích tahu.';

    private const string SIDE = 'Kam zápis patří podle obsahu: customer je věcné upřesnění poptávky (co zákazník chce, rozměry, termíny), '
        .'company interní poznámky (cena, marže, dojem, co si firma myslí). Když si nejsi jistá, company.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, EnquiryBriefWrite::schema(
            'Rozdělaná zakázka firmy.',
            'O co jde: co zákazník chce a co se o tom ví, stručně.',
            'Co je otevřené: co se ještě neví, na co se čeká a na kom. Prázdné, když nic.',
            self::SIDE,
        ));
    }

    public function riskType(): string
    {
        return KeepEnquiryBrief::class;
    }

    /** Zákazník zakázky z `job_id`; neznámá zakázka žádného nemá. Místnost tah téhle strany nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $jobId = JobPerson::jobId($call);
        $known = $jobId !== null && CompanyContext::run($run->turn->companyId, fn (): bool => Job::query()->whereKey($jobId)->exists());

        return $known ? EnquiryBriefWrite::run($call, $run, $jobId, self::side($call)) : ToolOutcome::error(self::UNKNOWN_JOB);
    }

    /** Strana zápisu, kterou Bára zvolila; bez ní nebo s neznámou hodnotou zápis firmy (zákazník ho nevidí). */
    private static function side(ToolCall $call): BriefSide
    {
        $side = $call->input['side'] ?? null;

        return (is_string($side) ? BriefSide::tryFrom($side) : null) ?? BriefSide::Company;
    }
}
