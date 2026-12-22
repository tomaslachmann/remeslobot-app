import { useQueryClient } from '@tanstack/react-query';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import { useDrawerKey } from '@/drawer/source/useDrawerRead';
import { useServices } from '@/services/ServicesContext';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { calendarDetailTexts as texts } from '../../../../calendarDetailTexts';
import type { WindowAction } from '../windowActions';

/**
 * „Nech mi volno“ (#610): celé okno se zapíše jako obsazený čas, takže ho Bára zákazníkům nenabídne
 * (`POST …/calendar/window/busy-time`, stejný zápis jako `record_busy_time`). Nabízí se jen u okna, které není celé
 * zabrané, bez signálu je neaktivní. Po zápisu se detail zavře a čtečka ho ohlásí; co bylo z kalendáře přečteno, se přečte znovu.
 */
export const useLeaveFree: WindowAction = ({ companyId, data, onClose }) => {
  const { api } = useServices();
  const client = useQueryClient();
  const online = useOnline();
  const calendarKey = useDrawerKey(companyId, ['calendar']);
  const { mutate, isPending, isSuccess, error } = useIdempotentMutation(async (key, { starts_at, ends_at }: { starts_at: string; ends_at: string }) => {
    const written = await answer(api.POST('/companies/{company}/calendar/window/busy-time', { params: { path: { company: companyId }, header: key.headers() }, body: { starts_at, ends_at } }));
    // Uvnitř zápisu, ne v `onSuccess`: ten se po zavření detailu během zápisu už nezavolá.
    announce(texts.leaveFree.done);
    void client.invalidateQueries({ queryKey: calendarKey });

    return written;
  });

  if (data === null || data.available === false) return { decision: null, notice: null };
  const { starts_at, ends_at } = data;

  return {
    decision: {
      label: texts.leaveFree.label,
      hint: online ? texts.leaveFree.hint : offlineMessage,
      icon: 'lock',
      variant: 'outline',
      disabled: !online || isPending || isSuccess,
      // Po úspěchu zůstane neaktivní, dokud se detail nezavře: další ťuknutí by zapsalo okno podruhé.
      busy: isPending || isSuccess,
      onPress: () => mutate({ starts_at, ends_at }, { onSuccess: onClose }),
    },
    notice: isRejection(error) ? error.message : null,
  };
};
