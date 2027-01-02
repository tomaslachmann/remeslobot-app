<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentOwner;
use App\Domain\Documents\Events\DocumentPdfRenderFailed;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\DB;

/**
 * Doklad, jehož PDF už dřív nevzniklo, a řemeslník o tom podle dohody neví, teď dostává zákazník (#2539): zpráva odejde bez
 * PDF, takže Bára převzatý úkol nedokončila a řemeslník to uslyší vždy. Dokud pokusy o PDF běží, neříká nic; selhání po
 * zařazení zprávy oznámí {@see RenderFailures::record()} pod týmž klíčem. Nabídka má jednu zprávu, hned při odeslání, a
 * zpráva s dokumentem bez PDF nevznikne, proto jen doklady.
 */
final readonly class SentWithoutPdf implements Consumer
{
    public function __construct(private EventLog $log, private RenderFailures $failures, private ConsumerActions $actions) {}

    public function name(): string
    {
        return 'documents.sent_without_pdf';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $key = $event->is(MessageQueued::class) ? RoomMessage::query()->find($event->aggregateId)?->idempotency_key : null;
        $documentId = $key === null ? null : IssuedMessageKey::documentId($key);
        $document = $documentId === null ? null : Document::query()->find($documentId);
        if ($document === null || $this->log->latest(DocumentPdfRenderFailed::class, $document->id) === null || DB::table('document_renders')->where('document_id', $document->id)->exists()) {
            return;
        }
        $notice = $this->failures->notice(new RenderDocumentPdf($event->companyId, $document->id), DocumentOwner::of($document));
        if ($notice !== null) {
            $this->actions->run(Actor::system($event->companyId), $notice, $notice->idempotencyKey);
        }
    }
}
