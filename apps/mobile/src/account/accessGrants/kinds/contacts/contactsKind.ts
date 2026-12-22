import { accessKindTitles } from '@/access/AccessKind';
import { contactsAccess } from '@/access/kinds/contacts/contactsAccess';
import { toAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { AccessKindModule } from '../accessKind';

/** Kontakty telefonu: po vypnutí se smažou otisky čísel z kontaktů, ruční označení soukromých čísel zůstává. */
export const contactsKind: AccessKindModule = {
  name: 'contacts',
  title: accessKindTitles.contacts,
  sees: ({ name }) => `${name} pozná soukromá čísla a nevede je jako zákazníky.`,
  hidden: 'Jména a čísla z kontaktů nevidí, jen jejich otisky.',
  without: (assistant) => `Otisky čísel z kontaktů jsou smazané. Čísla, která jsi ${toAssistant(assistant)} sám označil jako soukromá, zná dál.`,
  forgets: (assistant) => `${assistant.name} smaže otisky čísel z kontaktů. Co jsi ${toAssistant(assistant)} o soukromých číslech řekl sám, zůstane. Soukromé číslo, které jsi neoznačil, pak může založit rozhovor jako od zákazníka.`,
  permission: contactsAccess,
};
