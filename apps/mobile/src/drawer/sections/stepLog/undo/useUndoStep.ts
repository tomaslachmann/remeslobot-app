import { answer } from '@/api/answer';
import { byCode } from '@/api/rejection';
import { undoResultOf } from '@/room/messages/undo/undoResults';
import { useServices } from '@/services/ServicesContext';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { stepLogTexts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';
import { useStepUndoMutation, type StepUndoMutation } from './useStepUndoMutation';

type StepMessage = Pick<NonNullable<DrawerStep['message']>, 'id' | 'room_id'>;

/** Vrácení zprávy jednoho kroku: spustit, běží, a proč neprošlo (věta pro řemeslníka, nebo `null`). */
export type StepUndo = StepUndoMutation<StepMessage>;

/**
 * Vrácení zprávy, kterou krok nese, tímtéž příkazem jako v místnosti (`POST …/messages/{message}/undo`,
 * #464). O tom, jestli ještě jde, rozhoduje server: zprávu, která už odchází nebo nečeká, odmítne
 * a řádek to řekne lidskou větou (`undoRefused`), jiný kód větou ze serveru. Co po vrácení ohlásit,
 * určí stav zprávy v odpovědi (`undoResults`): nový pokus po neznámém doručení zůstává „neznámý“
 * (#1055). Po vrácení i po odmítnutí se šuplík firmy načte znovu, ať řádek ukáže, kde zpráva
 * doopravdy je. Po výpadku sítě nese další ťuknutí stejný idempotenční klíč (ADR 0043), nic nečeká
 * ve frontě.
 */
export function useUndoStep(companyId: string): StepUndo {
  const { api } = useServices();

  return useStepUndoMutation(
    companyId,
    (key, message: StepMessage) => answer(api.POST('/companies/{company}/rooms/{room}/messages/{message}/undo', { params: { path: { company: companyId, room: message.room_id, message: message.id }, header: key.headers() } })),
    ({ status }) => {
      const { notice } = undoResultOf(status);
      if (notice !== null) announce(notice);
    },
    (refused) => byCode(stepLogTexts.undoRefused, refused.code) ?? refused.message,
  );
}
