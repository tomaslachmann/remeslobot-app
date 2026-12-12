<?php

namespace App\Domain\HandoverProtocols\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Events\EventLog;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRenderFailed;
use App\Domain\HandoverProtocols\HandoverProtocol;
use Illuminate\Support\Facades\DB;

/**
 * Záznam, že PDF podepsaného předávacího protokolu nevzniklo ani po všech pokusech (#1952, vzor
 * `RecordDocumentRenderFailure` z #1452): událost `handover_protocol.pdf_render_failed` pro ruční ověření.
 * Zapisuje jen systém (job renderu). Protokol s hotovým renderem ani protokol, který selhání už má, druhou událost
 * nedostane. Vrací zakázku protokolu, když PDF chybí, jinak `job_id` null.
 */
final readonly class RecordHandoverRenderFailure implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  string  $exception  druh výjimky bez textu ({@see RenderFailures::kind()}) */
    public function __construct(public string $protocolId, public int $attempts, public string $exception) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Selhání renderu PDF zapisuje jen systém.');
        }
        // Zámek protokolu seřadí souběžná selhání (`queue:retry`): událost je na protokol nejvýš jedna.
        $protocol = LockedAggregate::find(HandoverProtocol::class, $this->protocolId);
        if (DB::table('handover_protocol_renders')->where('protocol_id', $protocol->id)->exists()) {
            return ['protocol_id' => $protocol->id, 'job_id' => null];
        }
        if (app(EventLog::class)->latest(HandoverProtocolPdfRenderFailed::class, $protocol->id) === null) {
            $protocol->recorded($context, HandoverProtocolPdfRenderFailed::class, ['attempts' => $this->attempts, 'exception' => $this->exception]);
        }

        return ['protocol_id' => $protocol->id, 'job_id' => $protocol->job_id];
    }
}
