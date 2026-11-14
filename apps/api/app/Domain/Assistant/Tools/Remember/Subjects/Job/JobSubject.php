<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects\Job;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\Remember\Subjects\Person\PersonSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;

/**
 * Paměť o zakázce („klíče jsou pod rohožkou“ u Svobody). Řemeslník zakázku jmenuje zákazníkem,
 * proto se hledá přes něj ({@see PersonSubject}): má-li jednu otevřenou zakázku, je to ona.
 * Má-li jich víc, Bára je dostane na výběr a pošle `job_id`; kód ověří, že je mezi jeho otevřenými.
 */
final readonly class JobSubject implements RememberSubject
{
    private const string NO_JOB = 'Tenhle člověk nemá otevřenou zakázku. Nic se neuložilo. Když to platí o něm samotném, pošli remember znovu se subject person, jinak se řemeslníka zeptej, kam to patří.';

    private const string MANY_JOBS = 'Nic se neuložilo. Člověk má víc otevřených zakázek: když je z řemeslníkovy věty jasné, které se to týká, pošli remember znovu s jejím job_id, jinak se ho zeptej.';

    private const string NOT_OPEN_JOB = 'Tahle zakázka není mezi otevřenými zakázkami toho člověka. Nic se neuložilo; pošli remember znovu bez job_id.';

    public function __construct(private PersonSubject $person) {}

    public function name(): string
    {
        return MemorySubject::Job->value;
    }

    public function resolve(ToolCall $call, ToolRun $run): string|ToolOutcome
    {
        $personId = $this->person->resolve($call, $run);
        if ($personId instanceof ToolOutcome) {
            return $personId;
        }
        // Zapamatování je v rozhovoru s řemeslníkem: vidí i zakázku, která čeká na jeho kontrolu (#738).
        $jobs = app(CustomerJobs::class)->forTradesman();
        $jobId = $call->input['job_id'] ?? null;
        if (is_string($jobId) && $jobId !== '') {
            return $jobs->openId($personId, $jobId) ?? ToolOutcome::error(self::NOT_OPEN_JOB);
        }
        $open = $jobs->open($personId);

        return match (count($open)) {
            0 => new ToolOutcome(self::NO_JOB),
            1 => $open[0]['id'],
            // Název zakázky může být od zákazníka, proto jde Báře v obalu se zdrojem.
            default => new ToolOutcome(SourcedResult::of(RememberTool::NAME, ['jobs' => $open])->text."\n\n".self::MANY_JOBS),
        };
    }

    public function savedTo(Memory $memory): array
    {
        $job = Job::query()->with('customer.identifiers')->find($memory->job_id);

        return ['about' => 'zakázka', 'title' => $job?->title, 'customer' => $job?->customer?->shownName()];
    }
}
