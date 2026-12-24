<?php

namespace App\Domain\Drawer\Records\Documents;

use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Drawer\Records\Jobs\JobFilter;
use App\Domain\Drawer\Records\KeptFromAssistant;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zúžení dokladů (faktury, dobropisy, doklady plateb) podle zákazníka a zakázky z filtrů dotazu a podle textu: jména
 * zákazníka, odběratele ze snímku a čísla dokladu (#850). Zákazník dokladu je zákazník jeho zakázky ({@see JobFilter}),
 * nebo člověk, na kterého doklad zní bez zakázky ({@see CustomerDocuments}, #1879).
 */
final class DocumentFilter
{
    /** Největší pořadí dokladu: sloupec `documents.number` je `integer`. Větší číslo (telefon, účet) doklad být nemůže. */
    private const int MAX_NUMBER = 2147483647;

    /**
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function apply(Builder $documents, RecordQuery $query): Builder
    {
        $person = $query->personId();
        if ($person !== null) {
            CustomerDocuments::of($documents, $person);
        }

        return JobFilter::ofJob($documents, $query);
    }

    /**
     * Doklady, kterým odpovídá text: jméno nebo krátké jméno zákazníka, jméno odběratele ze snímku vystavení (zákazník
     * se mohl mezitím přejmenovat, faktura zní na fakturační jméno) nebo celé číslo dokladu, jak je vytištěné.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function matching(Builder $documents, TextQuery $text): Builder
    {
        $buyers = Document::query()->fromSub(Document::query()->select(['id', 'company_id', 'buyer_snapshot->name as buyer_name']), 'documents');

        return $documents->where(fn (Builder $owned) => JobFilter::ofCustomerMatching($owned, $text)
            ->orWhereIn('person_id', $text->apply(Person::query(), PersonSearch::COLUMNS)->select('id'))
            ->orWhereIn('id', $text->apply($buyers, ['buyer_name'])->select('id'))
            ->orWhereIn('id', self::numbered($text)));
    }

    /**
     * Doklady, které se nabídnou Báře ({@see KeptFromAssistant}): bez dokladů vymazaných, s textem `$named` i ten
     * doklad vymazaného, jehož celé číslo text je.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function offered(Builder $documents, ?TextQuery $named): Builder
    {
        $numbered = $named === null ? [] : self::numbered($named);

        return $documents->where(fn (Builder $offered) => ErasedCustomerDocuments::without($offered)->orWhereIn('id', $numbered));
    }

    /**
     * Vystavené doklady, jejichž vytištěné číslo je přesně text ({@see IssuedPayment::numberOf()}). Číslo je strukturovaný
     * identifikátor, ne jazyk; jeho tvar zná jen typ dokladu, proto se načtou jen doklady, jejichž pořadí je číselná
     * koncovka textu, a celé číslo porovná typ. Koncovka nad rozsah sloupce pořadím být nemůže a delší koncovka je
     * vždy aspoň tak velká, proto tam hledání končí (číslo nad `integer` by shodilo celý dotaz, review #2092 B1).
     *
     * @return list<string>
     */
    private static function numbered(TextQuery $text): array
    {
        $suffixes = [];
        for ($length = 1; $length <= strlen($text->text); $length++) {
            $suffix = substr($text->text, -$length);
            if (! ctype_digit($suffix) || (int) $suffix > self::MAX_NUMBER) {
                break;
            }
            $suffixes[] = (int) $suffix;
        }
        if ($suffixes === []) {
            return [];
        }
        $candidates = Document::query()->where('state', Document::ISSUED)->whereIn('number', array_values(array_unique($suffixes)))->get();

        return array_values(array_map(fn (Document $document): string => $document->id, $candidates->filter(fn (Document $document) => IssuedPayment::numberOf($document) === $text->text)->all()));
    }
}
