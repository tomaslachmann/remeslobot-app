<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Documents;

use App\Domain\Documents\Billing\ActiveAllocations;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Platby k dokladům složky (#1517): kolik z platby patří k dokladu (alokace), kdy se platilo a odkud to Bára ví. Ruční
 * platbu řekl řemeslník (`source: manual`, „řekl jsi“), proto nese kdo (`told_by`, účet) a kdy (`told_at`). Jen platné
 * platby ({@see ActiveAllocations}); stornovaná platba zaplaceno není a ve složce chybí.
 */
final readonly class DocumentPayments
{
    /**
     * Platby dokladů `$documentIds` od nejstarší, nejvýš `$limit` posledních na doklad.
     *
     * @param  list<string>  $documentIds
     * @return array<string, list<array<string, mixed>>> ID dokladu => platby; doklad bez platby chybí
     */
    public function of(array $documentIds, Timezone $timezone, int $limit): array
    {
        if ($documentIds === []) {
            return [];
        }
        $rows = ActiveAllocations::query()->whereIn('a.document_id', $documentIds)
            ->orderBy('p.paid_on')->orderBy('p.created_at')->orderBy('p.id')
            ->get(['a.document_id', 'a.amount', 'p.paid_on', 'p.source', 'p.told_by', 'p.told_at']);
        $payments = [];
        foreach ($rows as $row) {
            if (! is_string($row->document_id) || ! is_numeric($row->amount) || ! is_string($row->paid_on) || ! is_string($row->source)) {
                throw new LogicException('Platba dokladu nemá doklad, částku, den nebo zdroj.');
            }
            $payments[$row->document_id][] = [
                'amount_hellers' => (int) $row->amount,
                'paid_on' => $row->paid_on,
                'source' => $row->source,
                'told_by' => is_string($row->told_by) ? $row->told_by : null,
                'told_at' => is_string($row->told_at) ? IsoTimeRange::instantIn(CarbonImmutable::parse($row->told_at), $timezone) : null,
            ];
        }

        return array_map(fn (array $list) => array_slice($list, -$limit), $payments);
    }
}
