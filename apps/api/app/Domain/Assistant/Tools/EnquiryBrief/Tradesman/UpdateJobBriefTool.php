<?php

namespace App\Domain\Assistant\Tools\EnquiryBrief\Tradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EnquiryBrief\EnquiryBriefWrite;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Zápis poptávky ze strany firmy `update_job_brief(job_id, about, open)` (#1197, návrh #1196 §3.3): Bára přepíše
 * zápis rozdělané zakázky, když se o ní dozví od řemeslníka („u Horákové jsem byl, je to dvaadvacet metrů“), nebo
 * když Hlídač pozná, že se něco otevřeného uzavřelo. Strana zákazníka má vlastní nástroj s vlastním popisem
 * (#715); obě jdou stejnou akcí. Zakázka je kterákoli zakázka firmy; uzavřenou odmítne akce.
 */
final readonly class UpdateJobBriefTool implements NotesTool
{
    public const string NAME = 'update_job_brief';

    public const string UNKNOWN_JOB = 'Takovou zakázku firma nemá. Zápis se neuložil; pošli job_id zakázky, o které je řeč.';

    private const string DESCRIPTION = 'Přepíše celý zápis poptávky u rozdělané zakázky: krátké poznámky o tom, o co jde a co je otevřené. '
        .'Čte ho Bára v rozhovoru se zákazníkem i řemeslník na kartě. Přepisuje se celý, tak v něm nech, co dál platí. '
        .'Interní věci o zákazníkovi do něj nepatří, ty patří do paměti. Volej ho až po ostatních nástrojích tahu.';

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

    /** Zákazník zakázky z `job_id`; neznámá zakázka žádného nemá. Místnost tah téhle strany nemá ({@see JobPerson} ji bere jako náhradu). */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $jobId = self::jobId($call);

        return $jobId === null ? null : CompanyContext::run($turn->companyId, fn (): ?string => Job::query()->find($jobId)?->customer_person_id);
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
        $jobId = self::jobId($call);
        $known = $jobId !== null && CompanyContext::run($run->turn->companyId, fn (): bool => Job::query()->whereKey($jobId)->exists());

        return $known ? EnquiryBriefWrite::run($call, $run, $jobId) : ToolOutcome::error(self::UNKNOWN_JOB);
    }

    private static function jobId(ToolCall $call): ?string
    {
        $jobId = $call->input['job_id'] ?? null;

        return is_string($jobId) && Str::isUuid($jobId) ? strtolower($jobId) : null;
    }
}
