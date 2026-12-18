import { useQueryClient } from '@tanstack/react-query';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { useDrawerKey } from '../../../source/useDrawerRead';
import { stepLogTexts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';
import type { StepUndo } from './useUndoStep';

/** Vrácení kroku deníku, který nenese zprávu: stejné jako u zprávy (`StepUndo`), jen se spouští nad krokem. */
export type DrawerStepUndo = Omit<StepUndo, 'run'> & { readonly run: (step: Pick<DrawerStep, 'id'>) => void };

/**
 * Vrácení kroku s `undoable` (`POST …/drawer/steps/{step}/undo`, #1549): zápis nákladu se zruší, zrušení obnoví,
 * doložená účtenka odpojí. O tom, jestli to jde, rozhoduje server a odmítnutí řekne svou větou, kterou řádek ukáže celou.
 * Po vrácení čtečka ohlásí, co se stalo (podle změny vráceného kroku), a šuplík se načte znovu, ať řádek ukáže, jak to
 * s nákladem teď je; po odmítnutí taky. Po výpadku sítě nese další ťuknutí stejný idempotenční klíč a nic nečeká ve
 * frontě (ADR 0043).
 */
export function useUndoDrawerStep(companyId: string): DrawerStepUndo {
  const { api } = useServices();
  const client = useQueryClient();
  const drawerKey = useDrawerKey(companyId, []);
  const refresh = () => client.invalidateQueries({ queryKey: drawerKey });
  const { mutate, isPending, error } = useIdempotentMutation(async (key, step: Pick<DrawerStep, 'id'>) => {
    try {
      return await answer(api.POST('/companies/{company}/drawer/steps/{step}/undo', { params: { path: { company: companyId, step: step.id }, header: key.headers() } }));
    } catch (failure) {
      if (!isTemporaryFailure(failure)) void refresh();
      throw failure;
    }
  });

  return {
    run: (step) =>
      mutate(step, {
        onSuccess: async ({ change }) => {
          announce((change === undefined ? undefined : stepLogTexts.stepUndone[change]) ?? stepLogTexts.stepUndoneOther);
          await refresh();
        },
      }),
    running: isPending,
    refresh,
    failure: isRejection(error) ? error.message : null,
  };
}
