import { useQuery, useQueryClient } from '@tanstack/react-query';
import { notificationsAccess, notificationsPermission } from '@/access/kinds/notifications/notificationsAccess';
import { openPhoneSettings, requestOrDenied } from '@/access/phoneAccess';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { AccessKindStatus } from '../accessStatuses';

/** Texty stavu oznámení (#304). Znění schválil zakladatel 27. 12. 2026. */
export const notificationsStatusTexts = {
  denied: 'Oznámení jsou v telefonu vypnutá, takže ti žádná nepřijdou. Zapneš je v nastavení telefonu.',
  unasked: 'Na tomhle telefonu ještě nemáš oznámení povolená, takže ti sem žádná nepřijdou.',
} as const;

const queryKey = ['notifications-permission'];

/**
 * Stav pod zapnutým vypínačem Oznámení: oprávnění vypnuté v nastavení telefonu, nebo telefon, který se ještě zeptá (druhý
 * nebo přeinstalovaný). Čte se z telefonu při otevření Účtu a po návratu do popředí, takže změna v nastavení je hned vidět.
 */
export function useNotificationsStatus(): AccessKindStatus | null {
  const client = useQueryClient();
  const { data: permission } = useQuery({ queryKey, queryFn: notificationsPermission, enabled: notificationsAccess.available() });
  const { allow, openSettings } = proposalTexts.accessOffer;
  const ask = () => void requestOrDenied(notificationsAccess).then(() => client.invalidateQueries({ queryKey }));

  if (permission === 'denied') return { kind: 'warning', message: notificationsStatusTexts.denied, action: { label: openSettings, onPress: openPhoneSettings } };
  if (permission === 'unasked') return { kind: 'info', message: notificationsStatusTexts.unasked, action: { label: allow, onPress: ask } };

  return null;
}
