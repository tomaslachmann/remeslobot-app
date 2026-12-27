<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AskedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\HeldOffer;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Reminder\DocumentReminders;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderClaim;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Rechecks\InvoiceStillOpen\InvoiceStillOpenRecheck;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ReturnedInvoiceQuestions;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * První připomínka platby faktury z myšlení (#53, story #1516 UC-1 krok 4b; {@see InvoiceReminderTemplate}). Kdy ji
 * poslat, rozhoduje Bára nad složkou: otevřené doklady i odeslané připomínky jí dá složka (#1517), otázku „zaplatil?“
 * položí sama (`ask_for_decision`); kód dny nepočítá. Tvrzení `invoice` je ID dokladu ze složky: musí to být vystavená
 * faktura zákazníka subjektu tahu, na které ke dni firmy ještě něco zbývá ({@see RemindableInvoice}); číslo, zbývá,
 * splatnost a VS doplní kód z dokladu. Při schválení karty se ověří znovu a zpráva ve frontě se před odesláním
 * přeověří (`InvoiceStillOpenRecheck`), takže zaplacené se nepřipomene. Je to jen první připomínka: k faktuře, ke které
 * už jedna odešla nebo čeká ve frontě na odeslání ({@see DocumentReminders}), ji nabídka odmítne a odkáže na další
 * (`InvoiceNextReminderOffer`).
 * Dokud řemeslník neodpoví na otázku, jestli zákazník zaplatil, připomínka počká ({@see CustomerPaymentQuestions}, #1522);
 * totéž hlídá před odesláním `PaymentQuestionRecheck`. Stejně počká na otázku po stornu platby, jestli poslat zastavenou
 * zprávu o téže faktuře ({@see ReturnedInvoiceQuestions}, #2479).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class InvoiceReminderOffer implements AskedOffer, HeldOffer
{
    /** TODO(#746): text pro model bez evalu. */
    public const string NOT_OPEN = 'Doklad %s není vystavená faktura tohoto zákazníka, na které ještě něco zbývá zaplatit; nic neodešlo.';

    /** TODO(#746): text pro model bez evalu. */
    public const string ALREADY_SENT = 'K faktuře %s už připomínka odešla nebo čeká na odeslání, první podruhé nejde; nic neodešlo. Další, až ta předchozí odejde, připravíš šablonou invoice_next_reminder.';

    /** Pro model i jako důvod, proč schválená připomínka neodešla. TODO(#746): text pro model bez evalu. */
    public const string PAYMENT_QUESTION_WAITS = 'Zákazník se ozval k platbě a u řemeslníka čeká otázka, jestli zaplatil. Dokud na ni neodpoví, připomínka platby nepůjde; nic neodešlo.';

    public function __construct(private CustomerPaymentQuestions $questions, private ReturnedInvoiceQuestions $returned) {}

    public function name(): string
    {
        return InvoiceReminderTemplate::NAME;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function description(): string
    {
        return 'první připomínka nezaplacené faktury zákazníkovi, až ti řemeslník na otázku, jestli zákazník zaplatil, odpoví, že nezaplatil a máš mu to připomenout (tvrzení invoice: document_id faktury k úhradě ze složky)';
    }

    public function claimKinds(): array
    {
        return ['invoice'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $claim = $this->open($ids, $focus);
        if (is_string($claim)) {
            return $claim;
        }
        $id = $ids['invoice'] ?? '';

        return $this->reminded($id, DocumentReminders::leftOrWaiting()) ? sprintf(self::ALREADY_SENT, $id) : [$claim];
    }

    /**
     * Tvrzení připomínky faktury `$ids['invoice']` zákazníka z ohniska, nebo proč ji připomenout nejde (text pro model).
     * V myšlení nad zakázkou jen faktura té zakázky (nebo bez zakázky), stejně jako termín a nabídka: zpráva pak mluví o téže
     * zakázce, podle které o ní rozhodly dohody (#137). Sdílí ho nabídka další připomínky.
     *
     * @param  array<string, string>  $ids
     * @param  Focus  $focus
     */
    public function open(array $ids, array $focus): InvoiceReminderClaim|string
    {
        $id = $ids['invoice'] ?? '';
        $document = $focus['person_id'] === null ? null : RemindableInvoice::find($id, $focus['person_id']);
        if ($focus['job_id'] !== null && ! in_array($document?->job_id, [null, $focus['job_id']], true)) {
            $document = null;
        }

        return ($document === null ? null : RemindableInvoice::claim($document, Company::current()->timezone->localDate(now()))) ?? sprintf(self::NOT_OPEN, $id);
    }

    /**
     * Má faktura `$documentId` připomínku v některém ze stavů `$statuses`?
     *
     * @param  list<OutboundStatus>  $statuses
     */
    public function reminded(string $documentId, array $statuses): bool
    {
        return app(DocumentReminders::class)->of([$documentId], 1, $statuses) !== [];
    }

    public function held(array $focus): ?string
    {
        return $focus['room_id'] !== null && $this->questions->waitIn($focus['room_id']) ? self::PAYMENT_QUESTION_WAITS : null;
    }

    public function waitingQuestion(array $ids): ?Proposal
    {
        return $this->returned->waitingOn($ids['invoice'] ?? '');
    }

    /** Připomínka faktury, první i další. */
    public function sentAbout(RoomMessage $message): ?string
    {
        return ReminderMessageKey::documentId((string) $message->idempotency_key);
    }

    public function supersededSince(array $ids, CarbonInterface $since): ?string
    {
        return app(DocumentReminders::class)->since($ids['invoice'] ?? '', $since) ? InvoiceStillOpenRecheck::FOLLOWED : null;
    }

    public function jobId(array $ids): ?string
    {
        return Str::isUuid($ids['invoice'] ?? '') ? Document::query()->find($ids['invoice'])?->job_id : null;
    }

    public function messageKey(array $ids, string $key): string
    {
        return ReminderMessageKey::of($key, $ids['invoice'] ?? '');
    }
}
