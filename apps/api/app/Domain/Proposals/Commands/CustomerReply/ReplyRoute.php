<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundContent;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\Outbound\Route\MessageRoutes;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Memo\ScopedMemo;
use Carbon\CarbonImmutable;

/**
 * Původ a kanál odpovědi z karty `customer_reply`: jediné místo, které je skládá z obsahu návrhu, pro odeslání
 * ({@see CustomerReplyCommand::execute()}) i pro kartu, která ukazuje, kudy odpověď půjde teď (#788, {@see self::of()}).
 */
final readonly class ReplyRoute
{
    public function __construct(private MessageRoutes $routes, private TurnOrigins $origins, private MessageOrigins $messageOrigins, private PersonContact $contact) {}

    /**
     * Původ, který tvrdí vstup příkazu, pokud ho dokládá karta ({@see self::allowed()}); jinak `assistant` (nejpřísnější
     * hranice). `null`, když vstup žádný platný nenese.
     *
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public function origin(array $input, ?string $turnId): ?InitiatedBy
    {
        $claimed = InitiatedBy::tryFrom(is_string($input['initiated_by'] ?? null) ? $input['initiated_by'] : '');
        if ($claimed === null) {
            return null;
        }

        return $claimed === $this->allowed($input, $turnId) && ($claimed !== InitiatedBy::Reply || self::replyTo($input) !== null) ? $claimed : InitiatedBy::Assistant;
    }

    /**
     * Kanál, kterým odpověď jde: kanál na přání (#1593), jinak u první zprávy člověku, který ještě nenapsal, kanál jeho
     * zapsaného kontaktu (#1926) a jen když její původ karta dokládá ({@see self::allowed()}); jinak `null` a platí výchozí pravidlo kanálu.
     *
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public function via(array $input, string $roomId, ?string $turnId, InitiatedBy $origin): ?string
    {
        if (is_string($input['channel'] ?? null)) {
            return $input['channel'];
        }

        return $origin === $this->allowed($input, $turnId) && self::replyTo($input) === null ? $this->contact->firstChannel($roomId) : null;
    }

    /**
     * Kudy by odpověď odešla, kdyby ji řemeslník schválil teď: odeslání rozhoduje stejnou cestou
     * ({@see CustomerOutbox::send()}), jen se nic nezařadí. `null`, když by neodešla: hranice ji odmítne (bez kontaktu,
     * kanál nedoručuje, vstup zmizel) nebo ji zastaví nastavení zákazníka při zařazení ({@see CustomerStop::queued()}: zákaz
     * kontaktu, „nikdy nezahajuj“, „mluvím jen já“). Kontrolu obsahu dělá {@see self::delivery()}.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @param  OutboundContent  $content  zpráva, jak by ji schválení předalo odchozím zprávám
     * @param  Consent  $consent  souhlas, který by jí schválení dalo ({@see ReplyContent::delivery()})
     */
    public function of(array $input, Proposal $proposal, OutboundContent $content, Consent $consent): ?MessageRoute
    {
        $origin = $this->origin($input, $proposal->turn_id);
        $route = $this->chosen($input, $proposal->company_id, $proposal->subject_id, $proposal->turn_id, $content->partOfConversation());
        if ($origin === null || $route === null) {
            return null;
        }
        // Zařazení by ji zastavilo stejnou kontrolou ({@see CustomerStop::queued()}) se vstupy obsahu `$content`, jak je předá
        // fronta, i s příznakem zprávy zahajované Bárou (#2064).
        [$rules, $held, $silent, $replyTo] = [$this->messageOrigins->of($origin), $content->heldAsAssistant(), $content->allowedWhenSilent(), self::replyTo($input)];
        // Schválí ji řemeslník: úkon nese jeho souhlas, takže ji drží zákaz, ne „zeptej se“, na které právě odpovídá.
        $act = $this->act($input, $proposal, $content, $route->roomId, $consent);
        $stop = CustomerStop::queued($route->roomId, $rules, $held, $silent, $replyTo, $act);

        return $stop === null ? $route : null;
    }

    /**
     * Úkon zprávy z karty, jak ho zařadí fronta, se souhlasem `$consent`; `null` u zprávy, o které dohody nerozhodují, a
     * u karty bez platného původu. `$topic` je téma, které na kartě označila Bára; schválená zpráva ho nenese, její další
     * zpráva ano. Jestli je její zakázka jistá, říká {@see self::jobConfirmed()}.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function act(array $input, Proposal $proposal, OutboundContent $content, string $roomId, ?Consent $consent = null, ?string $topic = null): ?Act
    {
        $origin = $this->origin($input, $proposal->turn_id);
        $references = $content->references();
        $jobId = $this->jobId($input, $proposal->turn_id);
        $held = $content->heldAsAssistant();

        return $origin === null ? null : app(MessageActs::class)->queued($roomId, $this->messageOrigins->of($origin), $held, CustomerStop::released($held, $content->allowedWhenSilent()), $references['template'] ?? null, $references['topic'] ?? $topic, self::replyTo($input), $jobId === null ? null : Job::ref($jobId), $consent, self::jobConfirmed($input, $consent));
    }

    /**
     * Trasa, kterou příkaz se vstupem `$input` z tahu `$turnId` pošle zprávu do místnosti `$roomId`, bez ohledu na zákazy:
     * tatáž pro kartu, která teprve vzniká (její věta ukáže kontakt, #2064), i pro uloženou ({@see self::of()}). `null`,
     * když by ji hranice odmítla. Čte ve firmě volajícího.
     *
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public function chosen(array $input, string $companyId, string $roomId, ?string $turnId, bool $partOfConversation): ?MessageRoute
    {
        $origin = $this->origin($input, $turnId);
        if ($origin === null) {
            return null;
        }
        $via = $this->via($input, $roomId, $turnId, $origin);
        $route = $this->routes->choose($companyId, $roomId, $partOfConversation, self::replyTo($input), $via, $via !== null);

        return $route instanceof MessageRoute ? $route : null;
    }

    /**
     * Odpověď z karty a s čím by odešla, kdyby ji řemeslník schválil teď ({@see ReplyContent::delivery()}); `null`, když by ji
     * schválení odmítlo už podle obsahu: stejná kontrola jako v {@see CustomerReplyCommand::execute()} (u vlastního textu
     * Báry zákaz kontaktu, „nikdy nezahajuj“ a „mluvím jen já“). Obsah čte jen firmu, návrh, místnost a vstup; kdo
     * schválí, ještě není. Ve výpisu se ptá trasa i dohody karty a obsah se ověří jednou ({@see ScopedMemo}).
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @return array{reply: array<string, mixed>, key: string, valid_until: CarbonImmutable|null, held_as_assistant?: bool, released_by_tradesman?: bool, consent?: Consent}|null
     */
    public function delivery(array $input, Proposal $proposal): ?array
    {
        /** @var array<string, mixed>|null $reply objekt hlídá validate() */
        $reply = is_array($input['reply'] ?? null) ? $input['reply'] : null;
        if ($reply === null) {
            return null;
        }

        return ScopedMemo::remember(self::class.":delivery:{$proposal->id}:".hash('xxh128', serialize($input)), fn (): ?array => $this->delivered($input, $reply, $proposal));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $reply
     * @return array{reply: array<string, mixed>, key: string, valid_until: CarbonImmutable|null, held_as_assistant?: bool, released_by_tradesman?: bool, consent?: Consent}|null
     */
    private function delivered(array $input, array $reply, Proposal $proposal): ?array
    {
        $replyTo = self::replyTo($input);
        $pending = new ApprovedCommand($proposal->company_id, '', $proposal->id, $proposal->payload_hash, new SubjectRef($proposal->subject_type, $proposal->subject_id), $input, [], '');
        $content = CustomerReplyCommand::content($input);

        return $content->refusal($pending, $reply, $replyTo) === null ? ['reply' => $reply, ...$content->delivery($pending, $reply)] : null;
    }

    /**
     * Do kdy odpověď z karty platí; `null` bez platnosti, i když by ji schválení odmítlo (důvod pak řekne ono).
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function validUntil(array $input, Proposal $proposal): ?CarbonImmutable
    {
        return $this->delivery($input, $proposal)['valid_until'] ?? null;
    }

    /**
     * Zakázka, o které zpráva z karty mluví (#137): zakázka záznamu, který nese její obsah ({@see ReplyContent::jobId()}), jinak
     * ta, nad kterou běžel tah `$turnId`, který kartu založil. Ve výpisu se tah ptá jednou ({@see ScopedMemo}).
     *
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public function jobId(array $input, ?string $turnId): ?string
    {
        /** @var array<string, mixed> $reply objekt hlídá validate() */
        $reply = is_array($input['reply'] ?? null) ? $input['reply'] : [];
        $about = CustomerReplyCommand::content($input)->jobId($reply);

        return $about ?? ($turnId === null ? null : ScopedMemo::remember(TurnOrigins::class.":job:{$turnId}", fn (): ?string => $this->origins->jobOf($turnId)));
    }

    /**
     * Je zakázka zprávy ({@see self::jobId()}) jistá? Řekl ji záznam, nebo ji karta jmenovala a schválil ji člen; dohoda, která
     * kartu schválila za něj, navrženou zakázku nepotvrdí.
     *
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public static function jobConfirmed(array $input, ?Consent $consent): bool
    {
        $by = is_array($input['reply'] ?? null) ? $input['reply'][OwnTextReply::JOB_CONFIRMED] ?? null : null;

        return $by === OwnTextReply::BY_RECORD || ($by === OwnTextReply::ON_CARD && $consent !== null && $consent !== Consent::Agreement);
    }

    /** @param  array<string, mixed>  $input */
    private static function replyTo(array $input): ?string
    {
        return is_string($input['reply_to_input_id'] ?? null) ? $input['reply_to_input_id'] : null;
    }

    /**
     * Původ, který karta dokládá: tah `$turnId`, který ji založil ({@see TurnOrigins::allowed()}). Kartu bez tahu založil kód
     * a původ `tradesman` dokládá obsah, jehož text kód skládá i ověřuje při schválení ({@see ReplyContent::composedByCode()}):
     * schválená pak odejde hned jako každá jiná (zakladatel 23. 12. 2026: „Ano, hned jako každá schválená zpráva
     * (Doporučeno)“). Jinak `null`. Ve výpisu se tah ptá jednou ({@see ScopedMemo}).
     *
     * @param  array<string, mixed>  $input
     */
    private function allowed(array $input, ?string $turnId): ?InitiatedBy
    {
        if ($turnId === null) {
            return CustomerReplyCommand::content($input)->composedByCode() ? InitiatedBy::Tradesman : null;
        }

        return ScopedMemo::remember(TurnOrigins::class.":{$turnId}", fn (): ?InitiatedBy => $this->origins->allowed($turnId));
    }
}
