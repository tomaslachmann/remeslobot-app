<?php

namespace App\Domain\Documents\Seal;

use App\Domain\Documents\Drafts\DraftLine;
use App\Support\Database\TransactionLock;
use App\Support\Json\CanonicalJson;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Pečeť dokladu (CONTEXT: Pečeť; ADR 0039): SHA-256 kanonického JSON (JCS) vystaveného dokladu s jeho položkami,
 * pořadím v řetězu firmy a pečetí předchozího dokladu. Změněný doklad má jiný otisk a chybějící doklad přeruší
 * řetěz; ověřuje to {@see SealChain}.
 *
 * Do otisku jde obsah dokladu: číslo, typ, rok řady, okamžik a den vystavení, den plnění, splatnost, způsob platby,
 * základ ceny, opravovaný doklad a důvod opravy, dodavatel, odběratel, součty a položky (u dobropisu i s opravovanou položkou faktury). Přiřazení k zakázce v něm není (ADR 0003: neměnnost se týká
 * obsahu dokladu, ne jeho přiřazení k zakázce).
 *
 * Položky se do otisku čtou z databáze při vystavení i při ověření, takže mají pokaždé stejný tvar. Zdroj
 * přeúčtované položky (náklad a položka účtenky, #1464) jde do otisku jen nenulový, aby se dříve vystaveným dokladům
 * kanonický tvar nezměnil.
 */
final class Seal
{
    /** Rozsah zámku řetězu: vystavení jedné firmy jdou za sebou ({@see TransactionLock}). */
    public const string LOCK = 'document_seal';

    /**
     * @param  array{id: string, doc_type: string, year: int, number: int, issued_at: DateTimeInterface, taxable_date: string, issue_date: string, due_date: string, payment_method: string, price_basis: string, correction_reason: string|null, original_document_id: string|null, supplier_snapshot: array<string, mixed>, buyer_snapshot: array<string, mixed>, totals: array<string, mixed>, seal_no: int}  $document
     * @param  string|null  $previous  pečeť předchozího dokladu firmy; `null` u prvního
     */
    public static function hash(array $document, ?string $previous): string
    {
        return hash('sha256', CanonicalJson::encode([
            'document' => [
                ...$document,
                'id' => strtolower($document['id']),
                'original_document_id' => $document['original_document_id'] === null ? null : strtolower($document['original_document_id']),
                'issued_at' => CarbonImmutable::instance($document['issued_at'])->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
            'lines' => self::lines($document['id']),
            'prev_seal_hash' => $previous,
        ]));
    }

    /**
     * Pořadí a pečeť posledního dokladu v řetězu firmy z kontextu; `[0, null]`, když žádný není.
     *
     * @return array{int, string|null}
     */
    public static function last(): array
    {
        $last = DB::table('documents')->whereNotNull('seal_no')->orderByDesc('seal_no')->first(['seal_no', 'seal_hash']);

        return $last instanceof stdClass && is_numeric($last->seal_no) && is_string($last->seal_hash) ? [(int) $last->seal_no, $last->seal_hash] : [0, null];
    }

    /**
     * Položky dokladu v pořadí, jak je drží databáze.
     *
     * @return list<array<string, int|string|null>>
     */
    private static function lines(string $documentId): array
    {
        $lines = [];

        foreach (DB::table('document_lines')->where('document_id', $documentId)->orderBy('position')->get() as $line) {
            $lines[] = [
                'position' => self::int($line->position),
                'name' => self::text($line->name),
                'quantity' => self::text($line->quantity),
                'unit' => self::text($line->unit),
                'unit_price' => self::int($line->unit_price),
                'currency' => self::text($line->currency),
                'vat_code' => $line->vat_code === null ? null : self::text($line->vat_code),
                'vat_mode' => self::text($line->vat_mode),
                'vat_rate_bp' => self::int($line->vat_rate_bp),
                'origin' => self::text($line->origin),
                'price_list_item_id' => $line->price_list_item_id === null ? null : strtolower(self::text($line->price_list_item_id)),
                'corrected_line_id' => $line->corrected_line_id === null ? null : strtolower(self::text($line->corrected_line_id)),
                ...self::source($line),
            ];
        }

        return $lines;
    }

    /**
     * Nenulový zdroj položky (#1464); položka bez zdroje nemá v otisku nic, jako před ním.
     *
     * @return array<string, string>
     */
    private static function source(stdClass $line): array
    {
        $source = [];
        foreach (DraftLine::SOURCE_COLUMNS as $column) {
            if ($line->{$column} !== null) {
                $source[$column] = strtolower(self::text($line->{$column}));
            }
        }

        return $source;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
