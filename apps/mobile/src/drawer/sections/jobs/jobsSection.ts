import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { JOBS_CLOSED, JOBS_OPEN, JobsContent } from './JobsContent';

/**
 * Přihrádka Zakázky (#913, návrh 11c): rozdělané a hotové zakázky a na dlaždici počet rozdělaných
 * (rozhodnutí zakladatele 10. 11. 2026). Výchozí pohled je první volba, Rozdělané.
 *
 * TODO(#929): počty v přepínači („Rozdělané · 3 / Hotové · 41“); zbytek řádku z návrhu 11c
 * (věty stavu a odznak, avatar, průběh, podtitul s detaily) má `TODO(#929)` v `JobsContent.tsx`.
 */
export const jobsSection: DrawerSectionModule = {
  name: 'jobs',
  icon: 'hammerLine',
  ...drawerTexts.sections.jobs,
  toggle: {
    label: drawerTexts.jobs.toggle,
    options: [
      { value: JOBS_OPEN, label: drawerTexts.jobs.open },
      { value: JOBS_CLOSED, label: drawerTexts.jobs.closed },
    ],
  },
  Content: JobsContent,
  tileCount: drawerTexts.jobs.tile,
};
