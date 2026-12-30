<?php

namespace App\Domain\Proposals\Commands\SendQuote;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Commands\Outcome\PortalMessageWording;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\JobTitle\ApprovedJobTitle;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Zpráva zákazníkovi s odkazem na nabídku, kterou karta „Poslat nabídku?“ právě odeslala (#1530, story Nabídka #47):
 * tutéž cestou jako faktura a dobropis ({@see PortalMessages}, {@see IssuedDocumentMessage}). Odkaz vydá
 * `PortalLinks::issueLinked()` pro zakázku nabídky a jejího zákazníka; token je jen v adrese při odeslání (ADR 0005,
 * dodatek ADR 0047). Zákazník, který ještě nenapsal, ji dostane na zapsaný kontakt (`PersonContact`, zakladatel
 * 11. 12. 2026: „vzdy poslat na kontakt“).
 *
 * Kanál vybere karta při vzniku ({@see self::input()}), bez kanálu nese důvod `preview.unsent`; text karty i věta
 * souhlasu se skládají přes {@see PortalMessageWording}. Zpráva běží v uloženém bodě až po odeslání verze a odeslání
 * nikdy nevrací: když neodejde, verze zůstane odeslaná a věta souhlasu řekne proč (rozhodnutí 12. 12. 2026 v review
 * #1950). Klíč zprávy je z odeslané verze ({@see self::key()}): opakované provedení téhož souhlasu nic nového nevydá,
 * nová verze je nová zpráva s novým odkazem a starý platí dál. Zpráva je následek úkonu karty, v noci proto počká
 * na ráno ({@see MorningSend::holdsFollowUp()}) a po konci platnosti nabídky se stáhne ({@see QuoteSentTemplate}).
 */
final readonly class QuoteSentMessage
{
    /** Konec textu karty s kanálem, kterým odkaz na nabídku po souhlasu odejde. */
    private const string TEXT_SENDS = ' zákazníkovi %s?';

    /** Konec textu karty bez kanálu podle kódu `preview.unsent`. */
    private const array TEXTS_UNSENT = [
        PortalMessageOutcome::NO_CONTACT => '? Odkaz na ni zákazníkovi nemám kudy poslat.',
        PortalMessageOutcome::UNREACHABLE => '? Odkaz na ni zákazníkovi teď'.PortalLinkSharing::CANNOT_SEND,
        PortalMessageOutcome::CUSTOMER_REFUSED => '? Zákazník řekl, ať mu nepíšeme, takže mu odkaz na ni nepošlu.',
    ];

    /** Zpráva je zařazená, ne nutně doručená: „odchází“. */
    private const string SENT = ' Odkaz na ni odchází zákazníkovi %s.';

    /** Zpráva podepsaná v noci čeká na ráno: kanál a kdy odejde. */
    private const string HELD = ' Odkaz na ni odejde zákazníkovi %s %s.';

    /** Proč odkaz na odeslanou nabídku neodešel, podle kódu {@see PortalMessageOutcome}; jiný kód je {@see self::FAILED}. */
    private const array UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => ' Odkaz na ni zákazníkovi neodešel: řekl, ať mu nepíšeme.',
        PortalMessageOutcome::NO_CONTACT => ' Odkaz na ni zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.',
        PortalMessageOutcome::UNREACHABLE => ' Odkaz na ni zákazníkovi neodešel'.PortalLinkSharing::NOT_SENT,
        RefuseOutbound::UNREACHABLE_CHANNEL => ' Odkaz na ni zákazníkovi neodešel: kanálem z karty mu ho teď doručit nejde.',
        PortalMessageOutcome::REACHABLE_SINCE_CARD => ' Odkaz na ni zákazníkovi neodešel: když karta vznikla, nebylo kudy mu ho poslat. Teď už mu psát jde.',
        OutboundStatus::Undone->value => ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním vrácena.',
        OutboundStatus::Withdrawn->value => ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.',
    ];

    private const string FAILED = ' Odkaz na ni zákazníkovi neodešel, poslat ho nešlo.';

    public function __construct(private PortalMessages $messages, private Channels $channels, private IssuedDocumentMessage $note, private PortalLinks $links, private QuoteSentCardPreview $preview) {}

    /**
     * Kanál a důvod, proč zpráva bez kanálu neodejde, do vstupu karty nabídky `$quote` (týž tvar jako karta faktury
     * a dobropisu). Čte ve firmě z kontextu volajícího.
     *
     * Náhled nese i položky a součty poslední verze, název zakázky a znění zprávy ({@see QuoteSentCardPreview}, #1532, #2004).
     *
     * @return array{channel: string|null, preview: array<string, mixed>}
     */
    public function input(Quote $quote): array
    {
        $recipient = self::recipient($quote);
        $channel = $this->messages->defaultChannel($recipient);

        return ['channel' => $channel, 'preview' => ['unsent' => $channel === null ? $this->messages->unsentReason($recipient) : null, ...$this->preview->of($quote, $channel)]];
    }

    /**
     * Konec textu karty podle vstupu `$input`: s kanálem ho říká, bez něj důvod `preview.unsent`; `null`, když kanál
     * registr nezná, důvod kód nezná, nebo vstup nese obojí či nic.
     *
     * @param  array<array-key, mixed>  $input
     */
    public function ending(array $input): ?string
    {
        $channel = $input['channel'] ?? null;
        $unsent = data_get($input, 'preview.unsent');
        $wording = new PortalMessageWording(self::TEXT_SENDS, self::TEXTS_UNSENT, null);

        return $channel !== null && $unsent !== null ? null : $wording->phrase($this->channels, $channel, $unsent);
    }

    /**
     * Odeslanou verzi z výsledku `$sent` oznámí zákazníkovi kanálem z karty (`$command->input['channel']`) v téže
     * transakci exekutoru jako odeslání; karta bez kanálu nic neposílá, jen se zapíše proč. Název zakázky je ten ze
     * schválené karty, ne dnešní ({@see ApprovedJobTitle::approved()}). Výsledek odeslání vrací vždy.
     */
    public function send(Result $sent, Actor $actor, ApprovedCommand $command): Result
    {
        $id = $sent->data['revision_id'] ?? null;
        $prepared = is_string($id) ? CompanyContext::run($command->companyId, function () use ($id): ?array {
            $revision = QuoteRevision::query()->find($id);
            $quote = $revision === null ? null : Quote::query()->find($revision->quote_id);

            return $revision === null || $quote === null ? null : [self::recipient($quote), $revision, app(MorningSend::class)->holdsFollowUp($quote->company_id, app(MessageTemplates::class)->get(QuoteSentTemplate::NAME)->sendWindow())];
        }) : null;
        if ($prepared !== null) {
            [$recipient, $revision, $morning] = $prepared;
            $channel = $command->input['channel'] ?? null;
            $title = ApprovedJobTitle::approved($command);
            $this->messages->send($actor, $recipient, QuoteSentTemplate::NAME, self::key($revision->id), is_string($channel) ? $channel : null, fn (): array => [self::claim($revision, $title)], waitsForWindow: $morning);
        }

        return $sent;
    }

    /** Věta souhlasu o zprávě s odkazem na verzi z výsledku `$sent` firmy `$companyId`; prázdná, když se neposílala. */
    public function note(string $companyId, Result $sent): string
    {
        $id = $sent->data['revision_id'] ?? null;

        return is_string($id) ? $this->note->noteOf($companyId, self::key($id), new PortalMessageWording(self::SENT, self::UNSENT, self::FAILED, self::HELD)) : '';
    }

    /**
     * Odkaz do portálu, který zákazník místnosti `$roomId` dostal se zprávou o nabídce `$quoteId` (kterékoli její
     * odeslané verze, od nejnovější zprávy), jen dokud platí a patří zákazníkovi té místnosti
     * ({@see PortalLinks::messageUrl()}); `null`, když taková zpráva neodešla nebo odkaz už neplatí. Pro odpověď
     * zákazníkovi, že nabídku bere (#1962): parťák na straně zákazníka nový odkaz vydat nesmí (vydání je „zákazník
     * nikdy“), pošle tentýž. Čte ve firmě z kontextu volajícího.
     */
    public function sentLink(string $quoteId, string $roomId): ?MessageLinkRef
    {
        $live = $this->sentMessage($quoteId, $roomId);

        return $live === null ? null : new MessageLinkRef((string) $live->link_kind, (string) $live->link_ref);
    }

    /**
     * Zpráva o nabídce `$quoteId`, jejíž odkaz zákazníkovi místnosti `$roomId` platí ({@see self::sentLink()}, totéž
     * pravidlo), i s tvrzeními v řádku zprávy (schválený název zakázky, {@see QuoteMessageClaim::recorded()}); `null`,
     * když taková není. Pro připomenutí nabídky (#56), které nese odkaz i název z téže zprávy. Čte ve firmě volajícího.
     */
    public function sentMessage(string $quoteId, string $roomId): ?RoomMessage
    {
        /** @var list<string> $revisions */
        $revisions = QuoteRevision::query()->where('quote_id', $quoteId)->whereNotNull('sent_at')->pluck('id')->all();
        $keys = array_map(self::key(...), $revisions);
        $messages = RoomMessage::query()->whereIn('idempotency_key', $keys)->where('direction', MessageDirection::Outbound)
            ->whereNotNull('link_ref')->whereNotIn('status', OutboundStatus::dropped())->orderByDesc('created_at')->get(['company_id', 'link_kind', 'link_ref', 'claims']);

        return $messages->first(fn (RoomMessage $message): bool => $this->links->messageUrl($message->company_id, (string) $message->link_ref, $roomId) !== null);
    }

    /**
     * Pustil řemeslník po okamžiku `$since` zastavenou zprávu o poslední odeslané verzi nabídky `$quoteId` („ano“ na otázku,
     * jestli ji poslat; `confirmed_at`) a zákazník ji má, mohl dostat, nebo čeká na odeslání? První odeslání se nepočítá.
     * Čte ve firmě volajícího.
     */
    public function releasedSince(string $quoteId, CarbonInterface $since): bool
    {
        $revision = SentQuotes::latest($quoteId);

        return $revision !== null && RoomMessage::kept()->where('idempotency_key', self::key($revision->id))
            ->whereRaw('confirmed_at > ?::timestamptz', [$since->format('Y-m-d H:i:s.uP')])->exists();
    }

    /** Klíč zprávy s odkazem na odeslanou verzi `$revisionId`: jedna zpráva na odeslání. */
    public static function key(string $revisionId): string
    {
        return "quote:{$revisionId}:sent_message";
    }

    /**
     * ID odeslané verze z klíče zprávy `$key` ({@see self::key()}; tvar klíče zná jen tahle třída, jako
     * `IssuedMessageKey::documentId()`); `null`, když klíč není klíčem zprávy o odeslané nabídce. Pro přílohu e-mailu (#2036).
     */
    public static function revisionId(string $key): ?string
    {
        $parts = explode(':', $key);

        return count($parts) === 3 && Str::isUuid($parts[1]) && self::key($parts[1]) === $key ? $parts[1] : null;
    }

    /**
     * Tvrzení zprávy o odeslané verzi `$revision` s názvem zakázky `$title` ze schválené karty; náhled karty skládá
     * totéž tvrzení s názvem z náhledu ({@see QuoteSentCardPreview}). Čte ve firmě z kontextu volajícího.
     */
    private static function claim(QuoteRevision $revision, ?ApprovedJobTitle $title): QuoteMessageClaim
    {
        return QuoteMessageClaim::ofRevision($revision, Company::current()->timezone, $title);
    }

    /** Zákazník zakázky nabídky a odkaz do portálu její zakázky. Čte ve firmě z kontextu volajícího. */
    private static function recipient(Quote $quote): PortalMessageRecipient
    {
        return PortalMessageRecipient::ofJob($quote->job_id, $quote->id);
    }
}
