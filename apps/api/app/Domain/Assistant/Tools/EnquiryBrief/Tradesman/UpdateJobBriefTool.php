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
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápis poptávky ze strany firmy `update_job_brief(job_id, about, open)` (#1197 část 2): Bára přepíše zápis
 * rozdělané zakázky, když se o ní dozví od řemeslníka, nebo když Hlídač pozná, že se něco otevřeného uzavřelo.
 * Současný zápis čte ve čtení zakázky `get_record` (druh záznamu zakázek, klíč `enquiry_brief`), takže
 * nepřepisuje naslepo. Strana zákazníka má vlastní nástroj (#715); obě jdou společným {@see EnquiryBriefWrite}.
 * Zakázka je kterákoli zakázka firmy (RLS); uzavřenou odmítne akce.
 *
 * Řemeslník zápis vidí na kartě poptávky, nebo na kartě termínu, která ji zastupuje ({@see TurnEnquiryCards}, #1198).
 */
final readonly class UpdateJobBriefTool implements NotesTool
{
    public const string NAME = 'update_job_brief';

    public const string UNKNOWN_JOB = 'Takovou zakázku firma nemá. Zápis se neuložil; pošli job_id zakázky, o které je řeč.';

    private const string DESCRIPTION = 'Přepíše celý zápis poptávky u rozdělané zakázky: krátké poznámky o tom, o co jde a co je otevřené. '
        .'Čteš ho i v rozhovoru se zákazníkem a řemeslník ho vidí na kartě, proto do něj patří jen to, co se týká poptávky: '
        .'nic interního o ceně, zákazníkovi ani firmě, aby se to do rozhovoru se zákazníkem nedostalo. '
        .'Současný zápis je ve čtení zakázky (get_record, enquiry_brief): přečti ho a nech v něm, co dál platí, přepisuje se celý. '
        .'Volej ho až po ostatních nástrojích tahu.';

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

        return $known ? EnquiryBriefWrite::run($call, $run, $jobId) : ToolOutcome::error(self::UNKNOWN_JOB);
    }
}
