import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../drawerSection';
import { useStepViewOptions } from './kinds/stepKinds';
import { StepLogContent } from './StepLogContent';

/**
 * Přihrádka Co udělala Bára (#291, návrh 11h): deník kroků od nejnovějšího po dnech, přepínač
 * „Vše / Odeslala / Zahodila“, „Vrátit“ u zprávy, která ještě nedošla k zákazníkovi. Na dlaždici
 * počet kroků, které čtenář v deníku vidí (stejné pravidlo viditelnosti jako Dny).
 */
export const stepLogSection: DrawerSectionModule = {
  name: 'step_log',
  icon: 'notebookLine',
  ...drawerTexts.sections.stepLog,
  toggle: { label: drawerTexts.stepLog.toggle, useOptions: useStepViewOptions },
  Content: StepLogContent,
  tileCount: drawerTexts.stepLog.tile,
};
