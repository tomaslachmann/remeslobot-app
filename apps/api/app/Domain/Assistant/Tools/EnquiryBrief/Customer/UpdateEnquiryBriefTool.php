<?php

namespace App\Domain\Assistant\Tools\EnquiryBrief\Customer;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\OpenJobs\OpenJobBriefs;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EnquiryBrief\EnquiryBriefWrite;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápis poptávky ze strany zákazníka `update_enquiry_brief(job_id, about, open)` (#1197, návrh #1196 §3.3): Bára
 * po zprávě zákazníka přepíše, o co jde a co je otevřené. Zakázka musí být mezi otevřenými zakázkami zákazníka
 * místnosti, stejně jako u ostatních zápisů k zakázce (#1188, {@see CustomerJobs::openId()}); zákazník je vždy
 * zákazník místnosti, nikdy argument modelu. Píše se až po ostatních nástrojích tahu ({@see NotesTool}).
 * Zapisuje společným {@see EnquiryBriefWrite} jako strana firmy (`update_job_brief`).
 *
 * Další tah zákazníka zápis čte v kontextu u rozdělaných zakázek ({@see OpenJobBriefs}). Režim telefon
 * má nástroj stejně jako zákazník (#1197 část 2).
 *
 * Řemeslník zápis vidí na kartě poptávky, nebo na kartě termínu, která ji zastupuje ({@see TurnEnquiryCards}, #1198).
 *
 * TODO(#746): živé ověření #1198 na Haiku (21. 11. 2026): v jednom z pěti případů (malování v Brně bez ulice) `open`
 * o chybějící adrese nic neřekl. Kvalita modelu, případ do evalu.
 */
final readonly class UpdateEnquiryBriefTool implements NotesTool, OwnWording
{
    public const string NAME = 'update_enquiry_brief';

    public const string NOT_OPEN = CustomerJobs::NOT_OPEN.' Zápis se neuložil; pošli job_id z open_jobs v kontextu, z list_jobs nebo z create_enquiry.';

    private const string DESCRIPTION = 'Přepíše celý zápis poptávky u otevřené zakázky zákazníka: krátké poznámky, ze kterých řemeslník pozná, '
        .'o co jde, a nemusí zákazníkovi volat kvůli tomu, co jsi mohla zjistit ty. Čte ho i tvůj další tah. Volej ho až po všech '
        .'ostatních nástrojích tahu, těsně před odpovědí, ať v něm je, co jsi zjistila. Bez dopadu ven, zákazník ho nevidí; '
        .'cenu, čas ani slib o něj neopřeš. Z interního zápisu firmy (company_brief) do něj nic nepřepisuj.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, EnquiryBriefWrite::schema(
            'Otevřená zakázka zákazníka (z open_jobs v kontextu, z list_jobs nebo z create_enquiry).',
            'O co jde: co zákazník chce a co se o tom ví, jeho slovy a stručně.',
            'Co je otevřené: co ještě nevíš, co zákazník nechtěl nebo nevěděl říct, na co se čeká a na kom. Prázdné, když nic.',
        ));
    }

    public function riskType(): string
    {
        return KeepEnquiryBrief::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $input = $call->input['job_id'] ?? null;
        $jobId = CompanyContext::run($run->turn->companyId, function () use ($run, $input): ?string {
            $customer = RoomCustomer::of($run->turn->subjectId);

            return $customer === null || ! is_string($input) ? null : app(CustomerJobs::class)->openId($customer, $input);
        });

        return $jobId === null ? ToolOutcome::error(self::NOT_OPEN) : EnquiryBriefWrite::run($call, $run, $jobId, BriefSide::Customer);
    }
}
