import { accessKindTitles } from '@/access/kindTitles';
import { contactsAccess } from '@/access/kinds/contacts/contactsAccess';
import type { AccessKindModule } from '../accessKind';

/** Kontakty telefonu: po vypnutí se smažou otisky čísel z kontaktů, ruční označení soukromých čísel zůstává. */
export const contactsKind: AccessKindModule = {
  name: 'contacts',
  title: accessKindTitles.contacts,
  sees: 'Bára pozná soukromá čísla a nevede je jako zákazníky.',
  hidden: 'Jména a čísla z kontaktů nevidí, jen jejich otisky.',
  without: 'Otisky čísel z kontaktů jsou smazané. Čísla, která jsi jí sám označil jako soukromá, zná dál.',
  forgets: 'Bára smaže otisky čísel z kontaktů. Co jsi jí o soukromých číslech řekl sám, zůstane. Soukromé číslo, které jsi neoznačil, pak může založit rozhovor jako od zákazníka.',
  permission: contactsAccess,
};
