import { accountTexts } from '@/account/accountTexts';
import { openPhoneSettings } from '@/access/phoneAccess';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { UNASKED } from '@/contacts/sync/syncContacts';
import { useContactsSync } from '@/contacts/sync/useContactsSync';
import { useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import type { AccessKindStatus } from '../accessStatuses';

/** Texty stavu synchronizace kontaktů (#238). Tykání; volby agenta ke schválení zakladatelem. */
export const contactsStatusTexts = {
  failed: ({ forms }: Assistant) => `Kontakty se ${forms.dative} nepodařilo předat. Zkus to znovu.`,
  limited: ({ name }: Assistant) => `${name} zná jen kontakty vybrané v telefonu.`,
  chooseMore: 'Vybrat další',
  noPermission: ({ forms }: Assistant) => `Telefon ${forms.dative} kontakty nedává. Povol je v nastavení telefonu.`,
  unasked: ({ forms }: Assistant) => `Tenhle telefon ${forms.dative} kontakty ještě nepovolil.`,
} as const;

const texts = contactsStatusTexts;

/**
 * Stav pod zapnutým vypínačem Kontakty: nepovedená synchronizace s opakováním, omezený výběr na iOS s cestou k výběru
 * dalších, oprávnění odebrané v nastavení telefonu, nebo telefon, který se na oprávnění ještě neptal. Když všechno prošlo, neříká nic.
 */
export function useContactsStatus(companyId: string): AccessKindStatus | null {
  const { access, failed, running, retry, chooseMore, ask } = useContactsSync(companyId, true);
  const assistant = useAssistant();
  const { allow, openSettings } = proposalTexts.accessOffer;

  if (failed) return { kind: 'warning', message: texts.failed(assistant), action: { label: accountTexts.retry, disabled: running, onPress: retry } };
  if (access === 'limited') return { kind: 'info', message: texts.limited(assistant), action: { label: texts.chooseMore, onPress: chooseMore } };
  if (access === 'none') return { kind: 'warning', message: texts.noPermission(assistant), action: { label: openSettings, onPress: openPhoneSettings } };
  if (access === UNASKED) return { kind: 'info', message: texts.unasked(assistant), action: { label: allow, onPress: ask } };

  return null;
}
