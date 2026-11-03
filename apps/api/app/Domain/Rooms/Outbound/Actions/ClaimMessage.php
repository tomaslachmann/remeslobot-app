<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\Limits\InitiatedLimit;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Dispečer bere zralou zprávu z fronty k odeslání (`queued → dispatching`). Těsně předtím,
 * pod zámkem místnosti a zprávy, znovu zkontroluje pevné hranice:
 * - tiché hodiny podle nastavení platného teď a okna zprávy (`send_window`; zpráva počká dál, `held`);
 * - platnost obsahu (`valid_until`): zpráva čeká nejdéle do ní a po ní se stáhne
 *   (`past_valid_until`) bez „Poslat i tak?“; připomínka nabídky po lhůtě nedává smysl
 *   (rozhodnutí manažera k review #186, kolo 3). Když ji nepustilo okno, které by řemeslník mohl
 *   rozšířit (výslovně zakázaný víkend), Bára se ho zeptá ({@see MessageWindow::wider()});
 * - stáří: zpráva kanálu s omezením ({@see Channel::maxQueueHours()},
 *   e-mail 24 h) sama neodejde, stáhne se a rozhodne řemeslník („Poslat i tak?“);
 * - u zahajované zprávy přeověření ({@see Rechecks}): když už neplatí, neodešle se
 *   (`withdrawn`, rozhodnutí zakladatele 3. 11. 2026, bod 6). U opakovaného pokusu, který
 *   řemeslník schválil, ji kód tiše nezahodí: zeptá se ho znovu (viz `ask`);
 * - strop zahajovaných zpráv ({@see InitiatedLimit}): počítá odeslané a den podle odeslání,
 *   nad stropem se zpráva stáhne a řemeslník dostane otázku;
 * - oznámení AI (ADR 0033): když zákazníkovi v kanálu ještě žádná zpráva parťáka neodešla,
 *   zpráva jím začne. Rozhoduje se až tady, ne při zařazení, takže ho neztratí vrácená ani
 *   stažená dřívější zpráva; zámek místnosti řadí převzetí zpráv jedné místnosti za sebou.
 *
 * Zprávu, kterou mezitím někdo vrátil nebo vzal, nechá být. Výsledek `outcome`:
 * `dispatching`, `held`, `withdrawn` (s `reason` a `ask`: modul otázky řemeslníkovi, nebo `null`),
 * nebo `skipped`. Potvrzený pokus (`confirmed_at`: řemeslník řekl „pošli i tak“) stáří ani
 * přeověření znovu nezastaví; tiché hodiny a strop platí dál.
 */
final readonly class ClaimMessage implements Action
{
    /** Zpráva je ve frontě moc dlouho (e-mail po 24 h): rozhodne řemeslník („Poslat i tak?“). */
    public const string EXPIRED = 'expired';

    /** Obsah je po své platnosti (`valid_until`): stáhne se bez otázky „Poslat i tak?“. */
    public const string PAST_VALID_UNTIL = 'past_valid_until';

    public function __construct(public string $messageId) {}

    public function handle(ActionContext $context): array
    {
        // Zámek místnosti před zámkem zprávy, ve stejném pořadí jako zařazení (místnost, pak řádek).
        $roomId = AggregateLookup::find(RoomMessage::class, $this->messageId)->room_id;
        RoomRecords::lock($context, AggregateLookup::find(Room::class, $roomId));
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        $now = now()->toImmutable();

        if ($message->status !== OutboundStatus::Queued || $message->dispatch_after > $now || ($message->held_until !== null && $message->held_until > $now)) {
            return ['outcome' => 'skipped', 'status' => $message->status?->value];
        }
        $origin = app(MessageOrigins::class)->of($message->initiated_by ?? throw new LogicException("Zpráva {$message->id} nemá původ."));
        // Den firmy podle hodin převzetí: podle něj se počítá strop i den otázky po stropu (review #186, kolo 3, O2).
        $today = (string) Company::current()->timezone->localDate($now);
        $window = app(MessageWindows::class)->get((string) $message->send_window);
        $opensAt = $origin->heldByQuietHours() ? app(QuietHours::class)->opensAt(Company::current(), $now, $window->of(Company::current())) : $now;

        if ($opensAt === null) {
            return $this->withdraw($context, $message, 'initiation_closed', null, $today);
        }
        // Obsah po své platnosti (připomínka po lhůtě) se neodešle; „Poslat i tak?“ k němu není.
        if ($message->valid_until !== null && $now >= $message->valid_until) {
            return $this->withdraw($context, $message, self::PAST_VALID_UNTIL, $origin->heldByQuietHours() ? $this->widening($window, $message) : null, $today);
        }
        if ($opensAt > $now) {
            return ['outcome' => 'held', 'held_until' => $this->hold($message, QuietHours::holdUntil($opensAt, $message->valid_until))];
        }
        $stopped = $this->stopped($message, $origin, $now);

        if ($stopped !== null) {
            return $this->withdraw($context, $message, ...$stopped, localDate: $today);
        }
        if (app(InitiatedLimit::class)->reached($message, $today)) {
            return $this->withdraw($context, $message, InitiatedLimit::REASON, LimitQuestion::NAME, $today);
        }
        // Opakovaný pokus (`resend_message`) už oznámení nese, podruhé se nepřidá.
        $disclose = ! $message->ai_disclosure && ! app(RoomTimeline::class)->assistantReached($message->room_id, $message->channel);
        StatusChange::apply($context, $message, OutboundStatus::Dispatching, [
            'local_date' => $today,
            ...($disclose ? [
                'body' => AiDisclosure::text(app(AssistantPersonas::class)->of($message->company_id))." {$message->body}",
                'ai_disclosure' => true,
            ] : []),
        ]);

        return ['outcome' => 'dispatching', 'attempt' => $message->attempt];
    }

    /** Tiché hodiny: zpráva počká do `$opensAt` (posun zvedne verzi); vrátí čas jako ISO. */
    private function hold(RoomMessage $message, CarbonImmutable $opensAt): string
    {
        AggregateVersion::advance($message, $message->version);
        $message->fill(['held_until' => $opensAt])->save();

        return $opensAt->toIso8601ZuluString('microsecond');
    }

    /**
     * Otázka řemeslníkovi, když zprávu do platnosti nepustilo právě její okno a širší okno, na
     * které se jde zeptat ({@see MessageWindow::wider()}), by ji pustilo; jinak `null`.
     */
    private function widening(MessageWindow $window, RoomMessage $message): ?string
    {
        $company = Company::current();
        $wider = $window->wider($company);
        [$from, $until] = [$message->dispatch_after ?? throw new LogicException("Zpráva {$message->id} nemá okno na vrácení."), $message->valid_until];

        if ($wider === null || $until === null) {
            return null;
        }
        $current = app(QuietHours::class)->opensAt($company, $from, $window->of($company));
        $widened = app(QuietHours::class)->opensAt($company, $from, $wider->window);

        return ($current === null || $current >= $until) && $widened !== null && $widened < $until ? $wider->question : null;
    }

    /**
     * Stáří a přeověření: `[důvod, otázka řemeslníkovi]`, nebo `null` = může jít.
     *
     * @return array{string, string|null}|null
     */
    private function stopped(RoomMessage $message, MessageOrigin $origin, CarbonImmutable $now): ?array
    {
        if ($message->confirmed_at !== null) {
            return null;
        }
        // Stáří ve frontě od chvíle, kdy zpráva mohla odejít: konec okna na vrácení, nebo tichých
        // hodin, které ji držely (review #186, kolo 2: e-mail z pátečního večera odejde v pondělí sám).
        $maxHours = app(Channels::class)->get($message->channel)->maxQueueHours();
        $since = $message->held_until !== null && $message->held_until > $message->dispatch_after ? $message->held_until : $message->dispatch_after;

        if ($message->attempt === 1 && $maxHours !== null && $since !== null && $since->lt($now->subHours($maxHours))) {
            return [self::EXPIRED, ResendQuestion::NAME];
        }
        if (! $origin->rechecked()) {
            return null;
        }
        foreach (app(Rechecks::class)->all() as $recheck) {
            if (! $recheck->stillValid($message)) {
                // Opakované odeslání schválil řemeslník: jen on rozhodne znovu, kód zprávu tiše nezahodí.
                return [$recheck->name(), $message->attempt > 1 ? ResendQuestion::NAME : null];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function withdraw(ActionContext $context, RoomMessage $message, string $reason, ?string $ask, string $localDate): array
    {
        StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => $reason], $ask, $localDate);

        return ['outcome' => 'withdrawn', 'reason' => $reason, 'ask' => $ask];
    }
}
