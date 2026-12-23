<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Events\PersonBillingDetailsChanged;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;

/**
 * Zapíše fakturační údaje člověka pro doklady (#48, rozhodnutí zakladatele 23. 11. 2026): fakturační název, adresu, IČO a DIČ.
 * Údaje celé nahradí, takže chybějící údaj smaže i dřívější hodnotu (jako u údajů firmy); stejné údaje
 * znovu nic nezapíšou. Proto nese verzi člověka, kterou volající viděl: zastaralý návrh Báry novější zápis
 * nepřepíše, skončí konfliktem. Odmítnutí: `invalid_ico`, `invalid_vat_id`, `invalid_country`, `person_merged`.
 *
 * Zapisuje je řemeslník, Bára jen s potvrzením, dokud jí řemeslník oblast nepovolí ({@see ConfirmUntilGranted}).
 * Zákazník je nemění v portálu ani v rozhovoru ({@see CustomerNever}). Otevřená hrana: jestli je smí
 * opravit zákazník sám, zatím nikdo nerozhodl.
 *
 * Změnu IČO (i nic → IČO) pustí jen s podpisem zařízení, který `Actions::run` ověřil ({@see SetSignedPersonBillingDetails},
 * #1572), jinak odmítne `signature_required`. Platí pro kartu, parťáka mimo kartu i systém firmy. Výjimkou je jen
 * příprava testovacích dat ({@see self::withoutSignature()}).
 *
 * Bára ji navrhuje nástrojem `propose_billing_details` (#48 krok 4b) kartou s příkazem `set_person_billing_details`.
 * Vstup příkazu (`action_invocations.input`) nese název, adresu, IČO a DIČ, proto akce nese {@see PersonalInput} a výmaz člověka je
 * rediguje (`PeopleErasureStep`, #1570).
 */
final readonly class SetPersonBillingDetails implements ConcernsCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, PersonalInput, WithoutArea
{
    /**
     * `$unsigned` nastavuje jen {@see self::withoutSignature()}: výjimka ze stráže podpisu je vidět na místě, kde vzniká,
     * ne podle tvaru aktéra (jako `ConfirmCompanyDetails`, review #1803 L1). Je ve vstupu, takže ji zapíše i log volání.
     */
    public function __construct(
        public string $personId,
        public ?string $name,
        public ?BusinessAddress $address,
        public ?string $ico,
        public ?string $dic,
        public int $expectedVersion,
        public bool $unsigned = false,
    ) {}

    public static function personalInput(): array
    {
        return ['name', 'address', 'ico', 'dic'];
    }

    /** Zápis bez podpisu pro přípravu testovacích dat; aplikace ho nevolá. */
    public static function withoutSignature(string $personId, ?string $name, ?BusinessAddress $address, ?string $ico, ?string $dic, int $expectedVersion): self
    {
        return new self($personId, $name, $address, $ico, $dic, $expectedVersion, true);
    }

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::lock($this->personId);
        AggregateVersion::expect($person, $this->expectedVersion);
        $details = BillingDetails::told($this->name, $this->address, $this->ico, $this->dic);
        $this->requireSignatureForIco($context, $details, $person);
        $changed = $details->changedFields(BillingDetails::of($person));

        if ($changed !== []) {
            $details->applyTo($person);
            AggregateVersion::advance($person, $this->expectedVersion);
            $person->save();
            foreach ($changed as $field) {
                $context->record(PersonBillingDetailsChanged::class, $person->id, ['field' => $field]);
            }
        }

        // Výsledek jmenuje jen pole: hodnoty jsou osobní údaje a výsledek akce se ukládá (ADR 0040).
        return ['person_id' => $person->id, 'changed' => $changed, 'version' => $person->version];
    }

    /**
     * Ověřený podpis je v kontextu jen u akce s `RequiresSignature`, takže stráž nejde obejít vstupem.
     *
     * @throws Rejection `signature_required`
     */
    private function requireSignatureForIco(ActionContext $context, BillingDetails $details, Person $person): void
    {
        if ($details->changesIcoOf($person) && $context->signature === null && ! $this->unsigned) {
            throw new Rejection('signature_required', 'Změnu IČO zákazníka musíš potvrdit Face ID nebo kódem telefonu.');
        }
    }
}
