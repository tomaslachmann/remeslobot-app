<?php

namespace App\Domain\Assistant\Tools\OpenEnquiry;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnChannel;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Push\SendPush;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Nová poptávka `create_enquiry(title)` v rozhovoru se zákazníkem (#445, zakladatel 4. 11. 2026:
 * „Ano, z každé nové žádosti“; „Bára založí poptávku, když zákazník chce novou práci a žádná
 * otevřená zakázka k tomu nepatří; řemeslník ji vidí hned“), i bez podržení termínu. Založení jde
 * stejnou volnou akcí {@see OpenEnquiry} jako u podržení, žádná druhá cesta. Zákazník a zdroj jsou
 * z tahu, nikdy argument modelu; ke které zakázce žádost patří, posuzuje model podle `list_open_jobs`.
 *
 * „Vidí hned“ zatím platí jen v datech: tah založí zprávu řemeslníkovi (oznámení, {@see TurnNotice}),
 * stejný druh jako u „proveď a oznam“; nový druh upozornění nevzniká a předání tahu zpráva nenahrazuje.
 * Obnovené volání (stejný klíč) poptávku ani zprávu nezaloží podruhé. Název pochází od zákazníka přes
 * model, proto do zakázky i do zprávy jde jen na jednom řádku bez řídicích znaků.
 *
 * Strop poptávek od zákazníka (3 za den, #235) hlídá akce {@see OpenEnquiry}: nad stropem poptávku nezaloží
 * a model dostane v chybě, ať věc předá řemeslníkovi.
 * Zprávu o nové poptávce dostane telefon jako oznámení z worker jobu push ({@see SendPush}, #245).
 */
final readonly class OpenEnquiryTool implements OpensEnquiry
{
    public const string NAME = 'create_enquiry';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745). */
    public const string REACHED = 'enquiry_opened';

    public const string NO_CUSTOMER = 'Zákazník v místnosti není známý, poptávku založit nejde. Nic se nezaložilo; poptávku založí řemeslník.';

    private const string DESCRIPTION = 'Založí novou poptávku, když zákazník chce novou práci a žádná jeho otevřená '
        .'zakázka z list_open_jobs k ní nepatří, i bez termínu. Řemeslník o ní dostane zprávu. Dotaz k otevřené '
        .'zakázce poptávku nezakládá. Termín k nové práci podržíš s job_id z výsledku.';

    /** Zpráva řemeslníkovi podle rodu persony: ženský, mužský tvar. */
    private const array NOTICE = ['Zákazník chce novou práci, založila jsem poptávku: %s', 'Zákazník chce novou práci, založil jsem poptávku: %s'];

    public function __construct(private TurnNotice $notice) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object([
            'title' => ['type' => 'string', 'description' => 'Krátký název práce, kterou zákazník chce, do 255 znaků.'],
        ]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return OpenEnquiry::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Poptávka má klíč samotného volání; uložení adresy sem volá s klíčem své poptávky. */
    public function enquiryKey(string $callKey): string
    {
        return $callKey;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $input = $call->input['title'] ?? null;
        $title = TradesmanProfile::clean(is_string($input) ? $input : null) ?? '';
        [$customerId, $channel, $persona] = CompanyContext::run($run->turn->companyId, fn () => [
            RoomCustomer::of($run->turn->subjectId),
            TurnChannel::of($run->turn),
            app(AssistantPersonas::class)->of($run->turn->companyId),
        ]);
        if ($customerId === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        $enquiry = app(Actions::class)->run($run->actor(), new OpenEnquiry($customerId, $title, $channel, $run->turn->subjectId, $run->turn->id), $run->idempotencyKey);
        $jobId = $enquiry->data['job_id'] ?? null;
        if (! $enquiry->ok() || ! is_string($jobId)) {
            return ToolOutcome::fromAction($enquiry, "Poptávku nešlo založit: {$enquiry->reason}");
        }
        $text = sprintf($persona->gender->pick(...self::NOTICE), $title);
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o nové poptávce');

        return (new ToolOutcome(self::created($jobId), false, $enquiry->invocationId, $proposalId))->reached(self::REACHED);
    }

    /** Instruktivní výsledek pro model (návrh §1.3). */
    public static function created(string $jobId): string
    {
        return "Poptávka je založená (job_id {$jobId}) a řemeslník o ní dostal zprávu. Termín k ní podržíš s tímto job_id. Cenu ani termín zákazníkovi neslibuj.";
    }
}
