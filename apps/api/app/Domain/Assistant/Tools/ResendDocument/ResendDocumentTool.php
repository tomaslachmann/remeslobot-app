<?php

namespace App\Domain\Assistant\Tools\ResendDocument;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteSending;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ResendDocument\ResendDocumentCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Poslat doklad znovu nebo jiným kanálem `resend_document(document_id, channel?)` (#1512, UC-8 story #51): řemeslník
 * řekne „pošli Novákovi fakturu znovu na e-mail“ a kód založí kartu „Poslat znovu?“ ({@see ResendDocumentCommand}) nad
 * vystavenou fakturou nebo dobropisem. Zákazníkovi nic neodejde bez souhlasu; souhlas pošle touž šablonu s odkazem do
 * portálu jako vystavení. Kanál na přání ověří {@see ChannelWish} proti kanálům, kterými jde zákazníkovi dokladu teď
 * psát (`PersonContact::offer()`); bez přání jde výchozím kanálem zákazníka (`PortalMessages::defaultChannel()`),
 * i na zapsaný kontakt bez místnosti. Kanál, který nejde, zákazník bez kontaktu, s kontaktem, na který teď nejde psát
 * (#2035), nebo se zákazem kontaktu: karta nevznikne a Bára dostane, co dál (zeptat se na adresu, nabídnout kanál,
 * který jde, odkázat na Sdílet v aplikaci). Adresu model nedodává: nový kontakt jde jen
 * přes zápis člověka.
 *
 * Na jeden doklad čeká nejvýš jedna karta: nová s jiným kanálem nahradí čekající (`REPLACING document_id`,
 * {@see CommandCards}), stejná nevznikne podruhé. Jen v režimu řemeslník; zákazník, kterému doklad nepřišel, se dostane
 * k řemeslníkovi otázkou `ask_tradesman` a nic mu neodejde samo. Třída nástroje je založení karty.
 */
final readonly class ResendDocumentTool implements TurnTool
{
    public const string NAME = 'resend_document';

    /** Nová karta nahradí čekající kartu téhož dokladu. */
    private const array REPLACING = ['document_id'];

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne poslat zákazníkovi znovu vystavenou fakturu nebo dobropis, když ti to řemeslník řekne („pošli Novákovi fakturu znovu na e-mail“, „nepřišla mu, pošli mu ji SMS“). '
        .'Pošli document_id dokladu, nebo jeho adresu invoices/… či credit_notes/…; když ho nemáš, najdi ho přes search_records nebo get_record. '
        .'Zákazník dostane stejnou zprávu s odkazem do portálu jako při vystavení. Neodejde hned, až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE.' '
        .'Dokud neschválí, neříkej, že doklad odešel.';

    private const string DOCUMENT_DESCRIPTION = 'ID vystaveného dokladu z dřívějšího výsledku, nebo jeho adresa invoices/… či credit_notes/….';

    private const string CHANNEL_DESCRIPTION = 'Kanál, kterým doklad poslat, jen když ho řemeslník řekl (SMS je sms, e-mail email); jinak vynech a půjde kanálem, kterým zákazníkovi teď jde psát.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_PROPOSED = 'Karta k opětovnému poslání dokladu nevznikla: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_DOCUMENT = 'doklad s tímhle document_id ve firmě nenajdu. Najdi ho přes search_records a pošli jeho ID.';

    /** Co Bára s důvodem udělá, podle kódu odmítnutí karty. TODO(#746): změna textu pro model bez evalu. */
    public const array HINTS = [
        'document_draft' => ' Řekni to řemeslníkovi a nabídni mu, že ho vystavíš a pošleš.',
    ];

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string REFUSED = self::NOT_PROPOSED.'zákazník řekl, ať mu nepíšeme, takže mu doklad znovu neposílám. Řekni to řemeslníkovi.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_CONTACT = self::NOT_PROPOSED.'zákazník nemá kontakt, kudy mu doklad poslat. Zeptej se řemeslníka na jeho telefon nebo e-mail a zapiš ho přes record_person; pak zavolej resend_document znovu.';

    /** Zákazník kontakt má, ale teď na něj psát nejde (#2035). TODO(#746): změna textu pro model bez evalu. */
    public const string UNREACHABLE = self::NOT_PROPOSED.'zákazník kontakt má, ale teď na něj doklad poslat nejde. Řekni to řemeslníkovi.'.PortalLinkSharing::SAY;

    /**
     * Zákazník má vymazané údaje (#297): není kam poslat a kontakt k němu zapsat nejde. Kde doklad je, říká jedna věta
     * pro oba druhy bez větvení: fakturu ukazuje seznam dokladů, dobropis jen vyřízená karta ({@see CreditNoteSending::PDF_AT_CARD}).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string ERASED = self::NOT_PROPOSED.'zákazník má vymazané osobní údaje, takže mu doklad poslat nejde. Řekni to řemeslníkovi; na kontakt ani jméno se neptej. '
        .'Fakturu má v aplikaci v dokladech; '.CreditNoteSending::PDF_AT_CARD;

    /** Proč karta bez kanálu nevznikla, podle kódu {@see PortalMessages::unsentReason()}; jiný kód je {@see self::NO_CONTACT}. */
    private const array UNSENT = [
        PortalMessageOutcome::UNREACHABLE => self::UNREACHABLE,
    ];

    /** Co dál, když kanál na přání nejde ({@see ChannelWish::refusal()}). TODO(#746): změna textu pro model bez evalu. */
    public const string OTHER_CHANNEL = 'Karta nevznikla. Zeptej se řemeslníka na adresu a zapiš ji přes record_person, nebo mu nabídni kanál, který jde; pak zavolej resend_document znovu.';

    private const string FAILED = 'Karta k opětovnému poslání dokladu nešla založit';

    public function __construct(private CommandCards $cards, private ResendDocumentCommand $command, private ChannelWish $wish) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'document_id' => ['type' => 'string', 'description' => self::DOCUMENT_DESCRIPTION],
                ChannelWish::FIELD => $this->wish->schema(self::CHANNEL_DESCRIPTION),
            ],
            'required' => ['document_id'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Nástroj jen zakládá kartu; doklad pošle až příkaz po souhlasu.
        return RaiseProposal::class;
    }

    /** Zákazník dokladu, kterého brána porovná se zákazníkem tahu; `null` bez dokladu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $id = self::documentId($call);

        return $id === null ? null : CompanyContext::run($turn->companyId, function () use ($id): ?string {
            $document = Document::query()->find($id);

            return $document === null ? null : DocumentCustomer::of($document);
        });
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $id = self::documentId($call);

        return $id === null
            ? ToolOutcome::error(self::NOT_PROPOSED.self::NO_DOCUMENT)
            : $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->card($call, $run, $id), self::FAILED, self::REPLACING, cardInResult: true);
    }

    /** Karta nad dokladem `$id` s kanálem z přání nebo výchozím, nebo proč nevznikla. Běží ve firmě tahu. */
    private function card(ToolCall $call, ToolRun $run, string $id): Deferral|ToolOutcome
    {
        $document = Document::query()->find($id);
        if ($document === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.self::NO_DOCUMENT);
        }
        // Koncept poslat nejde vůbec: důvod dřív než zákaz kontaktu nebo chybějící kanál.
        if ($document->state !== Document::ISSUED) {
            return ToolOutcome::error(self::NOT_PROPOSED.ResendDocumentCommand::DRAFT.self::HINTS['document_draft']);
        }
        if (ErasedCustomerDocuments::includes($document)) {
            return new ToolOutcome(self::ERASED);
        }
        $recipient = PortalMessageRecipient::ofDocument($document);
        if (RoomCustomer::personRefused($recipient->personId)) {
            return new ToolOutcome(self::REFUSED);
        }
        // Kontakt a odeslání z kontejneru až při volání: registr nástrojů žije celý běh workeru, odeslání se skládá za běhu.
        $refusal = $this->wish->refusal($call, app(PersonContact::class)->offer($recipient->personId), self::OTHER_CHANNEL);
        if ($refusal !== null) {
            return new ToolOutcome($refusal);
        }
        $messages = app(PortalMessages::class);
        $channel = ChannelWish::of($call) ?? $messages->defaultChannel($recipient);
        if ($channel === null) {
            return new ToolOutcome(self::UNSENT[$messages->unsentReason($recipient)] ?? self::NO_CONTACT);
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $input = ['document_id' => $document->id, ChannelWish::FIELD => $channel, 'preview' => $this->command->previewOf($document)];
        try {
            $this->command->validate($input, $subject);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage().(self::HINTS[$rejection->reasonCode] ?? ''));
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(ResendDocumentCommand::NAME, $input));
    }

    /** `document_id` z volání (ID nebo adresa záznamu dokladu), nebo `null`. */
    private static function documentId(ToolCall $call): ?string
    {
        $given = $call->input['document_id'] ?? null;

        return is_string($given) ? RecordAddress::idOf($given) : null;
    }
}
