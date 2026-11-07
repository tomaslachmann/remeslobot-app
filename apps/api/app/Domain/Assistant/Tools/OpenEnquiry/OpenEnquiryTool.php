<?php

namespace App\Domain\Assistant\Tools\OpenEnquiry;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnCustomer;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Support\Tenancy\CompanyContext;

/**
 * Poptávka z nové žádosti zákazníka `open_enquiry(title)` (#445, zakladatel 4. 11. 2026: „Ano,
 * z každé nové žádosti“): když zákazník chce novou práci a žádná jeho otevřená zakázka
 * (`open_jobs`) k ní nepatří, parťák založí poptávku i bez podržení termínu. Založení je tatáž
 * volná akce {@see OpenEnquiry} jako u podržení ({@see HoldAppointmentTool}), žádná druhá cesta.
 *
 * Zákazník a zdroj poptávky jsou z tahu ({@see TurnCustomer}), nikdy argument modelu; model dává
 * jen název. Ke které zakázce žádost patří, posuzuje model podle `open_jobs` (G5), kód to nehádá.
 * Řemeslník poptávku vidí hned: tah v režimu zákazníka končí předáním řemeslníkovi a založení je
 * krok tahu s odkazem na akci (deník). Obnovené volání (stejný klíč) vrátí tutéž poptávku.
 *
 * Třída nástroje je zápis bez dopadu ven (`write_internal`): poptávka zákazníkovi nic neslibuje,
 * přijetí i odmítnutí rozhoduje řemeslník. V režimech zákazníka je to druhý zápis z allowlistu
 * vedle `note_from_customer` (#445, upřesnění ADR 0041).
 */
final readonly class OpenEnquiryTool implements TurnTool
{
    public const string NAME = 'open_enquiry';

    private const string DESCRIPTION = 'Založí poptávku, když zákazník chce novou práci a žádná jeho otevřená zakázka '
        .'z open_jobs k ní nepatří; řemeslník ji uvidí hned. Na dotaz k zakázce, kterou zákazník už má, ji nezakládej. '
        .'Chce-li zákazník k nové práci i termín, stačí hold_appointment s job_id null: poptávku založí sám.';

    public const string NO_CUSTOMER = 'Zákazník v místnosti není známý, poptávku mu založit nejde. Nic se nezaložilo; poptávku založí řemeslník z předání.';

    /** Instruktivní výsledek pro model: co vzniklo a jak s tím pokračovat (návrh §1.3). */
    public const string OPENED = 'Poptávka „%s“ je založená (job_id %s), řemeslník ji vidí. Zákazníkovi neslibuj cenu ani termín; '
        .'termín k ní podržíš nástrojem hold_appointment s tímto job_id.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object([
            'title' => ['type' => 'string', 'description' => 'Krátký název poptávky: co zákazník chce (třeba „Výměna baterie v koupelně“).'],
        ]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return OpenEnquiry::class;
    }

    /** Zákazníka dává tah (rozsah režimu), ne argument modelu. */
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
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $customer = CompanyContext::run($run->turn->companyId, fn () => TurnCustomer::of($run->turn));
        if ($customer === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        $title = is_string($call->input['title'] ?? null) ? trim($call->input['title']) : '';
        $result = app(Actions::class)->run($run->actor(), new OpenEnquiry($customer->customerId, $title, $customer->sourceChannel), $run->idempotencyKey);
        $jobId = $result->data['job_id'] ?? null;

        return ToolOutcome::fromAction($result, $result->ok() && is_string($jobId)
            ? sprintf(self::OPENED, $title, $jobId)
            : "Poptávku nešlo založit: {$result->reason}");
    }
}
