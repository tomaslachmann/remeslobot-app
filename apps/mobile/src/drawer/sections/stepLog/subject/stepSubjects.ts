import { accessKindTitle } from '@/access/AccessKind';
import { forAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import type { IconName } from '@/ui/icon/icons';
import { stepLogTexts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';

type SubjectName = keyof typeof stepLogTexts.subjects;

/**
 * Ikona vpravo podle toho, co krok byl (obrazovka 11h): zprávy bublinou, termíny kalendářem, ceník mincemi, dohody podanou rukou, Zápisník blokem,
 * náklady účtenkou, export dat stažením.
 * Nový název v `stepLogTexts.subjects` = nový záznam tady (typ to vynutí).
 */
const icons: { readonly [Name in SubjectName]: IconName } = {
  message: 'chatText',
  customer_reply: 'chatText',
  resend_message: 'chatText',
  send_over_initiated_limit: 'chatText',
  confirm_appointment: 'calendar',
  decline_appointment: 'calendar',
  release_appointment: 'calendar',
  extend_appointment_hold: 'calendar',
  release_lost_collision: 'calendar',
  remember_customer_note: 'users',
  change_price_list_item_price: 'coins',
  confirm_price_list_item: 'coins',
  confirm_price_list_items: 'coins',
  agree_rule: 'handshakeLine',
  agree_rules: 'handshakeLine',
  end_rule: 'handshakeLine',
  set_weekend_reminders: 'clock',
  approval: 'checks',
  question: 'chatText',
  notice: 'bell',
  access_revoked: 'lock',
  contact_refused: 'warningTriangle',
  contact_allowed: 'chatText',
  notebook_entry_added: 'notepadLine',
  notebook_entry_done: 'notepadLine',
  notebook_entry_reopened: 'notepadLine',
  notebook_entry_cancelled: 'notepadLine',
  cost_recorded: 'receipt',
  cost_receipt_attached: 'receipt',
  cost_receipt_detached: 'receipt',
  cost_clarified: 'receipt',
  cost_corrected: 'receipt',
  cost_cancelled: 'receipt',
  cost_restored: 'receipt',
  data_exported: 'downloadLine',
};

/** Krok, o kterém aplikace neví, co byl (nový příkaz i druh návrhu): obecný název a ikona. */
const unknownSubject = { texts: stepLogTexts.unknownSubject, icon: 'checks' } as const;

const isSubjectName = (name: string | null): name is SubjectName => name !== null && Object.hasOwn(icons, name);

/** Název kroku vlevo a ikona vpravo (`StepLogRow`). */
export type StepSubject = { readonly title: string; readonly icon: IconName };

/**
 * Co krok byl a koho se týkal: první, co aplikace zná, z příkazu (`command`), změny bez zprávy a návrhu
 * (`change`, #1038), zprávy, kterou krok nese, a druhu návrhu, ze kterého vznikl. Zákazník je v pádě, který dodal model (`name_forms`);
 * bez tvarů stojí jméno za názvem tak, jak je. Krok nákladu bez zákazníka má za názvem výčet nákladu ze serveru (`cost.text`, #1549),
 * jinak je jen název.
 */
export function stepSubject({ command, change, message, proposal, customer, cost, access }: DrawerStep, assistant: Assistant): StepSubject {
  const name = [command, change ?? null, message === null ? null : 'message', proposal?.type ?? null].find(isSubjectName);
  const { texts, icon } = name === undefined ? unknownSubject : { texts: stepLogTexts.subjects[name], icon: icons[name] };
  const forms = customer?.name_forms ?? null;
  const accessTitle = access === undefined ? null : accessKindTitle(access);
  const shown = customer?.name ?? customer?.short_name ?? cost?.text ?? accessTitle ?? null;

  const plain = forAssistant(texts.plain, assistant);

  return { title: forms !== null ? texts.named(forms, assistant) : shown !== null ? stepLogTexts.unnamed(plain, shown) : plain, icon };
}
