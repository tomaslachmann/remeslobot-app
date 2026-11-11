import { useQueryClient } from '@tanstack/react-query';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { useDrawerKey } from '../../../source/useDrawerRead';
import { stepLogTexts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';

type StepMessage = Pick<NonNullable<DrawerStep['message']>, 'id' | 'room_id'>;

/** Vrácení zprávy jednoho kroku: spustit, běží, a proč neprošlo (věta pro řemeslníka, nebo `null`). */
export type StepUndo = { readonly run: (message: StepMessage) => void; readonly running: boolean; readonly failure: string | null; readonly refresh: () => Promise<void> };

/**
 * Vrácení zprávy, kterou krok nese, tímtéž příkazem jako v místnosti (`POST …/messages/{message}/undo`,
 * #464). O tom, jestli ještě jde, rozhoduje server: zprávu, která už odchází nebo nečeká, odmítne
 * a řádek to řekne lidskou větou (`undoRefused`), jiný kód větou ze serveru. Po vrácení i po
 * odmítnutí se šuplík firmy načte znovu, ať řádek ukáže, kde zpráva doopravdy je. Po výpadku sítě
 * nese další ťuknutí stejný idempotenční klíč (ADR 0043), nic nečeká ve frontě.
 */
export function useUndoStep(companyId: string): StepUndo {
  const { api } = useServices();
  const client = useQueryClient();
  const drawerKey = useDrawerKey(companyId, []);
  const refresh = () => client.invalidateQueries({ queryKey: drawerKey });
  const { mutate, isPending, error } = useIdempotentMutation(async (key, message: StepMessage) => {
    try {
      return await answer(api.POST('/companies/{company}/rooms/{room}/messages/{message}/undo', { params: { path: { company: companyId, room: message.room_id, message: message.id }, header: key.headers() } }));
    } catch (failure) {
      if (!isTemporaryFailure(failure)) void refresh();
      throw failure;
    }
  });
  const refused = isRejection(error) ? error : null;

  return {
    run: (message) =>
      mutate(message, {
        onSuccess: async () => {
          announce(stepLogTexts.undone);
          await refresh();
        },
      }),
    running: isPending,
    refresh,
    failure: refused === null ? null : (stepLogTexts.undoRefused[refused.code ?? ''] ?? refused.message),
  };
}
