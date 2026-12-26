<?php

namespace App\Domain\HandoverProtocols\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDrafted;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Založí nepodepsaný předávací protokol u zakázky (#279, story #55 UC-8). Nic neodchází a jde upravit i zahodit, takže
 * ho řemeslník i Bára za něj založí rovnou; zákazník protokoly nezakládá. Zakázka musí jít podpisem dokončit, nebo už
 * dokončená být (protokol ji pak jen doloží); ztracenou ani zrušenou předat nejde. Na zakázku je nejvýš jeden
 * nepodepsaný protokol: další se odmítne s ID toho rozpracovaného.
 */
final readonly class DraftHandoverProtocol implements Action, ConcernsCustomer, CustomerNever, FreeForUser, PersonalInput
{
    public const string JOB_CLOSED = 'handover_job_closed';

    public const string UNSIGNED_EXISTS = 'handover_protocol_unsigned_exists';

    public function __construct(public string $jobId, public HandoverContent $content) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    public static function personalInput(): array
    {
        return ['content'];
    }

    /**
     * @throws Rejection zakázka jde jen uzavřít jinak než dokončením, rozpracovaný protokol už je, obsah mimo meze, vymazaný zákazník
     * @throws ConflictException zakázka mezitím přešla na jiného zákazníka
     * @throws ModelNotFoundException cizí nebo neexistující zakázka (404)
     */
    public function handle(ActionContext $context): array
    {
        // Popis práce jsou volná slova: k zakázce vymazaného zákazníka protokol nevznikne (#1569).
        $job = JobCustomer::lockForText($this->jobId, $this->content->work);
        $closed = self::closedJob($job);
        if ($closed !== null) {
            throw $closed;
        }
        $unsigned = HandoverProtocol::query()->where('job_id', $job->id)->whereNull('signed_at')->value('id');
        if (is_string($unsigned)) {
            throw new Rejection(self::UNSIGNED_EXISTS, 'U zakázky už je rozpracovaný protokol, uprav ho.', ['protocol_id' => $unsigned]);
        }
        $content = $this->content->checked($job->id);
        $protocol = HandoverProtocol::query()->create([
            'job_id' => $job->id, 'version' => 1, 'work' => $content->work, 'reservations' => $content->reservations,
        ]);
        $content->writePhotos($protocol);

        return $protocol->recorded($context, HandoverProtocolDrafted::class, ['photo_count' => count($content->photoFileIds)]);
    }

    /** Odmítnutí zakázky, kterou jde uzavřít jen jinak než dokončením (ztracená, zrušená); jinak `null`. */
    public static function closedJob(Job $job): ?Rejection
    {
        if ($job->status === JobStatus::Completed || app(JobStatusPolicy::class)->allows($job->status, JobStatus::Completed)) {
            return null;
        }

        return new Rejection(self::JOB_CLOSED, 'Ztracenou nebo zrušenou zakázku nejde předat protokolem.', ['status' => $job->status->value]);
    }
}
