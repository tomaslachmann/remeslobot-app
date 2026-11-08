import type { SegmentOption } from '@/ui/controls/segment/Segment';
import type { Room } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';

/** Volba „Všechno“ ve filtru: historie napříč zakázkami. */
export const ALL = 'all';

/** Volby filtru místnosti (17a): „Všechno“ a zakázky člověka od nejnovější, jak je dá API. */
export function jobOptions(room: Room): readonly SegmentOption<string>[] {
  return [{ value: ALL, label: roomTexts.all }, ...room.jobs.map((job) => ({ value: job.id, label: job.title }))];
}

/** Zakázka z volby filtru; „Všechno“ je `null`. */
export const jobOfOption = (value: string): string | null => (value === ALL ? null : value);

/** Volba filtru pro zakázku; `null` je „Všechno“. */
export const optionOfJob = (jobId: string | null): string => jobId ?? ALL;
