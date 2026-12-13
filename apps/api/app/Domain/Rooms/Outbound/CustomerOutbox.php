<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Result;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\Templates\RenderedTemplate;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanText;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use LogicException;

/**
 * Hranice odchozích zpráv zákazníkovi: jediné místo, kudy zprávu do místnosti předává tah
 * (šablona, odpověď po kontrole), exekutor návrhů (schválená odpověď) i řemeslník, který píše sám
 * ({@see Tradesman\TradesmanMessages}, #180). Určí kanál (jediné pravidlo výběru,
 * {@see self::send()}), vstup, na který zpráva odpovídá, a personu, a předá ji portu
 * {@see OutboundMessages}.
 *
 * Oznámení AI tu nerozhoduje: přidá ho odchozí zpráva až při převzetí k odeslání, podle zpráv,
 * které zákazníkovi v kanálu opravdu odešly (ADR 0033). Zpráva z hranice proto nezávisí na
 * stavu dřívějších zpráv a opakované předání po pádu jde pod stejným klíčem, i když řemeslník mezitím
 * něco vrátil. Text šablony ale skládá persona a zastupovaný člen (tvary jména, #1061), takže se mezi
 * pokusy smí změnit: šablonu pod klíčem, pod kterým už zpráva je, proto znovu neposílá režim zákazník.
 *
 * Když není kam odpovědět (vstup zmizel, místnost nemá příchozí zprávu), vrátí odmítnutí
 * {@see RefuseOutbound} s kódem, ne výjimku: exekutor návrhů je jeden konzument pro všechny
 * firmy a výjimka by ho zastavila.
 */
final readonly class CustomerOutbox
{
    public function __construct(
        private Container $container,
        private RoomTimeline $timeline,
        private CustomerPersonas $personas,
        private Channels $channels,
        private ReachableChannels $reachable,
        private Actions $actions,
        private ReplyChannel $replyChannel,
    ) {}

    /** Je `$inputId` příchozí zpráva místnosti `$roomId` (vstup, na který jde odpovědět)? */
    public function canReplyTo(string $roomId, string $inputId): bool
    {
        $room = RoomRedirect::find($roomId);

        return $room !== null && $this->timeline->replyChannel($room->id, $inputId) !== null;
    }

    /**
     * Věta oznámení AI, kterou začne odpověď parťáka na vstup `$inputId` (#720), nebo `null`, když
     * jí nezačne: kanál odpovědi je stejný jako při odeslání ({@see ReplyChannel::of()})
     * a o oznámení platí totéž pravidlo jako při převzetí ({@see AiDisclosure::owedIn()}). Odpověď
     * tahu na hovor se říká v hovoru, psaná zpráva nevznikne. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * Kanál na přání zákazníka (`$via` v {@see self::send()}, #1593) zvolí model až v odpovědi, v tomtéž volání jako text,
     * takže věta (a pokyny kanálu z {@see self::writtenReplyChannel()}) platí pro výchozí kanál: kontext tahu vzniká dřív, než
     * model kanál řekne, a jiný kanál by chtěl další volání modelu. Samotné oznámení se řídí kanálem, kterým zpráva opravdu
     * odejde (převzetí, ADR 0033); aby za ním model nezdravil podruhé, říká mu to popis pole `channel` v `reply_customer`.
     * TODO(#45): až Bára bude brát hovory, věta musí platit i pro odpověď z karty, která po hovoru odejde psaně přes `replyVia` (SMS, {@see ApprovedReply::partOfConversation()} je `false`) a oznámení dostane; teď je u hovoru vždycky `null`.
     */
    public function openingDisclosure(string $roomId, string $inputId): ?string
    {
        $inbound = $this->writtenReplyInput($roomId, $inputId);

        if ($inbound === null || ! AiDisclosure::owedIn($inbound->room_id, $this->replyChannel->of($inbound))) {
            return null;
        }

        return AiDisclosure::text($this->personas->of($inbound->company_id));
    }

    /**
     * Kanál, kterým půjde psaná odpověď parťáka na vstup `$inputId` ({@see ReplyChannel::of()}), stejně jako
     * u věty o oznámení AI; podle něj dostane tah pokyny kanálu (#1036). `null`, když vstup zmizel nebo se
     * odpověď říká v hovoru. Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function writtenReplyChannel(string $roomId, string $inputId): ?string
    {
        $inbound = $this->writtenReplyInput($roomId, $inputId);

        return $inbound === null ? null : $this->replyChannel->of($inbound);
    }

    /**
     * Je pod některým z klíčů odchozí zpráva? Klíč je unikátní ve firmě, takže na místnosti nezáleží,
     * i když ji mezitím přesměrovali. Odmítnutá zpráva pod klíčem není. Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     *
     * @param  list<string>  $idempotencyKeys
     */
    public function hasMessage(array $idempotencyKeys): bool
    {
        return RoomMessage::query()->whereIn('idempotency_key', $idempotencyKeys)->where('direction', MessageDirection::Outbound)->exists();
    }

    /**
     * Totéž ve firmě `$companyId`, pro volajícího mimo její kontext (nástroj tahu).
     *
     * @param  list<string>  $idempotencyKeys
     */
    public function hasMessageIn(string $companyId, array $idempotencyKeys): bool
    {
        return $idempotencyKeys !== [] && CompanyContext::run($companyId, fn (): bool => $this->hasMessage($idempotencyKeys));
    }

    /**
     * Stáhla se odpověď na vstup `$inputId` novější než `$afterId` (ID jsou časově řazená)? Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     */
    public function withdrawnSince(string $inputId, string $afterId): bool
    {
        return RoomMessage::query()->where('reply_to_id', $inputId)->where('direction', MessageDirection::Outbound)
            ->where('status', OutboundStatus::Withdrawn)->where('id', '>', $afterId)->exists();
    }

    /**
     * Odešla nebo odchází zákazníkovi v místnosti `$roomId` od `$since` nějaká zpráva, která neskončila jako stažená,
     * nedoručená ani vzatá zpět ({@see OutboundStatus::dropped()})? Navazující tah podle ní smí mlčet, protože odpověď
     * řemeslníka už nesla jiná zpráva (#1993). Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function sentSince(string $roomId, CarbonInterface $since): bool
    {
        return RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)
            ->whereNotIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::dropped()))
            ->where('created_at', '>=', $since->toImmutable()->utc()->format('Y-m-d H:i:s.uP'))->exists();
    }

    /**
     * Jde odchozí zprávu `$messageId` místnosti `$roomId` po souhlasu řemeslníka poslat znovu
     * ({@see RequeueMessage::resendable()}; `$reason` = důvod, proč ji dispečer stáhl)?
     */
    public function resendable(string $roomId, string $messageId, ?string $reason): bool
    {
        $room = RoomRedirect::find($roomId);
        if ($room === null) {
            return false;
        }
        $roomId = $room->id;
        $message = Str::isUuid($messageId)
            ? RoomMessage::query()->whereKey($messageId)->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)->first()
            : null;

        return $message !== null && RequeueMessage::resendable($message, $reason);
    }

    /**
     * Má místnost bez člověka kudy odepsat (#478, zakladatel: „Zeptá se, pak navrhne“): výchozí kanál odpovědi
     * jde teď doručit ({@see self::offer()}). Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * Dnes to v produkci nenastane: místnost bez člověka vzniká ze skrytého nebo neplatného čísla, SMS potřebuje
     * číslo člověka a hovor je mluvený; relace výlohy člověka má vždy. Bára se proto neptá, jede záloha s předáním
     * a funguje jen návrh přiřazení. TODO(#244): s odesíláním e-mailu (nebo s hovorem, #45) začne „zeptá se“ platit.
     */
    public function answersUnknown(string $roomId): bool
    {
        return $this->offer($roomId)->replyChannel !== null;
    }

    /**
     * Nabídka kanálů místnosti `$roomId` podle zprávy zákazníka (#180, rozhodnutí manažera k PR #463); řemeslník,
     * který píše sám, ji vidí přes {@see PersonContact::ofRoom()}. Kanál v ní je, jen když jím jde zprávu teď doručit
     * ({@see ReachableChannels}), v pořadí registru. Výchozí kanál je ten, kterým by zpráva bez
     * volby odešla ({@see ReplyChannel::of()}), ale jen když je v nabídce; jinak `null`
     * a nic se nepředvybere. Místnost bez příchozí zprávy nemá nic.
     */
    public function offer(string $roomId): ChannelOffer
    {
        $room = RoomRedirect::find($roomId);
        if ($room === null) {
            return new ChannelOffer([], null);
        }
        $roomId = $room->id;
        $inbound = $this->timeline->replyInput($roomId, null);
        if ($inbound === null) {
            return new ChannelOffer([], null);
        }
        $channels = $this->reachable->of($this->recipient($inbound));
        $default = $this->replyChannel->of($inbound);

        return new ChannelOffer($channels, in_array($default, $channels, true) ? $default : null);
    }

    /**
     * Jediné pravidlo výběru kanálu (rozhodnutí zakladatele 3. 11. 2026: „když zákazník píše
     * sms odpovídáme sms, pokud neřekne zavolejte mi a naopak“):
     * - odpovídá se kanálem vstupu, na který zpráva odpovídá (`$replyTo`; `null` = poslední
     *   příchozí zpráva místnosti), převedeným modulem kanálu na kanál psané odpovědi (na
     *   vzkaz z hovoru SMS, ADR 0036). Zmizelý vstup se nenahrazuje jinou zprávou;
     * - odpověď tahu v rozhovoru na hovor ({@see OutboundContent::partOfConversation()}) se
     *   neposílá psaně: řekne ji Bára v hovoru (`spoken_in_call`, šev pro #45). Zahajovaná zpráva
     *   a zpráva na pokyn řemeslníka jde po hovoru psaně;
     * - když si zákazník řekl o jiný kanál, jde zpráva jím (`$via`). Že si o něj řekl, pozná
     *   model, ne kód; kanál předá tah (`reply_customer`) nebo návrh výslovně, vždy s `$reachableOnly` (#1593).
     *   Hovor (`zavolejte mi`) je `spoken_in_call` pro #45;
     * - řemeslník, který píše sám, vybere kanál taky jako `$via` (#180: „řemeslník vybere kanál,
     *   výchozí je kanál, kterým zákazník psal naposledy“). S `$reachableOnly` jde zpráva jen
     *   kanálem z nabídky ({@see self::offer()}), jinak je odmítnutí `unreachable_channel`;
     * - zpráva, kterou zahajujeme (neodpovídá na vstup `$replyTo` a není odpovědí v rozhovoru), jde bez volby kanálu
     *   kanálem, který si člověk přeje, když jím jde psát ({@see ReachableChannels::preferred()}, #1996, zakladatel
     *   13. 12. 2026: „Vše, co zahajujeme“); odpověď v rozhovoru jde dál tam, odkud zákazník napsal;
     * - místnost bez příchozí zprávy (člověk ještě nenapsal) má jen první zprávu na zapsaný kontakt člověka
     *   (#1921, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl jinak.“): kanálem `$via`
     *   s `$reachableOnly`, ne na vstup (`$replyTo`) a ne kanálem, který by vybralo pravidlo výše.
     *
     * @param  string|null  $replyTo  vstup místnosti, na který zpráva odpovídá
     * @param  string|null  $via  kanál, o který si zákazník řekl (určí model) nebo který vybral řemeslník, jinak `null`
     * @param  bool  $reachableOnly  jen kanálem, kterým jde zprávu teď doručit
     * @param  bool  $waitsForWindow  zpráva počká na okno zpráv firmy („Ráno v …“, {@see Tradesman\TradesmanMessages::morning()})
     */
    public function send(Actor $actor, string $roomId, RenderedTemplate|ApprovedReply|CheckedReply|TradesmanText $content, InitiatedBy $initiatedBy, string $idempotencyKey, ?string $replyTo = null, ?string $via = null, bool $reachableOnly = false, bool $waitsForWindow = false): Result
    {
        $companyId = $actor->companyId ?? throw new LogicException('Zprávu zákazníkovi posílá parťák za firmu.');
        $message = CompanyContext::run($companyId, function () use ($companyId, $roomId, $content, $initiatedBy, $replyTo, $via, $reachableOnly, $waitsForWindow) {
            $room = RoomRedirect::find($roomId);
            if ($room === null) {
                return RefuseOutbound::nowhere($roomId, $replyTo);
            }
            $roomId = $room->id;
            $inbound = $this->timeline->replyInput($roomId, $replyTo);
            // Zahajovaná zpráva bez volby kanálu jde kanálem přání (#1996). TODO(#1997): kontrola zprávy Hlídače (`write_customer`) bere pokyny kanálu poslední zprávy zákazníka, ne tohoto.
            $preferred = $via === null && $replyTo === null && ! $content->partOfConversation()
                ? $this->reachable->preferred(Addressee::recipient($companyId, $roomId, $inbound?->id)) : null;
            [$via, $reachableOnly] = $preferred === null ? [$via, $reachableOnly] : [$preferred, true];
            if ($inbound === null && ($replyTo !== null || $via === null || ! $reachableOnly)) {
                return RefuseOutbound::nowhere($roomId, $replyTo);
            }
            $asked = $via === null ? null : $this->channels->find($via);
            if ($via !== null && $asked === null) {
                return RefuseOutbound::unknownChannel($roomId, $replyTo, $via);
            }
            // Kanál na přání zákazníka mluvený = hovor; jinak jen odpověď v rozhovoru na hovor.
            $spoken = $asked !== null ? $asked->spokenReplies() : ($inbound !== null && $this->channels->get($inbound->channel)->spokenReplies() && $content->partOfConversation());

            if ($spoken) {
                return RefuseOutbound::spoken($roomId, $replyTo);
            }
            $channel = $asked?->replyVia() ?? $this->replyChannel->of($inbound ?? throw new LogicException('Bez vstupu jde zpráva jen vybraným kanálem.'));

            if ($reachableOnly && ! $this->reachable->reaches($this->channels->get($channel), Addressee::recipient($companyId, $roomId, $inbound?->id))) {
                return RefuseOutbound::unreachable($roomId, $replyTo, $channel);
            }

            return new OutboundMessage($companyId, $roomId, $channel, $inbound?->id, $content, $initiatedBy, $this->personas->of($companyId), $waitsForWindow);
        });

        return $message instanceof RefuseOutbound
            ? $this->actions->run($actor, $message, RefuseOutbound::key($idempotencyKey))
            : $this->container->make(OutboundMessages::class)->send($actor, $message, $idempotencyKey);
    }

    /**
     * Uložený výsledek zprávy poslané pod klíčem `$idempotencyKey`, nebo `null`, když žádná nebyla
     * (#771): zařazená zpráva, nebo původní odmítnutí, stejný klíč dá vždy stejný výsledek.
     * Porovnává se to, co opravdu záleží na požadavku: text, volba „Ráno v …“ (`$waitsForWindow`)
     * a kanál jen když ho řemeslník vybral (`$via`), výchozí se odvozuje z poslední příchozí zprávy. Uložená místnost je ta, která
     * byla aktuální při prvním pokusu, takže stačí, aby s `$roomId` byla teď jedna
     * ({@see RoomRedirect::merged()}). Záznam odmítnutí hranice text ani kanál nemá (osobní údaje
     * se v něm nemnoží), porovná se u něj aktér a místnost.
     *
     * @throws IdempotencyKeyConflict klíč patří jinému příkazu
     */
    public function stored(Actor $actor, string $roomId, string $body, ?string $via, string $idempotencyKey, bool $waitsForWindow): ?Result
    {
        $companyId = $actor->companyId ?? throw new LogicException('Zprávu zákazníkovi posílá parťák za firmu.');
        $rooms = CompanyContext::run($companyId, fn () => RoomRedirect::merged($roomId));

        return $this->container->make(OutboundMessages::class)->stored($actor, $rooms, $body, $via, $idempotencyKey, $waitsForWindow)
            ?? $this->actions->rejectedWith($actor, RefuseOutbound::class, RefuseOutbound::key($idempotencyKey), [], ['roomId' => $rooms]);
    }

    /** Vstup `$inputId` místnosti `$roomId`, na který půjde psaná odpověď; `null`, když zmizel nebo se na jeho kanál odpovídá v hovoru. */
    private function writtenReplyInput(string $roomId, string $inputId): ?RoomMessage
    {
        $room = RoomRedirect::find($roomId);
        $inbound = $room === null ? null : $this->timeline->replyInput($room->id, $inputId);

        return $inbound === null || $this->channels->get($inbound->channel)->spokenReplies() ? null : $inbound;
    }

    /** Komu by zpráva odpovídající na vstup `$inbound` patřila (pravidlo {@see Addressee}). */
    private function recipient(RoomMessage $inbound): Recipient
    {
        return Addressee::recipient($inbound->company_id, $inbound->room_id, $inbound->id);
    }
}
