import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { NotebookContent } from './NotebookContent';

/**
 * Přihrádka Zápisník (#1585): seznamy podle jmen z dat, otevřené věci a hotové, odškrtnutí ťuknutím. Pevný přepínač
 * Nákup / Úkoly / Připomínky nemá (rozhodnutí zakladatele 18. 12. 2026: volné seznamy). Na dlaždici počet otevřených věcí.
 */
export const notebookSection: DrawerSectionModule = {
  name: 'notebook',
  icon: 'notepadLine',
  ...drawerTexts.sections.notebook,
  Content: NotebookContent,
  tileCount: drawerTexts.notebook.tile,
};
