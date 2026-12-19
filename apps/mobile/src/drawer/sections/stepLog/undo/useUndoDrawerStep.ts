import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { stepLogTexts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';
import { useStepUndoMutation, type StepUndoMutation } from './useStepUndoMutation';

/** Vrácení kroku deníku, který nenese zprávu: stejný tvar jako u zprávy (`StepUndo`), jen se spouští nad krokem. */
export type DrawerStepUndo = StepUndoMutation<Pick<DrawerStep, 'id'>>;

/**
 * Vrácení kroku s `undoable` (`POST …/drawer/steps/{step}/undo`, #1549): zápis nákladu se zruší, zrušení obnoví,
 * doložená účtenka odpojí. O tom, jestli to jde, rozhoduje server a odmítnutí řekne svou větou, kterou řádek ukáže celou.
 * Po vrácení čtečka ohlásí, co se stalo (podle změny vráceného kroku), a šuplík se načte znovu, ať řádek ukáže, jak to
 * s nákladem teď je; po odmítnutí taky. Po výpadku sítě nese další ťuknutí stejný idempotenční klíč a nic nečeká ve
 * frontě (ADR 0043).
 */
export function useUndoDrawerStep(companyId: string): DrawerStepUndo {
  const { api } = useServices();

  return useStepUndoMutation(
    companyId,
    (key, step: Pick<DrawerStep, 'id'>) => answer(api.POST('/companies/{company}/drawer/steps/{step}/undo', { params: { path: { company: companyId, step: step.id }, header: key.headers() } })),
    ({ change }) => announce((change === undefined ? undefined : stepLogTexts.stepUndone[change]) ?? stepLogTexts.stepUndoneOther),
    (refused) => refused.message,
  );
}
