<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * {@see TurnTool::person()} nástroje nad zakázkou z argumentu `job_id`: zákazník načtené zakázky,
 * nikdy argument modelu. Zakázku cizího zákazníka tak brána odmítne (`OTHER_CUSTOMER`). Bez zakázky
 * (žádné nebo neznámé `job_id`) je to zákazník místnosti tahu; nástroj pak sám řekne, že zakázku
 * nezná. Jedno místo pro nástroje podržení i stavu zakázky.
 */
final class JobPerson
{
    /**
     * Konec věty pro model, když `job_id` z argumentu ve firmě tahu není ({@see knownJobId()}): vymyšlené id, nebo id
     * z paměti nástrojů, které zakázka není. Nástroj před ni dá svůj začátek věty (#1665).
     *
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string NOT_FOUND = 'zakázku s tímhle job_id ve firmě nenajdu. Najdi ji přes search_records a pošli její job_id.';

    public static function of(ToolCall $call, AssistantTurn $turn): ?string
    {
        return self::ofJob($call, $turn) ?? CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    /**
     * Zákazník zakázky z `job_id` bez náhrady místností, nebo `null`. Pro nástroje tahu, který místnost
     * nemá (řemeslník, Hlídač): subjekt tam je rozhovor, ne místnost.
     */
    public static function ofJob(ToolCall $call, AssistantTurn $turn): ?string
    {
        $jobId = self::jobId($call);

        return $jobId === null ? null : CompanyContext::run($turn->companyId, fn (): ?string => Job::query()->find($jobId)?->customer_person_id);
    }

    /**
     * `job_id` z argumentu, když zakázka ve firmě tahu je (cizí firmu RLS skryje), jinak `null`. Jedno místo
     * pro nástroje, které zakázku z argumentu ověřují (platba, účtenka, upřesnění nákladu).
     */
    public static function knownJobId(ToolCall $call, AssistantTurn $turn): ?string
    {
        $jobId = self::jobId($call);

        return $jobId !== null && CompanyContext::run($turn->companyId, fn (): bool => Job::query()->whereKey($jobId)->exists()) ? $jobId : null;
    }

    /**
     * `job_id` z argumentu jako UUID malými písmeny, nebo `null`. Přijme holé ID i adresu záznamu `jobs/…`, jak ji
     * model vidí v řádcích `search_records` a `get_record` ({@see RecordAddress::idOf()}, review #1658 S2).
     */
    public static function jobId(ToolCall $call): ?string
    {
        $jobId = $call->input['job_id'] ?? null;
        $id = is_string($jobId) ? RecordAddress::idOf($jobId, JobsRecordKind::NAME) : null;

        return $id !== null && Str::isUuid($id) ? strtolower($id) : null;
    }
}
