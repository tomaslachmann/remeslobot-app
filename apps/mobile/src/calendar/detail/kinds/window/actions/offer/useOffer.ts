import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import { apiConversationSource } from '@/conversation/conversationSource';
import { useServices } from '@/services/ServicesContext';
import { calendarDay, dateOf, spokenAppointmentRange, spokenDate } from '@/time/calendar/calendarDates';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import { calendarDetailTexts as texts } from '../../../../calendarDetailTexts';
import type { WindowAction } from '../windowActions';

/**
 * „Nabídni“ (#609): řemeslník z detailu volného okna požádá Báru, ať ten čas nabídne zákazníkovi. Odejde věta jeho
 * jménem do rozhovoru (stejná cesta jako zpráva z lišty a „Shrň mi den“), takže dál běží nabídka z věty řemeslníka
 * (#1599): komu, co mu napíše a jestli k tomu dá kartu, řeší Bára podle dohody, ne mobil. Záznamem v rozhovoru je ta
 * věta sama. Nabízí se jen u okna, o kterém kalendář ví, že je celé volné; čas si Bára před nabídkou ověří znovu.
 *
 * ID zprávy je klíč akce: opakované ťuknutí po výpadku nese stejné ID a server druhou zprávu nezaloží. Po odeslání
 * detail zůstane otevřený, místo tlačítka řekne, že je předáno, a čtečka totéž ohlásí jednou. Bez signálu je neaktivní.
 */
export const useOffer: WindowAction = ({ companyId, data }) => {
  const { api, newUuid } = useServices();
  const online = useOnline();
  const assistant = useAssistant();
  const handedOver = texts.offer.handedOver(assistant);
  const { mutate, isPending, isSuccess, error } = useIdempotentMutation(async (key, text: string) => {
    const sent = await apiConversationSource(api, companyId, newUuid).send(key.headers()[IDEMPOTENCY_HEADER], text);
    // Uvnitř zápisu, ne v `onSuccess`: ten se po zavření detailu během odesílání už nezavolá. Klidný proužek se sám
    // neohlašuje; ve frontě, protože ťuknuté tlačítko zmizí a čtečka přesune fokus.
    announceAfterSpeech(handedOver);

    return sent;
  });

  if (isSuccess) return { decision: null, notice: { kind: 'info', message: handedOver } };
  const notice = isRejection(error) ? ({ kind: 'warning', message: error.message } as const) : null;
  if (data === null || data.available !== true) return { decision: null, notice };
  const { starts_at, ends_at } = data;

  return {
    decision: {
      label: texts.offer.label,
      hint: online ? texts.offer.hint(assistant) : offlineMessage,
      icon: 'chatText',
      variant: 'primary',
      disabled: !online || isPending,
      busy: isPending,
      onPress: () => mutate(texts.offer.ask(`${spokenDate(calendarDay(dateOf(starts_at)))}, ${spokenAppointmentRange(starts_at, ends_at)}`)),
    },
    notice,
  };
};
