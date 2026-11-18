<?php

namespace App\Domain\Assistant\Tools\OpenEnquiry;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Push\SendPush;
use App\Support\Tenancy\CompanyContext;

/**
 * Nová poptávka `create_enquiry(title, separate_job)` v rozhovoru se zákazníkem (#445, zakladatel 4. 11. 2026:
 * „Ano, z každé nové žádosti“; „Bára založí poptávku, když zákazník chce novou práci a žádná
 * otevřená zakázka k tomu nepatří; řemeslník ji vidí hned“), i bez podržení termínu. Založení jde
 * stejnou volnou akcí {@see OpenEnquiry} jako u podržení, žádná druhá cesta. Zákazník a zdroj jsou
 * z tahu, nikdy argument modelu.
 *
 * Kdy poptávka vznikne, určuje sdílené místo {@see EnquiryOfTurn} (#1188, návrh #1196): má-li zákazník
 * otevřenou zakázku, nástroj nic nezaloží a vrátí ji modelu (upřesnění od zákazníka tak nezaloží druhou
 * poptávku na tutéž práci). Jinou práci téhož zákazníka založí jen `separate_job: true`; jestli jde o jinou
 * práci, pozná model, kód nerozhoduje podle slov (ADR 0041).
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

    public const string EXISTING = 'Když žádost patří k ní (u víc zakázek k jedné z nich), pokračuj s jejím job_id a řemeslník novou zprávu nedostane. '
        .'Jen když zákazník chce jinou práci, zavolej create_enquiry znovu se separate_job: true.';

    private const string DESCRIPTION = 'Založí poptávku, když zákazník chce práci, i bez termínu. Řemeslník o ní dostane zprávu. '
        .'Má-li zákazník otevřenou zakázku, nic nezaloží a vrátí ji: upřesnění, dotaz nebo termín k ní poptávku nezakládá. '
        .'Termín k poptávce podržíš s job_id z výsledku.';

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
            'separate_job' => ['type' => 'boolean', 'description' => 'true jen když zákazník chce jinou práci, než je jeho otevřená zakázka; jinak false.'],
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
        $enquiry = EnquiryOfTurn::forNewWork($run, $this->enquiryKey($run->idempotencyKey), ($call->input['separate_job'] ?? false) === true);
        if (is_string($enquiry)) {
            return ToolOutcome::error($enquiry);
        }

        return $enquiry->existing === [] ? $this->open($call, $run, $enquiry) : new ToolOutcome(self::existing($enquiry->existing));
    }

    /**
     * Založí poptávku, kterou určilo sdílené místo ({@see EnquiryOfTurn}), pod klíčem běhu `$run` a řemeslníkovi
     * založí zprávu. Uložení adresy sem volá s klíčem své poptávky.
     */
    public function open(ToolCall $call, ToolRun $run, EnquiryOfTurn $enquiry): ToolOutcome
    {
        $input = $call->input['title'] ?? null;
        $title = TradesmanProfile::clean(is_string($input) ? $input : null) ?? '';
        $opened = $enquiry->open($run, $title, $run->idempotencyKey);
        $jobId = $opened->data['job_id'] ?? null;
        if (! $opened->ok() || ! is_string($jobId)) {
            return ToolOutcome::fromAction($opened, "Poptávku nešlo založit: {$opened->reason}");
        }
        $persona = CompanyContext::run($run->turn->companyId, fn () => app(AssistantPersonas::class)->of($run->turn->companyId));
        $text = sprintf($persona->gender->pick(...self::NOTICE), $title);
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o nové poptávce');

        return (new ToolOutcome(self::created($jobId), false, $opened->invocationId, $proposalId))->reached(self::REACHED);
    }

    /**
     * Zákazník má otevřenou zakázku a model neřekl, že jde o jinou práci: nic se nezaložilo (#1188). Název je
     * od zákazníka, proto na jednom řádku bez řídicích znaků.
     *
     * @param  non-empty-list<array{id: string, title: string, status: string, has_address: bool}>  $jobs
     */
    public static function existing(array $jobs): string
    {
        $lines = array_map(fn (array $job) => '- '.TradesmanProfile::clean($job['title'])." (job_id {$job['id']})", $jobs);

        return "Nic se nezaložilo: zákazník už má otevřenou zakázku.\n".implode("\n", $lines)."\n".self::EXISTING;
    }

    /** Instruktivní výsledek pro model (návrh §1.3). */
    public static function created(string $jobId): string
    {
        return "Poptávka je založená (job_id {$jobId}) a řemeslník o ní dostal zprávu. Termín k ní podržíš s tímto job_id. Cenu ani termín zákazníkovi neslibuj.";
    }
}
