import { useQueryClient } from '@tanstack/react-query';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import { useDrawerKey } from '@/drawer/source/useDrawerRead';
import { useServices } from '@/services/ServicesContext';
import { announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import { calendarDetailTexts as texts } from '../../../../calendarDetailTexts';
import type { DetailNotice } from '../../../../DetailSheet';
import type { WindowAction } from '../windowActions';

/**
 * „Nech mi volno“ (#610): celé okno se zapíše jako obsazený čas, takže ho Bára zákazníkům nenabídne
 * (`POST …/calendar/window/busy-time`, stejný zápis jako `record_busy_time`). Nabízí se jen u okna, o kterém kalendář ví,
 * že je celé volné; server to při zápisu ověří znovu. Bez signálu je neaktivní. Po zápisu detail zůstane
 * otevřený, místo tlačítka řekne „Zapsáno jako obsazené.“ a čtečka totéž ohlásí jednou. Po zápisu i po neúspěchu se
 * kalendář přečte hned: okno už volné není, mezitím se mohlo zaplnit, nebo zápis došel a ztratila se jen odpověď.
 */
export const useLeaveFree: WindowAction = ({ companyId, data }) => {
  const { api } = useServices();
  const client = useQueryClient();
  const online = useOnline();
  const calendarKey = useDrawerKey(companyId, ['calendar']);
  const { mutate, isPending, isSuccess, error } = useIdempotentMutation(async (key, { starts_at, ends_at }: { starts_at: string; ends_at: string }) => {
    const written = await answer(api.POST('/companies/{company}/calendar/window/busy-time', { params: { path: { company: companyId }, header: key.headers() }, body: { starts_at, ends_at } })).finally(() => void client.invalidateQueries({ queryKey: calendarKey }));
    // Uvnitř zápisu, ne v `onSuccess`: ten se po zavření detailu během zápisu už nezavolá. Klidný proužek se sám
    // neohlašuje; ve frontě, protože ťuknuté tlačítko zmizí a čtečka přesune fokus.
    announceAfterSpeech(texts.leaveFree.done);

    return written;
  });

  if (isSuccess) return { decision: null, notice: { kind: 'info', message: texts.leaveFree.done } };
  const failure = isRejection(error) ? error : null;
  const warning = (message: string | undefined): DetailNotice | null => (message === undefined ? null : { kind: 'warning', message });
  if (data === null || data.available !== true) {
    // Po výpadku se neví, jestli zápis došel; věta „Zkus to znovu.“ by bez tlačítka mátla.
    const taken = data?.available === false && isTemporaryFailure(failure);

    return { decision: null, notice: warning(taken ? texts.leaveFree.taken : failure?.message) };
  }
  const { starts_at, ends_at } = data;

  return {
    decision: {
      label: texts.leaveFree.label,
      hint: online ? texts.leaveFree.hint : offlineMessage,
      icon: 'lock',
      variant: 'outline',
      disabled: !online || isPending,
      busy: isPending,
      onPress: () => mutate({ starts_at, ends_at }),
    },
    notice: warning(failure?.message),
  };
};
