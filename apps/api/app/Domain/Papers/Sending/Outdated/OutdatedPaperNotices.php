<?php

namespace App\Domain\Papers\Sending\Outdated;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperVersion;
use App\Domain\Papers\Rechecks\StillCurrent\PaperStillCurrentRecheck;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;

/**
 * Schválená zpráva s dokumentem neodešla, protože se dokument mezitím změnil nebo ho někdo zahodil
 * ({@see PaperStillCurrentRecheck}): Bára to řekne řemeslníkovi u zakázky, u dokumentu bez zakázky v místnosti zákazníka,
 * a nabídne poslat novou verzi (zakladatel 25. 12. 2026: „Neposlat a říct Vám to (Doporučeno)“). Sama nic nepošle; po jeho
 * „ano“ jde nová verze jako každý dokument přes `write_customer`. Když zpráva s novou verzí už odešla nebo čeká na odeslání,
 * není co říct. Jedna zpráva na stažení, i když se událost zpracuje znovu.
 */
final readonly class OutdatedPaperNotices implements Consumer
{
    /** Název schválené verze a {@see OutdatedQuoteNotices::AGAIN} u opakovaného pokusu zprávy, o které se neví, jestli došla, jinak nic. */
    public const string CHANGED = 'Dokument „%s“ se mezitím změnil, tak zákazníkovi původní verze %sneodešla. Mám mu poslat novou?';

    /** Totéž, když dokument někdo zahodil: novou verzi poslat nejde. */
    public const string DISCARDED = 'Dokument „%s“ je mezitím zahozený, tak zákazníkovi zpráva s ním %sneodešla. Napiš mi, co mu mám říct.';

    public function __construct(private TradesmanNotices $notices, private Actions $actions, private ConsumerActions $consumerActions) {}

    public function name(): string
    {
        return 'papers.outdated_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class) || ($event->payload['reason'] ?? null) !== PaperStillCurrentRecheck::NAME) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        $attached = AttachedPaper::in(['claims' => $message?->claims]);
        $approved = $attached === null ? null : PaperVersion::query()->find($attached->versionId);
        $paper = $approved === null ? null : Paper::query()->find($approved->paper_id);
        // Dokument vymazaného zákazníka smazal výmaz: není o čem mluvit.
        if ($message === null || $approved === null || $paper === null) {
            return;
        }
        $key = "outdated_paper:{$event->id}";
        $actor = Actor::system($event->companyId);
        // Text je z dnešního stavu dokumentu: stejný klíč s jiným textem by byl konflikt a zasekl konzumenta.
        if ($this->actions->completed($actor, RaiseProposal::class, $key) !== null) {
            return;
        }
        $text = $this->text($message, $approved, $paper);
        $notice = $text === null ? null : $this->notices->forJobOrRoom($paper->job_id, $message->room_id, $text, $key);
        if ($notice !== null) {
            $this->consumerActions->run($actor, $notice, $key);
        }
    }

    private function text(RoomMessage $message, PaperVersion $approved, Paper $paper): ?string
    {
        if ($paper->discarded_at === null && self::onItsWay($paper->latestVersion())) {
            return null;
        }

        return sprintf($paper->discarded_at === null ? self::CHANGED : self::DISCARDED, $approved->title, $message->retries_unknown ? OutdatedQuoteNotices::AGAIN : '');
    }

    /** Má zákazník zprávu s verzí `$version`, nebo mu teprve odejde? */
    private static function onItsWay(PaperVersion $version): bool
    {
        return RoomMessage::kept()->whereJsonContains('claims', (new AttachedPaper($version->paper_id, $version->id))->reply()['claims'])->exists();
    }
}
