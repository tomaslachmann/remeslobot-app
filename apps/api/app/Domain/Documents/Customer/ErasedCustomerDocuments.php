<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Documents\Document;
use App\Domain\People\Person;

/**
 * Doklad vymazaného (#297, ADR 0040): doklad, jehož zákazník ({@see DocumentCustomer}) má vymazané osobní údaje
 * (`erased_at`). Jediná definice toho pojmu; rozhoduje fakt z dat, ne snímek ani text. Doklad sám se výmazem nemění,
 * jméno odběratele nese dál jen on, takže ho nic dalšího (karta, věta Báry) z jeho snímku neopisuje.
 */
final class ErasedCustomerDocuments
{
    /** Je `$document` doklad vymazaného? Čte ve firmě z kontextu volajícího. */
    public static function includes(Document $document): bool
    {
        return Person::query()->whereKey(DocumentCustomer::of($document))->whereNotNull('erased_at')->exists();
    }
}
