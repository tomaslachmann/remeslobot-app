<?php

namespace App\Domain\Proposals\Commands\SendQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\CardPreview\DocumentCardPreview;
use App\Domain\Proposals\CardPreview\SpokenCardPreview;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\ComposesFacts;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\Quotes\QuoteCardTarget;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\Returned\ReturnedQuote;
use App\Domain\Proposals\Commands\UndoesOnRefusal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentKey;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\SpokenTime;

/**
 * Karta „Poslat nabídku?“ (#1531, story #47): verzi nabídky řemeslník schválí podpisem zařízení a {@see SendQuote} ji za
 * něj odešle. Vstup je nabídka a verze agregátu (`quote_id`, `expected_version`), tedy totéž, co podepisuje přímé
 * odeslání; verze agregátu váže i obsah, protože každá úprava ji posune. Text karty (komu, částka k úhradě, platnost)
 * skládá kód z poslední verze nabídky ({@see ComposesText}). Karta, kterou by odeslání odmítlo (verze se mezitím
 * změnila, je odeslaná, má odhad sazby DPH, nabídka je přijatá), ani karta nabídky s uplynulou platností nevznikne; nová verze konceptu starou kartu
 * nahradí (`REPLACING quote_id` v nástroji `send_quote`), starý souhlas propadne na verzi agregátu.
 *
 * Podpis vždy (`requiresSignature`): odeslaná cena zavazuje a povolení oblasti podpis nenahradí (zakladatel
 * 21. 11. 2026: „Podpis vždy (Recommended)“; {@see SendQuote} nenese `GrantReplacesSignature`).
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), nabídka musí být jeho zakázky. Zákazník nabídky neposílá.
 *
 * Platnost se ověří při vzniku karty i znovu při souhlasu: karta schválená až po konci platnosti nabídku neodešle.
 *
 * Jeden souhlas verzi odešle a pošle zákazníkovi zprávu s odkazem do portálu (#1530, {@see QuoteSentMessage}) kanálem
 * z karty (`channel`, bez kanálu důvod `preview.unsent` jako u faktury). Text karty kanál říká, věta souhlasu řekne,
 * kudy odkaz odchází, kdy odejde, nebo proč neodešel. Zpráva, která neodejde, odeslání verze nevrací.
 *
 * Odmítnutá karta zahodí úpravu, kterou nesla ({@see self::refused()}); když kvůli ní zákazník nedostal původní nabídku,
 * Bára se po zahození zeptá, jestli mu ji poslat (vrácená změna: {@see ReturnedChanges}, {@see ReturnedQuote}).
 * {@see ReturnedChanges} se bere z kontejneru až při použití: sahá na svátky, scoped službu, a příkaz drží katalog
 * nástrojů celý běh workeru (`TurnToolsGraphTest`).
 */
final readonly class SendQuoteCommand implements CarriesMessageText, ComposesFacts, ExplainsMissingAggregate, InformsCustomer, LabelsKind, PayloadForModel, ReportsOutcome, UndoesOnRefusal
{
    public const string NAME = 'send_quote';

    /** Pole vstupu karty; `preview` nese `unsent` (proč zpráva s odkazem bez kanálu neodejde), položky se součty verze ({@see DocumentCardPreview}, #1532), název zakázky a znění zprávy ({@see QuoteSentCardPreview}). */
    public const array FIELDS = ['quote_id', 'expected_version', 'channel', 'preview'];

    /** Text karty bez konce: částka k úhradě s větou o dani, komu a platnost; konec s kanálem dodá {@see QuoteSentMessage}. */
    private const string TEXT = 'Poslat nabídku na %s (%s)%s';

    /** Platnost v textu karty a ve větě souhlasu. */
    private const string VALID = ' s platností do %s';

    /** Věta souhlasu bez konce; o zprávě s odkazem řekne {@see QuoteSentMessage::note()}. */
    private const string OUTCOME = 'Nabídka na %s (%s) je odeslaná%s.';

    /** Po odmítnutí: úprava je pryč ({@see self::refused()}). */
    private const string DISCARDED = 'Úprava nabídky, která ještě neodešla, je zahozená.';

    /** Co po zahozené úpravě zůstalo: částka, komu a platnost odeslané verze; konec podle zprávy s ní ({@see self::keptEnding()}). */
    private const string KEPT = ' Zůstává nabídka na %s (%s)%s';

    /** Konec {@see self::KEPT}, když zpráva s odkazem na verzi k zákazníkovi odešla. */
    private const string KEPT_REACHED = ', kterou už zákazník dostal.';

    private const string CODE = 'invalid_payload';

    /** Platnost uplynula; stejná věta při vzniku karty i při souhlasu. */
    private const string LAPSED = 'Platnost nabídky už uplynula.';

    /** Nabídka mezitím zmizela (smazaný koncept); věta stejná jako v ověření karty. */
    private const string QUOTE_GONE = QuoteCardTarget::GONE;

    public function __construct(private Actions $actions, private QuoteCardTarget $target, private QuoteSentMessage $message, private QuoteSentCardPreview $preview) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** Znění zprávy s odkazem do portálu z náhledu karty ({@see DocumentCardPreview::message()}). */
    public function messageText(array $input): ?string
    {
        return DocumentCardPreview::message($input);
    }

    public function kindLabel(): string
    {
        return 'odeslání nabídky';
    }

    /**
     * „Poslat nabídku na 34 800 Kč (Jan Novák, 777 123 456) s platností do 10. ledna zákazníkovi SMS?“ z poslední verze
     * nabídky a kanálu ze vstupu; bez kanálu řekne, proč odkaz neodejde (`preview.unsent`).
     */
    public function text(array $input): ?string
    {
        $quote = QuoteCardTarget::quote($input['quote_id'] ?? null);
        $revision = $quote?->latestRevision();
        $payable = $revision?->spokenPayable();
        $ending = $this->message->ending($input);
        if ($quote === null || $revision === null || $payable === null || $ending === null) {
            return null;
        }

        return sprintf(self::TEXT, $payable, QuoteCardTarget::customer($quote), self::validity($revision)).$ending;
    }

    /**
     * Položky a součty verze, ze které je text karty složený (`preview`, snímek z doby vzniku karty; #1717 B1'), v měně
     * nabídky. Starou kartu po úpravě položek tak Bára i kontrola znají i s cenou za jednotku, kterou verze už nemá.
     */
    public function composedFacts(array $input): array
    {
        $currency = QuoteCardTarget::quote($input['quote_id'] ?? null)?->latestRevision()?->currency;

        return is_array($input['preview'] ?? null) && is_string($currency) ? SpokenCardPreview::facts($input['preview'], $currency) : [];
    }

    /**
     * „Nabídka na 34 800 Kč (Jan Novák, 777 123 456) je odeslaná s platností do 10. ledna. Odkaz na ni odchází zákazníkovi
     * SMS.“ z odeslané verze; o zprávě podle výsledku uloženého při odeslání (čte se živě).
     */
    public function outcomeNote(Result $result): ?string
    {
        $revision = self::revision($result);
        $about = $revision === null ? null : self::about($revision);

        return $about === null ? null : sprintf(self::OUTCOME, ...$about).$this->message->note(Company::current()->id, $result);
    }

    /**
     * Částka, zákazník a platnost verze `$revision`, jak je říkají věty o výsledku karty; `null`, když nabídka už není
     * nebo částku nejde říct. Čte ve firmě z kontextu volajícího.
     *
     * @return array{string, string, string}|null
     */
    public static function about(QuoteRevision $revision): ?array
    {
        $quote = QuoteCardTarget::quote($revision->quote_id);
        $payable = $revision->spokenPayable();

        return $quote === null || $payable === null ? null : [$payable, QuoteCardTarget::customer($quote), self::validity($revision)];
    }

    /** Verze nabídky, kterou nese výsledek akce. */
    private static function revision(Result $result): ?QuoteRevision
    {
        $id = $result->data['revision_id'] ?? null;

        return is_string($id) ? QuoteRevision::query()->find($id) : null;
    }

    /** Náhled nabídky s částkami v korunách ({@see SpokenCardPreview::forModel()}). */
    public function payloadForModel(array $payload): array
    {
        return [...$payload, 'preview' => SpokenCardPreview::forModel($payload['preview'] ?? null)];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        if (! is_array($input['preview']) || ! array_key_exists('unsent', $input['preview'])) {
            throw new Rejection(self::CODE, 'Karta musí nést preview s údajem unsent a s položkami a součty nabídky.');
        }
        if ($this->message->ending($input) === null) {
            throw new Rejection(self::CODE, 'Neznámý kanál odeslání nebo důvod, proč odkaz neodejde.');
        }
        $quote = $this->target->assertTarget($input, $subject);
        if ($quote->state === Quote::ACCEPTED) {
            throw new Rejection('quote_closed', 'Přijatou nabídku už poslat znovu nejde. Vícepráce patří do nové nabídky.');
        }
        $revision = $quote->latestRevision();
        if (! DocumentCardPreview::matches(array_diff_key($input['preview'], ['unsent' => true]), $this->preview->of($quote, is_string($input['channel'] ?? null) ? $input['channel'] : null))) {
            throw new Rejection(self::CODE, 'Položky, součty a znění zprávy na kartě nesedí s nabídkou.');
        }
        $unsendable = self::unsendable($revision);
        if ($unsendable !== null) {
            throw $unsendable;
        }
    }

    /**
     * Obchodní důvod, proč verzi `$revision` teď poslat nejde (už odeslaná, odhad sazby DPH, uplynulá platnost), nebo
     * `null`. Jedno místo pro založení karty i pro úpravu položek na kartě (`QuoteCardLines`, důvody `blockers`);
     * technická odmítnutí (tvar vstupu, verze, subjekt) sem nepatří.
     */
    public static function unsendable(QuoteRevision $revision): ?Rejection
    {
        try {
            SendQuote::assertSendable($revision);
        } catch (Rejection $rejection) {
            return $rejection;
        }

        return self::lapsed($revision);
    }

    public function messageWindows(array $input): array
    {
        return ($input['channel'] ?? null) === null ? [] : [QuoteSentMessage::window()];
    }

    /** Zpráva slibuje, že nabídku jde přijmout: musí odejít do konce její platnosti. */
    public function mustKnowBy(array $input): array
    {
        $revision = QuoteCardTarget::quote($input['quote_id'] ?? null)?->latestRevision();
        $expiresAt = $revision === null ? null : QuoteMessageClaim::ofRevision($revision, Company::current()->timezone)->expiresAt;

        return $expiresAt === null ? [] : [$expiresAt];
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    /**
     * Platnost se ověří znovu: karta schválená po konci platnosti by odeslala nabídku, kterou zákazník nemůže přijmout
     * (`SendQuote` sám platnost nehlídá). Smazaný koncept tu projde a odmítne ho až akce ({@see self::missingAggregate()}).
     *
     * Po odeslání pošle zprávu s odkazem do portálu ({@see QuoteSentMessage::send()}): běží v uloženém bodě a odeslání
     * verze nikdy nevrací. Zpráva, která neodejde (zákaz kontaktu, kanál nejde doručit), nechá verzi odeslanou a věta
     * souhlasu řekne proč (rozhodnutí 12. 12. 2026 v review #1950).
     *
     * Znění zprávy z karty (`preview.message`) se při souhlasu nesrovnává: ověřilo se při vzniku karty a tady se zpráva
     * vykreslí znovu z aktuální šablony, persony a časového pásma firmy. Změna některé z nich mezi kartou a souhlasem
     * pošle aktuální znění (rozhodnutý okraj, zakladatel 13. 12. 2026); částku a platnost hlídá `expected_version`.
     * Název zakázky se znovu nečte: zpráva řekne ten z karty (`preview.job_title`), který řemeslník schválil (#2004).
     */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $quote = QuoteCardTarget::quote($command->input['quote_id'] ?? null);
        $lapsed = $quote === null ? null : self::lapsed($quote->latestRevision());
        if ($lapsed !== null) {
            return Result::rejected($lapsed);
        }

        $sent = $this->actions->run($actor, SendQuote::fromApproved($command), $command->idempotencyKey, $command->signature);

        return $sent->ok() ? $this->message->send($sent, $actor, $command) : $sent;
    }

    /**
     * Úprava odeslané nabídky, kterou řemeslník odmítl poslat, se zahodí (zakladatel 25. 12. 2026: „Ano, odmítnutí ji
     * zahodí“): jinak by zákazník kvůli ní nepřijal ani verzi, kterou už má. Jen úprava, kterou karta nesla: novější
     * verzi, na kterou se karta neptala, odmítnutí nechá. Zůstane i to, co zákazníkovi nic neblokuje, protože odeslanou
     * verzi přijmout nemůže: koncept nabídky, která ještě neodešla (story #47, UC-1), a úprava odmítnuté, stažené
     * ({@see SentQuotes::withNewerVersion()}) nebo prošlé nabídky. Řemeslník je může upravit a poslat později.
     */
    public function refused(Actor $actor, ApprovedCommand $refused): ?Result
    {
        $done = $this->actions->completed($actor, DiscardQuoteEdit::class, $refused->idempotencyKey);
        $quote = QuoteCardTarget::quote($refused->input['quote_id'] ?? null);
        if ($done !== null || $quote === null || $quote->version !== ($refused->input['expected_version'] ?? null)) {
            return $done;
        }
        $sent = SentQuotes::withNewerVersion([$quote->id]) === [] ? null : SentQuotes::latest($quote->id);
        if ($sent === null || self::lapsed($sent) !== null) {
            return null;
        }

        return $this->actions->run($actor, new DiscardQuoteEdit($quote->id, $quote->version), $refused->idempotencyKey);
    }

    /** „Úprava nabídky, která ještě neodešla, je zahozená. Zůstává nabídka na 7 000 Kč (Jan Novák, 777 123 456) s platností do 5. prosince, kterou už zákazník dostal.“ Když zpráva s ní čeká nebo neodešla, místo „kterou už zákazník dostal“ to řekne věta o odkazu ({@see QuoteSentMessage::note()}); když se neví, jestli odešla, nic. Za ní je, že se Bára na poslání původní už ptá ({@see ReturnedQuote::NOTE}). Když odeslaná verze mezitím prošla, jen první věta. */
    public function refusalNote(Result $result): string
    {
        $kept = self::revision($result);
        $about = $kept === null || self::lapsed($kept) !== null ? null : self::about($kept);
        if ($kept === null || $about === null) {
            return self::DISCARDED;
        }

        $asks = app(ReturnedChanges::class)->note(ReturnedQuote::NAME, $kept->quote_id);

        return self::DISCARDED.sprintf(self::KEPT, ...$about).$this->keptEnding($kept, $result).($asks === '' ? '' : " {$asks}");
    }

    /**
     * Konec věty o verzi `$kept` podle zprávy s odkazem na ni. O zprávě, která možná odešla
     * ({@see RoomMessage::mayHaveLeft()}), netvrdí nic: ani že ji zákazník dostal, ani že odchází nebo neodešla.
     */
    private function keptEnding(QuoteRevision $kept, Result $result): string
    {
        $message = RoomMessage::query()->where('idempotency_key', QuoteSentKey::of($kept->id))->first();

        return match (true) {
            $message !== null && in_array($message->status, OutboundStatus::reached(), true) => self::KEPT_REACHED,
            $message !== null && $message->mayHaveLeft() => '.',
            default => '.'.$this->message->note(Company::current()->id, $result),
        };
    }

    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection
    {
        $quote = $input['quote_id'] ?? null;

        return is_string($quote) && $missing->concerns(Quote::class, $quote) ? new Rejection(self::CODE, self::QUOTE_GONE) : null;
    }

    /** Rozhodnuto implementací: nabídku s uplynulou platností karta neposílá, zákazník by ji nemohl přijmout. */
    private static function lapsed(QuoteRevision $revision): ?Rejection
    {
        return $revision->lapsedOn(Company::current()->today()) ? new Rejection('quote_validity_lapsed', self::LAPSED) : null;
    }

    private static function validity(QuoteRevision $revision): string
    {
        $until = $revision->validUntil();

        return $until === null ? '' : sprintf(self::VALID, SpokenTime::date($until));
    }
}
