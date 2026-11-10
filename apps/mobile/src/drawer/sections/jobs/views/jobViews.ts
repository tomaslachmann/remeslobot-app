import type { SegmentOption } from '@/ui/controls/segment/Segment';
import { drawerTexts } from '../../../drawerTexts';
import { useRecords, type RecordsState } from '../../../records/useRecords';

/** Druh záznamu zakázek a hodnoty jeho filtru `state` z kontraktu (#912); jsou to i pohledy přihrádky a volby přepínače. */
const KIND = 'jobs';
export const JOBS_OPEN = 'open';
export const JOBS_CLOSED = 'closed';

export type JobsView = typeof JOBS_OPEN | typeof JOBS_CLOSED;

const texts = drawerTexts.jobs;

/** Výpis zakázek jednoho pohledu firmy `companyId`. Hotové jsou i ztracené a zrušené, dělí je server filtrem `state`. */
export const useJobRecords = (companyId: string, view: JobsView): RecordsState => useRecords(companyId, KIND, { 'filters[state]': view });

/**
 * Volby přepínače s počtem zakázek v pohledu („Rozdělané · 3 / Hotové · 41“, návrh 11c). Pohled,
 * jehož počet aplikace nezná (`null`), má jen název.
 */
export const jobViewOptions = (open: number | null, closed: number | null): readonly SegmentOption<JobsView>[] => [
  { value: JOBS_OPEN, label: texts.counted(texts.open, open) },
  { value: JOBS_CLOSED, label: texts.counted(texts.closed, closed) },
];

/**
 * Volby přepínače přihrádky Zakázky firmy `companyId`. Počet nese každá odpověď výpisu
 * (`RecordPage.count`), proto se při otevření čtou oba pohledy: ten, který je vidět, čte ze stejné
 * cache i obsah, a druhý je po přepnutí hned. Pohled, který se nenačetl, zůstane bez počtu.
 */
export function useJobViewOptions(companyId: string): readonly SegmentOption<JobsView>[] {
  return jobViewOptions(useJobRecords(companyId, JOBS_OPEN).count, useJobRecords(companyId, JOBS_CLOSED).count);
}
