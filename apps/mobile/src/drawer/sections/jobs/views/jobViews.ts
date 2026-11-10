import { drawerTexts } from '../../../drawerTexts';
import { recordViews } from '../../../records/views/recordViews';

/** Hodnoty filtru `state` zakázek z kontraktu (#912); jsou to i pohledy přihrádky a volby přepínače. */
export const JOBS_OPEN = 'open';
export const JOBS_CLOSED = 'closed';

export type JobsView = typeof JOBS_OPEN | typeof JOBS_CLOSED;

/**
 * Pohledy přihrádky Zakázky: rozdělané a hotové („Rozdělané · 3 / Hotové · 41“, návrh 11c).
 * Hotové jsou i ztracené a zrušené, dělí je server filtrem `state`.
 */
export const jobViews = recordViews<JobsView>('jobs', [
  { value: JOBS_OPEN, label: drawerTexts.jobs.open, filters: { 'filters[state]': JOBS_OPEN } },
  { value: JOBS_CLOSED, label: drawerTexts.jobs.closed, filters: { 'filters[state]': JOBS_CLOSED } },
]);
