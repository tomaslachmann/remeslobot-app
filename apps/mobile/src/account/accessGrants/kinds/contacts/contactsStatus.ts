import { openPhoneSettings } from '@/access/phoneAccess';
import { useContactsSync } from '@/contacts/sync/useContactsSync';
import type { AccessKindStatus } from '../accessStatuses';

/** Texty stavu synchronizace kontaktů (#238). Tykání; volby agenta ke schválení zakladatelem. */
export const contactsStatusTexts = {
  failed: 'Kontakty se Báře nepodařilo předat. Zkus to znovu.',
  retry: 'Zkusit znovu',
  limited: 'Bára zná jen kontakty, které jsi jí v telefonu vybral.',
  chooseMore: 'Vybrat další',
  noPermission: 'Telefon Báře kontakty nedává. Povol je v nastavení telefonu.',
  openSettings: 'Otevřít nastavení',
} as const;

const texts = contactsStatusTexts;

/**
 * Stav pod zapnutým vypínačem Kontakty: nepovedená synchronizace s opakováním, omezený výběr na iOS s cestou k výběru
 * dalších, nebo oprávnění odebrané v nastavení telefonu. Když všechno prošlo, neříká nic.
 */
export function useContactsStatus(companyId: string): AccessKindStatus | null {
  const { access, failed, running, retry, chooseMore } = useContactsSync(companyId, true);

  if (failed) return { kind: 'warning', message: texts.failed, action: { label: texts.retry, disabled: running, onPress: retry } };
  if (access === 'limited') return { kind: 'info', message: texts.limited, action: { label: texts.chooseMore, onPress: chooseMore } };
  if (access === 'none') return { kind: 'warning', message: texts.noPermission, action: { label: texts.openSettings, onPress: openPhoneSettings } };

  return null;
}
