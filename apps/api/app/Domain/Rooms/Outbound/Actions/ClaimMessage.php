<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\Limits\OutboundLimits;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Rechecks\RechecksEveryOrigin;
use App\Domain\Rooms\Outbound\SendTime;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Dispečer bere zralou zprávu z fronty k odeslání (`queued → dispatching`). Těsně předtím,
 * pod zámkem místnosti a zprávy, znovu zkontroluje pevné hranice:
 * - tiché hodiny podle nastavení platného teď a okna zprávy (`send_window`; zpráva počká dál, `held`), i u zprávy,
 *   kterou odložil řemeslník nebo ji místo něj pustila dohoda ({@see SendTime});
 * - platnost obsahu (`valid_until`): zpráva čeká nejdéle do ní a po ní se stáhne
 *   (`past_valid_until`) bez „Poslat i tak?“; připomínka nabídky po lhůtě nedává smysl
 *   (rozhodnutí manažera k review #186, kolo 3). Když ji okno, které by řemeslník mohl rozšířit
 *   (výslovně zakázaný víkend), do platnosti nepustí, Bára se ho zeptá hned při zdržení
 *   ({@see MessageWindow::wider()}, zakladatel: „Hned při zdržení (Doporučeno)“);
 * - stáří: zpráva kanálu s omezením ({@see Channel::maxQueueHours()},
 *   e-mail 24 h) sama neodejde, stáhne se a rozhodne řemeslník („Poslat i tak?“);
 * - u zahajované zprávy a u šablony schválené na kartě ({@see RoomMessage::approvedTemplate()}; tu nezastaví, že zákazník
 *   mezitím napsal) nebo poslané na pokyn bez karty (#53) přeověření ({@see Rechecks}): když už neplatí, neodešle se
 *   (`withdrawn`, rozhodnutí zakladatele 3. 11. 2026, bod 6). U opakovaného pokusu, který
 *   řemeslník schválil, ji kód tiše nezahodí: zeptá se ho znovu (viz `ask`), pokud by zpráva
 *   s jeho souhlasem vůbec mohla odejít ({@see Recheck::askOnRetry()});
 * - zákaz kontaktu (#1038) zapnutý po zařazení: zpráva s původem, který ho drží, se stáhne s důvodem
 *   {@see self::CONTACT_REFUSED} bez otázky ({@see CustomerStop}), hned, ještě před tichými hodinami; stejně dohoda
 *   „nikdy nezahajuj“ uzavřená po zařazení ({@see self::AGREEMENT_FORBIDS}, #260); zprávu, kterou zahajuje Bára sama
 *   (`held_as_assistant`, i na pokyn řemeslníka nebo schválenou s „Ráno v …“), oba drží jako původ `assistant` (#2064);
 * - režim „mluvím jen já“ zapnutý po zařazení (#1175): zpráva, která v něm ven nesmí (`allowed_when_silent`
 *   z obsahu, {@see QueueMessage}), se stáhne s důvodem {@see self::SILENT_MODE} a otázkou téhož jména; ta podle
 *   původu zprávy rozhodne o kartě pro řemeslníka a šabloně předání (jako krok brány `silent_customer`);
 * - každý strop odchozích zpráv ({@see OutboundLimits}, např. zahajované zprávy za den) se hlídá podle svého počítání (zahajované zprávy: odeslané a den podle odeslání),
 *   nad stropem se zpráva stáhne a řemeslník dostane otázku;
 * - oznámení AI (ADR 0033): když zákazníkovi v kanálu ještě žádná zpráva parťáka neodešla,
 *   zpráva parťáka jím začne (zpráva, kterou řemeslník napsal sám, ne). Rozhoduje se až tady,
 *   ne při zařazení, takže ho neztratí vrácená ani stažená dřívější zpráva; zámek místnosti
 *   řadí převzetí zpráv jedné místnosti za sebou. Dokud se jiná zpráva parťáka kanálu odesílá,
 *   zpráva počká ve frontě ({@see AiDisclosure::awaits()}, `skipped` s důvodem
 *   {@see self::AWAITS_DISCLOSURE}).
 *   Člověku, který ještě nenapsal, oznámení AI řekne i firmu ({@see FirstContact}, #1591).
 *
 * Zprávu, kterou mezitím někdo vrátil nebo vzal, nechá být. Výsledek `outcome`:
 * `dispatching`, `held`, `withdrawn` (s `reason` a `ask`: modul otázky řemeslníkovi, nebo `null`),
 * nebo `skipped`. Potvrzený pokus (`confirmed_at`: řemeslník řekl „pošli i tak“) stáří znovu
 * nezastaví a přeověření u něj počítá jen události po souhlasu (#685); tiché hodiny a strop
 * platí dál. Souhlas u stropu (#665) platí pro jediný pokus a vynechá pouze kontrolu stropu, který zprávu stáhl.
 */
final readonly class ClaimMessage implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /** Zpráva je ve frontě moc dlouho (e-mail po 24 h): rozhodne řemeslník („Poslat i tak?“). */
    public const string EXPIRED = 'expired';

    /** Řemeslník parťákovi zahajování zpráv vypnul: kód odmítnutí při zařazení i důvod stažení. */
    public const string INITIATION_CLOSED = 'initiation_closed';

    /** Obsah je po své platnosti (`valid_until`): stáhne se bez otázky „Poslat i tak?“. */
    public const string PAST_VALID_UNTIL = 'past_valid_until';

    /**
     * Zákazník je v režimu „mluvím jen já“ a zpráva v něm ven nesmí: kód odmítnutí při zařazení, důvod stažení
     * při převzetí i jméno otázky řemeslníkovi, kterou stažení zakládá (#1175).
     */
    public const string SILENT_MODE = 'silent_mode';

    /**
     * Zákazník řekl „nepište mi“ (zákaz kontaktu, #1038) a původ zprávy zákaz drží: kód odmítnutí při zařazení i důvod
     * stažení při převzetí, bez otázky řemeslníkovi. Platí pro každý původ i kanál, proto to není modul přeověření
     * ({@see Rechecks}), který běží jen u zahajovaných zpráv a schválených šablon.
     */
    public const string CONTACT_REFUSED = 'contact_refused';

    /**
     * Zahajovanou zprávu zakazuje platná dohoda „nikdy nezahajuj“ (#260): kód odmítnutí při zařazení i důvod stažení při
     * převzetí, bez otázky řemeslníkovi; dohodu dal on ({@see CustomerStop::agreement()}).
     */
    public const string AGREEMENT_FORBIDS = 'agreement_forbids';

    /**
     * Zprávu, kterou zahajuje Bára sama, dohody nezakazují, ale ani nedovolují: řemeslník řekl „zeptej se“, dohody se
     * střetly, nebo dohoda, která ji pustila, mezitím skončila ({@see CustomerStop}).
     */
    public const string AGREEMENT_ASKS = 'agreement_asks';

    /**
     * Řemeslník chce odpověď zákazníkovi nejdřív vidět (dohoda uzavřená po zařazení, #1446): důvod stažení i jméno otázky,
     * která z odpovědi udělá kartu ({@see CustomerStop::unshown()}).
     */
    public const string REPLY_SHOWN_FIRST = 'reply_shown_first';

    /** Jiná zpráva parťáka kanálu se odesílá a o oznámení AI se rozhodne až po ní: zpráva zůstane ve frontě. */
    public const string AWAITS_DISCLOSURE = 'awaits_disclosure';

    public function __construct(public string $messageId) {}

    /** Zákazník místnosti zprávy: pod stropem neprojde krok nad zprávou jiného zákazníka. */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        // Zámky ve stejném pořadí jako zařazení: nastavení (sdílený, okno se čte pod ním), místnost, řádek.
        $snapshot = AggregateLookup::find(RoomMessage::class, $this->messageId);
        OutboundSettingsLock::shared($context);
        $from = $snapshot->origin_room_id ?? $snapshot->room_id;
        $lockedRoomId = RoomRecords::lockPath($context, AggregateLookup::find(Room::class, $from))->id;
        // Přesun mohl změnit místnost zprávy, zatímco jsme čekali na zámek jejího původu, a sloučení lidí (#1112) ji mohlo
        // přesunout dál, zatímco jsme čekali na zámek té další: po každém zámku se místnost zprávy načte znovu (#1113).
        while (! in_array($currentRoomId = AggregateLookup::find(RoomMessage::class, $this->messageId)->room_id, [$from, $lockedRoomId], true)) {
            $from = $currentRoomId;
            $lockedRoomId = RoomRecords::lockPath($context, AggregateLookup::find(Room::class, $from))->id;
        }
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        // Hodiny databáze jako při zařazení (#756 A5): zralost, tiché hodiny, stáří i den stropu z jednoho okamžiku.
        $now = app(RoomTimeline::class)->clock();

        if ($message->status !== OutboundStatus::Queued || $message->dueAt() > $now) {
            return ['outcome' => 'skipped', 'status' => $message->status?->value];
        }
        $origin = app(MessageOrigins::class)->of($message->initiated_by ?? throw new LogicException("Zpráva {$message->id} nemá původ."));
        // Den firmy podle hodin převzetí: podle něj se počítá strop i den otázky po stropu (review #186, kolo 3, O2).
        $today = (string) Company::current()->timezone->localDate($now);
        // Zákaz kontaktu (#1038) zapnutý po zařazení: hned, pro každý původ, který ho drží, a bez otázky; stáří, přeověření
        // ani tiché hodiny se pak řemeslníka na zprávu, která odejít nemůže, neptají ({@see CustomerStop::refusal()}).
        // Dohoda „nikdy nezahajuj“ uzavřená po zařazení (#260) stejně: hned a bez otázky; zprávu se zakázkou drží i dohoda
        // na rozsahu té zakázky (b2). Zprávu, kterou zahajuje Bára sama (i schválenou s „Ráno v …“), drží jako původ `assistant` (#2064).
        $refused = CustomerStop::forbidding($message, $origin);
        if ($refused !== null) {
            return $this->withdraw($context, $message, $refused->reason, $refused->ask, $today);
        }
        $window = app(MessageWindows::class)->get((string) $message->send_window);
        $opensAt = app(SendTime::class)->opensAt($message, $now);

        if ($opensAt === null) {
            return $this->withdraw($context, $message, self::INITIATION_CLOSED, null, $today);
        }
        // Obsah po své platnosti (připomínka po lhůtě) se neodešle; „Poslat i tak?“ k němu není.
        // Na širší okno se Bára zeptala už při zdržení, stažení se znovu neptá (review #186, kolo 6, L-1).
        if ($message->valid_until !== null && $now >= $message->valid_until) {
            return $this->withdraw($context, $message, self::PAST_VALID_UNTIL, null, $today);
        }
        if ($opensAt > $now) {
            $heldUntil = $this->hold($message, QuietHours::holdUntil($opensAt, $message->valid_until));
            app(WindowQuestion::class)->askIfHeld($context, Company::current(), $window, $message, $now);

            return ['outcome' => 'held', 'held_until' => $heldUntil];
        }
        $stopped = $this->stopped($message, $origin, $now);

        if ($stopped !== null) {
            return $this->withdraw($context, $message, ...$stopped, localDate: $today);
        }
        // Režim zapnutý po zařazení (#1175, rozhodnutí 1 v #182): až po tichých hodinách a přeověření, takže zpráva, kterou
        // by přeověření tiše zahodilo, se kartou pro řemeslníka nestane. Co dál, rozhodne otázka téhož jména.
        // Dohoda „odpovědi mi napřed ukaž“ uzavřená po zařazení (#1446) stejně.
        $shown = CustomerStop::silencing($message) ?? CustomerStop::unshown($message, $origin);
        if ($shown !== null) {
            return $this->withdraw($context, $message, $shown->reason, $shown->ask, $today);
        }
        // Souhlas řemeslníka promíjí strop se jménem uloženým v `limit_waiver`, jen pro tento pokus (#665, #1128).
        foreach (app(OutboundLimits::class)->all() as $limit) {
            if ($message->limit_waiver !== $limit->name() && $limit->reached($message, $today)) {
                return $this->withdraw($context, $message, $limit->name(), $limit->question(), $today);
            }
        }
        // O oznámení se nerozhoduje, dokud se jiná zpráva parťáka kanálu odesílá (#756 A4): zpráva zůstane ve frontě.
        if (AiDisclosure::awaits($message)) {
            return ['outcome' => 'skipped', 'status' => OutboundStatus::Queued->value, 'reason' => self::AWAITS_DISCLOSURE];
        }
        $disclose = AiDisclosure::opens($message);
        // Zpráva, kterou Bára zahajuje sama, má jeden pozdrav (#720): v představení, nebo tady. Text vzniká
        // při zařazení a o představení se rozhoduje až teď. Opakovaný pokus už pozdrav nese (`dispatched_room_id`).
        // S potvrzeným oslovením příjemce (#56), jinak neutrální. Lepí se jen před text z kódu: o tom rozhoduje obsah, který šablonu nese v řádku (`template`, {@see MessageTemplate::text()}
        // je bez pozdravu). Text od modelu (`write_customer`, schválený text karty) pozdraví sám, jako `reply_customer` (#2033).
        $greet = ! $disclose && ($origin->greets() || $message->approvedTemplate()) && $message->template !== null && $message->dispatched_room_id === null;
        // Za koho Bára mluví, stejně jako v textu zprávy (#1061); člověku, který nenapsal, i firma (#1591).
        $opening = $disclose ? app(FirstContact::class)->disclosure($message).' ' : ($greet ? AiDisclosure::greeting($message).'. ' : '');
        StatusChange::apply($context, $message, OutboundStatus::Dispatching, [
            'local_date' => $today,
            'limit_waiver' => null,
            // Místnost je zamčená: vrácení přiřazení podle ní pozná, komu zpráva odešla (#479).
            'dispatched_room_id' => $message->room_id,
            ...($opening === '' ? [] : ['body' => $opening.$message->body]),
            ...($disclose ? ['ai_disclosure' => true] : []),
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
     * Stáří a přeověření: `[důvod, otázka řemeslníkovi]`, nebo `null` = může jít.
     *
     * @return array{string, string|null}|null
     */
    private function stopped(RoomMessage $message, MessageOrigin $origin, CarbonImmutable $now): ?array
    {
        // Po „Poslat i tak?“ (`confirmed_at`) řemeslník o stáří už rozhodl, přeověření ale běží dál.
        if ($message->confirmed_at === null) {
            // Stáří ve frontě od chvíle, kdy zpráva mohla odejít: konec okna na vrácení, nebo tichých
            // hodin, které ji držely (review #186, kolo 2: e-mail z pátečního večera odejde v pondělí sám).
            // Nové okno po „Poslat i tak“ u stropu stáří nevynuluje (#752).
            $maxHours = app(Channels::class)->get($message->channel)->maxQueueHours();
            $since = $message->ageSince();

            if (($message->attempt === 1 || $message->limit_waiver !== null) && $maxHours !== null && $since !== null && $since->lt($now->subHours($maxHours))) {
                return [self::EXPIRED, ResendQuestion::NAME];
            }
        }
        // Schválená šablona odejde, i když zákazník mezitím napsal (přeověření `customer_wrote`), ale její fakta musí platit dál:
        // potvrzení zrušeného termínu ani připomínka zaplacené faktury ráno neodejde.
        // Totéž šablona, kterou Bára poslala na pokyn řemeslníka bez karty (`held_as_assistant`, #53).
        // Přeověření {@see RechecksEveryOrigin} běží vždy, i u zprávy, kterou jako následek svého úkonu poslal řemeslník.
        $rechecked = $origin->rechecked() || $message->approvedTemplate() || ($message->template !== null && $message->held_as_assistant);
        foreach (app(Rechecks::class)->all() as $recheck) {
            if (($rechecked || $recheck instanceof RechecksEveryOrigin) && ! $recheck->stillValid($message)) {
                // Opakované odeslání schválil řemeslník: jen on rozhodne znovu, kód zprávu tiše nezahodí,
                // pokud by s jeho souhlasem vůbec mohla odejít ({@see Recheck::askOnRetry()}).
                return [$recheck->name(), $message->attempt > 1 && $recheck->askOnRetry() ? ResendQuestion::NAME : null];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function withdraw(ActionContext $context, RoomMessage $message, string $reason, ?string $ask, string $localDate): array
    {
        StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => $reason, 'limit_waiver' => null], $ask, $localDate);

        return ['outcome' => 'withdrawn', 'reason' => $reason, 'ask' => $ask];
    }
}
