<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Rechecks\InvoiceStillOpen\InvoiceStillOpenRecheck;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use Illuminate\Database\Eloquent\Builder;

/**
 * Řemeslník odpověděl na otázku, jestli zákazník zaplatil (#1522), a připomínka platby, která na odpověď čekala, se
 * podle ní vyřídí hned, ať o ní Bára ví pravdu.
 *
 * S fakturou (`$documentId`, odpověď „Nezaplatil, připomeň“; zakladatel 22. 12. 2026: „Odejde schválená“) odejde bez
 * nové karty poslední připomínka té faktury, kterou už dřív schválil a která zákazníkovi neodešla:
 * - čeká ve frontě: dostane souhlas k okamžiku odpovědi (`confirmed_at`), takže ji před odesláním nezastaví to, co
 *   zákazník napsal a na co řemeslník právě odpověděl;
 * - stáhlo ji před odesláním přeověření, protože otázka čekala ({@see PaymentQuestionRecheck}): zařadí se jako nový
 *   pokus s oknem na vrácení a tichými hodinami jako každé zařazení ({@see RequeueMessage::confirmedAttempt()});
 * - stáhla ji změna, kterou řemeslník vzal zpět (platba a její storno, ADR 0050), a dnes zase platí
 *   ({@see Rechecks::holdsAgain()}): odejde stejně, i když se na ni Bára ještě ptá. Pokyn „připomeň“ je i odpověď na tuhle
 *   otázku (#2479; zásada zakladatele 27. 12. 2026: výslovný pokyn je souhlas).
 * Souhlas platí od odpovědi, ne od provedení ({@see RequeueMessage::confirmedSince()}): co zákazník napíše mezitím, zastaví
 * připomínku, kterou Bára poslala sama; schválenou na kartě zastaví jen nová otázka na platbu nebo fakta faktury. Pustí se jen připomínka, jejíž text z faktury pořád vychází ({@see InvoiceStillOpenRecheck}): po částečné
 * platbě stará částka neodejde. Před odesláním se přeověří znovu jako každá zpráva.
 *
 * Když žádná taková není (první už odešla, vrátil ji, v textu přestala platit částka), nic neodejde a výsledek to
 * řekne ({@see self::RELEASED}): kartu s připomínkou ke schválení založí příkaz odpovědi. Připomínka se starou částkou,
 * která ještě čekala, se přitom stáhne ({@see self::STOPPED}).
 *
 * Důvod {@see PaymentQuestionRecheck::NAME} znamená jen „neodešla kvůli otázce na platbu“, ať ji zastavila čekající
 * otázka, nebo odpověď „Zatím nepřipomínat“. Obojí je odklad, ne zrušený souhlas: když řemeslník k téže faktuře později
 * řekne „Nezaplatil, připomeň“, pustí se táž schválená připomínka, pokud její text pořád platí.
 *
 * Bez faktury (každá jiná odpověď; zakladatel 23. 12. 2026: „Ano, neodejde ve všech třech případech“) se připomínky
 * zákazníka, které čekají ve frontě, stáhnou s důvodem {@see PaymentQuestionRecheck::NAME}. Text zprávy se nemění.
 *
 * Třída rizika „na potvrzení“: odpověď řemeslníka na kartě je souhlas a akce běží za něj.
 */
final readonly class SettleInvoiceReminder implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /** Klíč výsledku: pustila se připomínka, kterou už dřív schválil? */
    public const string RELEASED = 'released';

    /** Klíč výsledku: kolik připomínek, které čekaly na odeslání, se stáhlo. */
    public const string STOPPED = 'stopped';

    /**
     * @param  string  $proposalId  otázka na platbu, na kterou odpověděl
     * @param  string|null  $documentId  faktura, kterou má připomenout; `null` = nepřipomínat, co čeká, neodejde
     */
    public function __construct(public string $roomId, public string $proposalId, public ?string $documentId = null) {}

    public function customerId(): ?string
    {
        return RoomCustomer::of($this->roomId);
    }

    public function handle(ActionContext $context): array
    {
        // Pořadí zámků jako u zařazení a nového pokusu: nejdřív nastavení, pak zpráva ({@see RequeueMessage}).
        OutboundSettingsLock::shared($context);
        if ($this->documentId === null) {
            return [self::RELEASED => false, self::STOPPED => $this->stop($context, PaymentQuestionRecheck::NAME)];
        }
        $candidate = $this->candidate();
        $message = $candidate === null ? null : LockedAggregate::find(RoomMessage::class, $candidate->id);
        if ($message !== null && $this->releasable($message)) {
            $now = app(RoomTimeline::class)->clock();
            $since = RequeueMessage::confirmedSince($this->proposalId, $now);
            if ($message->status === OutboundStatus::Queued) {
                AggregateVersion::advance($message, $message->version);
                $message->fill(['confirmed_at' => $since])->save();

                return [self::RELEASED => true, 'message_id' => $message->id];
            }

            return [self::RELEASED => true, ...RequeueMessage::confirmedAttempt($context, $message, $now, $since, $since)];
        }

        return [self::RELEASED => false, self::STOPPED => $this->stop($context, app(InvoiceStillOpenRecheck::class)->name())];
    }

    /**
     * Připomínka faktury, o které odpověď rozhoduje: zastavená, která dnes zase platí a žádná jiná po ní nešla, jinak poslední.
     * Na zastavenou se Bára může ptát, i když po ní vznikla novější, která taky neodešla.
     */
    private function candidate(): ?RoomMessage
    {
        $reminders = $this->reminders()->orderByDesc('created_at')->orderByDesc('id')->get();

        return $reminders->first(fn (RoomMessage $message): bool => app(Rechecks::class)->holdsAgain($message)) ?? $reminders->first();
    }

    /** Čeká připomínka na odeslání (ve frontě, zastavila ji jen otázka na platbu, nebo dnes zase platí) a vychází z faktury její text? */
    private function releasable(RoomMessage $message): bool
    {
        $waits = $message->status === OutboundStatus::Queued
            || ($message->status === OutboundStatus::Withdrawn && $message->status_reason === PaymentQuestionRecheck::NAME)
            || app(Rechecks::class)->holdsAgain($message);

        return $waits && app(InvoiceStillOpenRecheck::class)->stillValid($message);
    }

    /**
     * Stáhne připomínky zákazníka, které čekají ve frontě (s fakturou jen její), s důvodem `$reason`; vrátí kolik.
     */
    private function stop(ActionContext $context, string $reason): int
    {
        $stopped = 0;
        foreach ($this->reminders()->where('status', OutboundStatus::Queued)->orderBy('created_at')->orderBy('id')->get() as $queued) {
            $message = LockedAggregate::find(RoomMessage::class, $queued->id);
            if ($message->status === OutboundStatus::Queued) {
                StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => $reason, 'limit_waiver' => null]);
                $stopped++;
            }
        }

        return $stopped;
    }

    /**
     * Připomínky platby zákazníka z místnosti (i sloučených), s fakturou jen k ní; připomínku pozná klíč zprávy.
     *
     * @return Builder<RoomMessage>
     */
    private function reminders(): Builder
    {
        $reminders = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($this->roomId))
            ->where('direction', MessageDirection::Outbound)->whereNotNull('template');

        return $this->documentId === null
            ? $reminders->whereRaw(ReminderMessageKey::DOCUMENT_SQL." != ''")
            : $reminders->whereRaw(ReminderMessageKey::DOCUMENT_SQL.' = ?', [ReminderMessageKey::keyed($this->documentId)]);
    }
}
