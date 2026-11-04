<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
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
    public static function of(ToolCall $call, AssistantTurn $turn): ?string
    {
        $jobId = $call->input['job_id'] ?? null;

        return CompanyContext::run($turn->companyId, fn () => is_string($jobId) && Str::isUuid($jobId)
            ? (Job::query()->find($jobId)->customer_person_id ?? RoomCustomer::of($turn->subjectId))
            : RoomCustomer::of($turn->subjectId));
    }
}
