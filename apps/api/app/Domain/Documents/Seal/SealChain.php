<?php

namespace App\Domain\Documents\Seal;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Ověření řetězu pečetí firmy z kontextu (ADR 0039): projde vystavené doklady v pořadí řetězu, každému znovu
 * spočítá otisk ({@see Seal}) a porovná ho s uloženým i s odkazem následujícího dokladu. Jen čte.
 *
 * Pozná doklad změněný mimo aplikaci (`changed`), doklad chybějící uprostřed řetězu (`missing`: díra v pořadí
 * nebo odkaz na jinou pečeť) i chybějící konec řetězu: vystavených dokladů je tolik, kolik čísel vydaly číselné
 * řady firmy.
 */
final class SealChain
{
    public const string CHANGED = 'changed';

    public const string MISSING = 'missing';

    /**
     * První místo, kde řetěz nesedí; `null`, když sedí celý. Další doklady za prvním zlomem už nic neříkají.
     *
     * @return array{reason: string, seal_no: int, document_id: string|null}|null
     */
    public static function firstBreak(): ?array
    {
        $expectedNo = 1;
        $previous = null;
        $documents = DB::table('documents')
            ->join('number_series', fn (JoinClause $join) => $join->on('number_series.id', '=', 'documents.series_id')->on('number_series.company_id', '=', 'documents.company_id'))
            ->whereNotNull('documents.seal_no')
            ->orderBy('documents.seal_no')
            ->select(['documents.*', 'number_series.year'])
            ->lazy();

        foreach ($documents as $document) {
            $id = is_string($document->id) ? $document->id : '';
            $sealNo = is_numeric($document->seal_no) ? (int) $document->seal_no : 0;

            if ($sealNo !== $expectedNo || $document->prev_seal_hash !== $previous) {
                return ['reason' => self::MISSING, 'seal_no' => $expectedNo, 'document_id' => null];
            }
            if (! is_string($document->seal_hash) || ! hash_equals($document->seal_hash, self::recomputed($document, $id, $sealNo, $previous))) {
                return ['reason' => self::CHANGED, 'seal_no' => $sealNo, 'document_id' => $id];
            }
            $previous = $document->seal_hash;
            $expectedNo++;
        }
        $taken = (int) DB::table('number_series')->sum(DB::raw('next_no - 1'));

        return $taken === $expectedNo - 1 ? null : ['reason' => self::MISSING, 'seal_no' => $expectedNo, 'document_id' => null];
    }

    private static function recomputed(stdClass $document, string $id, int $sealNo, ?string $previous): string
    {
        return Seal::hash([
            'id' => $id,
            'doc_type' => self::text($document->doc_type),
            'year' => is_numeric($document->year) ? (int) $document->year : 0,
            'number' => is_numeric($document->number) ? (int) $document->number : 0,
            'issued_at' => CarbonImmutable::parse(self::text($document->issued_at)),
            'taxable_date' => self::text($document->taxable_date),
            'issue_date' => self::text($document->issue_date),
            'due_date' => self::text($document->due_date),
            'payment_method' => self::text($document->payment_method),
            'price_basis' => self::text($document->price_basis),
            'correction_reason' => is_string($document->correction_reason) ? $document->correction_reason : null,
            'original_document_id' => is_string($document->original_document_id) ? $document->original_document_id : null,
            'supplier_snapshot' => self::object($document->supplier_snapshot),
            'buyer_snapshot' => self::object($document->buyer_snapshot),
            'totals' => self::object($document->totals),
            'seal_no' => $sealNo,
        ], $previous);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<string, mixed> */
    private static function object(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }
}
