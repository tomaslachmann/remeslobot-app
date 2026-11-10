import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { JobsContent } from './JobsContent';
import { useJobViewOptions } from './views/jobViews';

/**
 * Přihrádka Zakázky (#913, návrh 11c): rozdělané a hotové zakázky s počtem v přepínači (#929) a na
 * dlaždici počet rozdělaných (rozhodnutí zakladatele 10. 11. 2026). Výchozí pohled je první volba,
 * Rozdělané. Co z řádku návrhu 11c ještě chybí, má `TODO(#950)` v `JobsContent.tsx`.
 */
export const jobsSection: DrawerSectionModule = {
  name: 'jobs',
  icon: 'hammerLine',
  ...drawerTexts.sections.jobs,
  toggle: { label: drawerTexts.jobs.toggle, useOptions: useJobViewOptions },
  Content: JobsContent,
  tileCount: drawerTexts.jobs.tile,
};
