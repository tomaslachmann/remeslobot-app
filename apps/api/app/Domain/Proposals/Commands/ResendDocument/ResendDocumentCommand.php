<?php

namespace App\Domain\Proposals\Commands\ResendDocument;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Lines\DocumentLines;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Proposals\CardPreview\DocumentCardPreview;
use App\Domain\Proposals\CardPreview\SpokenCardPreview;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Karta „Poslat znovu?“ (#1512, UC-8 story #51): vystavenou fakturu nebo dobropis pošle zákazníkovi znovu, třeba jiným
 * kanálem („pošli Novákovi fakturu znovu na e-mail“). Souhlas pošle touž šablonu s odkazem do portálu jako vystavení
 * ({@see IssuedDocumentMessage::resend()}, #277); doklad se nemění, posílá se jen zpráva. Vstup je doklad a kanál,
 * který karta říká (`document_id`, `channel`) a položky se součty dokladu pro náhled (`preview`, #1532); kanál vybírá nástroj, karta bez kanálu nevznikne.
 *
 * Bez podpisu: zpráva nemění částku ani doklad a jde jen zákazníkovi dokladu, kterému už jednou odejít měla. Klíč zprávy
 * je z karty ({@see IssuedMessageKey::resend()}): opakované provedení téhož souhlasu nic nového nepošle, nová karta je
 * nová zpráva, takže poslat znovu jde záměrně kolikrát chce řemeslník. Zpráva odchází na jeho výslovný souhlas (původ
 * `tradesman`) a odejde hned; v noci nabídne vedle „Poslat“ i „Ráno v …“ jako sousední karty ({@see OffersMorning},
 * rozhodnutí zakladatele 9. 11. 2026: „Ano, nabídnout i u karet“), zpráva pak počká na okno zpráv své šablony.
 * Zákazník, který řekl „nepište mi“, ji nedostane.
 *
 * Když zpráva neodejde (zákaz kontaktu, kanál mezitím nejde doručit), souhlas skončí odmítnutím s důvodem, ať Bára po
 * pravdě řekne, že doklad znovu neodešel; kudy jde, říká už text karty.
 */
final readonly class ResendDocumentCommand implements CarriesMessageText, ComposesText, LabelsKind, OffersMorning, PayloadForModel
{
    public const string NAME = 'resend_document';

    /** Pole vstupu karty. */
    public const array FIELDS = ['document_id', 'channel', 'preview'];

    /** Text karty: druh a číslo dokladu, odběratel a kanál. */
    private const string TEXT = 'Poslat zákazníkovi znovu %s %s (%s) %s?';

    /** Odběratel bez jména (vystavení jméno chce, jen pojistka). */
    private const string NAMELESS = 'zákazník bez jména';

    /** Důvod neprovedeného souhlasu podle kódu {@see PortalMessageOutcome}, konec věty „Schváleno, ale nešlo to: …“. */
    private const array NOT_SENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => 'zákazník řekl, ať mu nepíšeme, tak doklad znovu neodešel.',
        PortalMessageOutcome::NO_CONTACT => 'zákazník nemá kontakt, kudy mu doklad poslat, tak znovu neodešel.',
        RefuseOutbound::UNREACHABLE_CHANNEL => 'kanálem z karty mu ho teď doručit nejde, tak doklad znovu neodešel.',
    ];

    private const string NOT_SENT_OTHERWISE = 'poslat doklad znovu nešlo.';

    private const string CODE = 'invalid_payload';

    /** Doklad mezitím zmizel nebo ve firmě není. */
    private const string GONE = 'Doklad neexistuje.';

    /** Koncept: posílá se jen vystavený doklad. */
    public const string DRAFT = 'Doklad je koncept, znovu poslat jde jen vystavený doklad. Nejdřív ho musí vystavit.';

    public function __construct(private ProposalSubjects $subjects, private Channels $channels, private IssuedDocumentMessage $message) {}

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
        return 'opětovné poslání dokladu';
    }

    /** „Poslat zákazníkovi znovu fakturu 2026000001 (Jan Novák) e-mailem?“ z vystaveného dokladu a kanálu vstupu. */
    public function text(array $input): ?string
    {
        $document = self::issued($input['document_id'] ?? null);
        $channel = $input['channel'] ?? null;
        $module = is_string($channel) ? $this->channels->find($channel) : null;

        return $document === null || $module === null ? null : sprintf(self::TEXT, ...[...$this->named($document), $module->viaWords()]);
    }

    /** Náhled dokladu s částkami v korunách ({@see SpokenCardPreview::forModel()}). */
    public function payloadForModel(array $payload): array
    {
        return [...$payload, 'preview' => SpokenCardPreview::forModel($payload['preview'] ?? null)];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        $id = (string) PayloadFields::id($input, 'document_id', self::CODE);
        $channel = PayloadFields::text($input, 'channel', self::CODE);
        if ($this->channels->find($channel) === null) {
            throw new Rejection(self::CODE, 'Neznámý kanál odeslání.');
        }
        $document = Document::query()->find($id) ?? throw new Rejection(self::CODE, self::GONE);
        if ($document->state !== Document::ISSUED) {
            throw new Rejection('document_draft', self::DRAFT);
        }
        $customer = $this->subjects->get($subject->type)->customerId($subject->id);
        if ($customer !== null && strtolower($customer) !== strtolower(DocumentCustomer::of($document))) {
            throw new Rejection(self::CODE, 'Doklad nepatří zákazníkovi, u kterého karta vzniká.');
        }
        if (! is_array($input['preview']) || ! DocumentCardPreview::matches($input['preview'], $this->previewOf($document))) {
            throw new Rejection(self::CODE, 'Položky, součty a znění zprávy na kartě nesedí s dokladem.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    /**
     * Pošle doklad znovu pod klíčem karty. Zpráva běží v uloženém bodě ({@see IssuedDocumentMessage::resend()}); když
     * neodejde, vrátí odmítnutí s kódem a důvodem z výsledku zprávy (opakované provedení vrátí týž).
     *
     * Znění zprávy z karty (`preview.message`) se při souhlasu nesrovnává: ověřilo se při vzniku karty a tady se zpráva
     * vykreslí znovu z aktuální šablony, persony a časového pásma firmy. Změna některé z nich mezi kartou a souhlasem
     * pošle aktuální znění (rozhodnutý okraj, zakladatel 13. 12. 2026); částku a platnost hlídá neměnnost dokladu.
     */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $document = self::issuedIn($command->companyId, $command->input);
        $channel = $command->input['channel'] ?? null;
        if ($document === null || ! is_string($channel)) {
            return Result::rejected(new Rejection(self::CODE, self::GONE));
        }
        $key = IssuedMessageKey::resend($document, $command->proposalId);
        $outcome = $this->message->resend($actor, $document, $channel, $key, ($command->answer[self::ANSWER] ?? false) === true);

        return $outcome->code === null
            ? new Result(Outcome::Ok, null, ['document_id' => $document->id])
            : new Result(Outcome::Rejected, null, ['code' => $outcome->code], self::NOT_SENT[$outcome->code] ?? self::NOT_SENT_OTHERWISE);
    }

    /**
     * Kdy by zpráva s volbou „Ráno v …“ odešla: začátek okna zpráv šablony dokladu, jen v noci. Výpočet se bere
     * z kontejneru až tady: sahá na svátky, scoped službu, a příkaz drží registr celý běh workeru.
     */
    public function morning(array $input, Proposal $proposal): ?CarbonImmutable
    {
        $morning = app(MorningSend::class);
        $document = $morning->night($proposal->company_id) ? self::issuedIn($proposal->company_id, $input) : null;

        return $document === null ? null : $morning->forCompany($proposal->company_id, $this->message->window($document));
    }

    public function ensureMorningPossible(array $input, Proposal $proposal): void
    {
        $document = self::issuedIn($proposal->company_id, $input);
        if ($document !== null) {
            app(MorningSend::class)->ensureOpen($proposal->company_id, $this->message->window($document));
        }
    }

    /** Zpráva nese klíč karty ({@see IssuedMessageKey::resend()}), čeká-li ještě na ráno. */
    public function waitingUntil(array $input, Proposal $proposal): ?CarbonImmutable
    {
        $document = self::issuedIn($proposal->company_id, $input);

        return $document === null ? null : $this->message->heldUntil($proposal->company_id, IssuedMessageKey::resend($document, $proposal->id));
    }

    /**
     * Položky, součty a znění zprávy vystaveného dokladu pro kartu, ať je vidět, co odejde (#1532, #2011); doklad se nemění, takže karta
     * nemá verzi.
     *
     * @return array<string, mixed>
     */
    public function previewOf(Document $document): array
    {
        return [...DocumentCardPreview::of(DocumentLines::of($document), $document->totals ?? [], $this->recipientName($document)), 'message' => $this->message->wording($document)];
    }

    /**
     * Druh dokladu ve 4. pádě („fakturu“, „dobropis“) z jeho typu, číslo a odběratel.
     *
     * @return list<string>
     */
    private function named(Document $document): array
    {
        $buyer = $document->buyer_snapshot['name'] ?? null;

        return [$this->message->typeOf($document)->sentReference(), IssuedPayment::of($document)->documentNumber, is_string($buyer) ? $buyer : self::NAMELESS];
    }

    /** Odběratel dokladu tak, jak ho říká text karty. */
    private function recipientName(Document $document): string
    {
        return $this->named($document)[2];
    }

    /** Vystavený doklad firmy z kontextu, nebo `null` (neplatné ID, koncept, cizí firma). */
    private static function issued(mixed $id): ?Document
    {
        $document = is_string($id) && Str::isUuid($id) ? Document::query()->find($id) : null;

        return $document?->state === Document::ISSUED ? $document : null;
    }

    /**
     * Vystavený doklad ze vstupu `$input` ve firmě `$companyId`, nebo `null`.
     *
     * @param  array<string, mixed>  $input
     */
    private static function issuedIn(string $companyId, array $input): ?Document
    {
        return CompanyContext::run($companyId, fn (): ?Document => self::issued($input['document_id'] ?? null));
    }
}
