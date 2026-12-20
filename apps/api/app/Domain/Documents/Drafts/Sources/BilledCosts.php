<?php

namespace App\Domain\Documents\Drafts\Sources;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use Illuminate\Support\Facades\DB;

/**
 * Jedno pravidlo „náklad je přeúčtovaný“ (#1464, review #2154 S3): náklad je zdrojem položky dokladu, konceptu
 * i vystaveného (i opraveného dobropisem; dobropis zdroj neuvolní). Čte ho úprava konceptu ({@see DraftLineSources}),
 * zrušení nákladu (`CancelCost`) i jeho přeřazení k jiné zakázce (`CorrectCost`); všichni drží zámek řádku nákladu,
 * takže souběžný zápis zdroje mezi kontrolou a změnou neprojde.
 */
final class BilledCosts
{
    /** Kód odmítnutí změny přeúčtovaného nákladu (zrušení, přeřazení). */
    public const string REJECTION = 'cost_billed';

    /**
     * První doklad (podle ID), na jehož položce je některý z nákladů `$costIds`, mimo doklad `$except`; `null`, když
     * přeúčtovaný není žádný.
     *
     * @param  list<string>  $costIds
     * @return array{cost_id: string, document_id: string, issued: bool}|null
     */
    public static function first(array $costIds, ?string $except = null): ?array
    {
        $billed = DB::table('document_lines')->join('documents', 'documents.id', '=', 'document_lines.document_id')
            ->whereIn('document_lines.source_cost_id', $costIds)
            ->when($except !== null, fn ($query) => $query->where('document_lines.document_id', '<>', $except))
            ->orderBy('documents.id')->first(['document_lines.source_cost_id', 'documents.id', 'documents.state']);
        if ($billed === null) {
            return null;
        }

        return [
            'cost_id' => is_string($billed->source_cost_id) ? strtolower($billed->source_cost_id) : '',
            'document_id' => is_string($billed->id) ? $billed->id : '',
            'issued' => $billed->state !== Document::DRAFT,
        ];
    }

    /**
     * Odmítne změnu přeúčtovaného nákladu `$costId` větou `$onIssued` (je na vystaveném dokladu), nebo `$inDraft`
     * (je v konceptu).
     *
     * @throws Rejection {@see self::REJECTION} s dokladem (`document_id`) a tím, jestli je vystavený (`issued`)
     */
    public static function refuse(string $costId, string $onIssued, string $inDraft): void
    {
        $billed = self::first([$costId]);
        if ($billed !== null) {
            throw new Rejection(self::REJECTION, $billed['issued'] ? $onIssued : $inDraft, ['document_id' => $billed['document_id'], 'issued' => $billed['issued']]);
        }
    }
}
