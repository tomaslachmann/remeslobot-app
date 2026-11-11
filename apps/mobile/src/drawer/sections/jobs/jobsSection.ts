import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { JobsContent } from './JobsContent';
import { jobViews } from './views/jobViews';

/**
 * Přihrádka Zakázky (#913, návrh 11c): rozdělané a hotové zakázky s počtem v přepínači (#929) a na
 * dlaždici počet rozdělaných (rozhodnutí zakladatele 10. 11. 2026). Výchozí pohled je první volba,
 * Rozdělané. Zakázka je karta s větou stavu a průběhem (#950, `row/JobCard.tsx`).
 */
export const jobsSection: DrawerSectionModule = {
  name: 'jobs',
  icon: 'hammerLine',
  ...drawerTexts.sections.jobs,
  toggle: { label: drawerTexts.jobs.toggle, useOptions: jobViews.useOptions },
  Content: JobsContent,
  tileCount: drawerTexts.jobs.tile,
};
