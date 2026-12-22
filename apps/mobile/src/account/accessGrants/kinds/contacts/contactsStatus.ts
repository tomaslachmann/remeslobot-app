import { accountTexts } from '@/account/accountTexts';
import { openPhoneSettings } from '@/access/phoneAccess';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { UNASKED } from '@/contacts/sync/syncContacts';
import { useContactsSync } from '@/contacts/sync/useContactsSync';
import type { AccessKindStatus } from '../accessStatuses';

/** Texty stavu synchronizace kontaktů (#238). Tykání; volby agenta ke schválení zakladatelem. */
export const contactsStatusTexts = {
  failed: 'Kontakty se Báře nepodařilo předat. Zkus to znovu.',
  limited: 'Bára zná jen kontakty vybrané v telefonu.',
  chooseMore: 'Vybrat další',
  noPermission: 'Telefon Báře kontakty nedává. Povol je v nastavení telefonu.',
  unasked: 'Tenhle telefon Báře kontakty ještě nepovolil.',
} as const;

const texts = contactsStatusTexts;

/**
 * Stav pod zapnutým vypínačem Kontakty: nepovedená synchronizace s opakováním, omezený výběr na iOS s cestou k výběru
 * dalších, oprávnění odebrané v nastavení telefonu, nebo telefon, který se na oprávnění ještě neptal. Když všechno prošlo, neříká nic.
 */
export function useContactsStatus(companyId: string): AccessKindStatus | null {
  const { access, failed, running, retry, chooseMore, ask } = useContactsSync(companyId, true);
  const { allow, openSettings } = proposalTexts.accessOffer;

  if (failed) return { kind: 'warning', message: texts.failed, action: { label: accountTexts.retry, disabled: running, onPress: retry } };
  if (access === 'limited') return { kind: 'info', message: texts.limited, action: { label: texts.chooseMore, onPress: chooseMore } };
  if (access === 'none') return { kind: 'warning', message: texts.noPermission, action: { label: openSettings, onPress: openPhoneSettings } };
  if (access === UNASKED) return { kind: 'info', message: texts.unasked, action: { label: allow, onPress: ask } };

  return null;
}
