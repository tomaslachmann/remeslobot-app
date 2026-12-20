import type { SegmentOption } from '@/ui/controls/segment/Segment';
import { drawerTexts } from '../../drawerTexts';
import type { RecordFilters } from '../recordSource';
import { useRecords, type RecordsState } from '../useRecords';

/**
 * Jeden pohled přihrádky: hodnota volby přepínače, její název a filtry výpisu z kontraktu. Pohled, který čte jiný druh
 * záznamu než ostatní (Doklady: „Vše“ je `documents`, „Faktury“ `invoices`), nese vlastní `kind`.
 */
export type RecordView<V extends string> = { readonly value: V; readonly label: string; readonly filters: RecordFilters; readonly kind?: string };

/** Pohledy přihrádky nad jedním druhem záznamů, mezi kterými přepíná její jediný přepínač (vize 5.7). */
export type RecordViews<V extends string> = {
  /** Výpis jednoho pohledu firmy `companyId`. */
  readonly useRecords: (companyId: string, view: V) => RecordsState;
  /** Volby přepínače s počtem záznamů v každém pohledu; pohled, jehož počet aplikace nezná (`null`), má jen název. */
  readonly options: (counts: Readonly<Record<V, number | null>>) => readonly SegmentOption<V>[];
  /**
   * Volby přepínače firmy `companyId`. Počet nese každá odpověď výpisu (`RecordPage.count`), proto
   * se při otevření čtou oba pohledy: ten, který je vidět, čte ze stejné cache i obsah, a druhý je
   * po přepnutí hned. Pohled, který se nenačetl, zůstane bez počtu.
   */
  readonly useOptions: (companyId: string) => readonly SegmentOption<V>[];
};

/**
 * Pohledy přihrádky (`views`, první je výchozí) nad druhem záznamů `kind`, nebo nad druhem svého `kind`; dělí je i řadí
 * server filtry pohledu. Pohledů je pevný počet, proto se jejich výpisy v `useOptions` čtou vždy ve stejném pořadí.
 */
export function recordViews<V extends string>(kind: string, views: readonly [RecordView<V>, ...RecordView<V>[]]): RecordViews<V> {
  const [first] = views;
  const viewOf = (value: V): RecordView<V> => views.find((view) => view.value === value) ?? first;
  const useViewRecords = (companyId: string, value: V): RecordsState => {
    const view = viewOf(value);

    return useRecords(companyId, view.kind ?? kind, view.filters);
  };
  const optionsOf = (countOf: (view: V) => number | null): readonly SegmentOption<V>[] => views.map(({ value, label }) => ({ value, label: drawerTexts.counted(label, countOf(value)) }));

  return {
    useRecords: useViewRecords,
    options: (counts) => optionsOf((view) => counts[view]),
    useOptions: (companyId) => {
      const counts = new Map(views.map(({ value }) => [value, useViewRecords(companyId, value).count]));

      return optionsOf((view) => counts.get(view) ?? null);
    },
  };
}
