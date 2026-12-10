<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentOwner;
use App\Domain\Documents\Events\PaymentReversed;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Storno platby (CONTEXT: Platba; #52 část C): platba se nemaže, označí se kdo a kdy ji stornoval, a doklad se vrátí
 * do stavu k úhradě (zakladatel 23. 11. 2026). Alokace zůstanou jako stopa, `DocumentBilling` je nepočítá. Storno je
 * samostatná akce, vždy potvrzená kartou ({@see AlwaysConfirm}): i s povolením oblasti peníze ji Bára jen navrhne
 * a zákazník ji neprovede nikdy. Jako zápis platby jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“).
 *
 * Ruční platba má jednu alokaci, takže jeden doklad a jednoho zákazníka. Platby z banky zatím nejsou a ticket
 * na ně ještě není; až platba půjde rozdělit na doklady víc zakázek, storno musí vrátit všechny doklady a rozsah
 * povolení počítat s víc zákazníky.
 */
final readonly class ReversePayment implements Action, AlwaysConfirm, ConcernsCustomer
{
    public function __construct(public string $paymentId) {}

    /** @throws ModelNotFoundException platba ve firmě není */
    public function customerId(): string
    {
        return DocumentCustomer::of(self::document($this->paymentId));
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if (! CompanyRoles::ownerActs($context->actor)) {
            throw new Rejection('money_owner_only', 'Platby stornuje jen vlastník firmy.');
        }
        // Pořadí zámků jako trigger alokací: doklad, pak platba.
        $document = LockedAggregate::find(Document::class, self::document($this->paymentId)->id);
        $reversedAt = DB::table('payments')->where('id', $this->paymentId)->lock('for no key update')->value('reversed_at');
        if ($reversedAt !== null) {
            throw new Rejection('payment_already_reversed', 'Platba už je stornovaná.');
        }
        $now = now();
        DB::table('payments')->where('id', $this->paymentId)->update(['reversed_at' => $now, 'reversed_by' => $context->actor->id, 'updated_at' => $now]);
        $context->record(PaymentReversed::class, $this->paymentId, [...DocumentOwner::of($document), 'document_id' => $document->id]);

        return [
            'payment_id' => $this->paymentId,
            'document_id' => $document->id,
            'outstanding' => DocumentBilling::outstanding($document),
            'billing_state' => DocumentBilling::state($document, Company::current()->today())->value,
        ];
    }

    /**
     * Doklad, ke kterému platba patří (její alokace).
     *
     * @throws ModelNotFoundException
     */
    public static function document(string $paymentId): Document
    {
        $documentId = ! Str::isUuid($paymentId) ? null : DB::table('payment_allocations')->where('payment_id', $paymentId)->orderBy('document_id')->value('document_id');

        return is_string($documentId) ? Document::query()->findOrFail($documentId) : throw new ModelNotFoundException('Platba ve firmě není.');
    }
}
