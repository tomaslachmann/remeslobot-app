import type { AccessKindModule } from '../accessKind';

/** Kontakty telefonu: po vypnutí se smažou otisky čísel i ruční označení soukromých čísel. */
export const contactsKind: AccessKindModule = {
  name: 'contacts',
  title: 'Kontakty',
  sees: 'Bára pozná soukromá čísla a nevede je jako zákazníky.',
  hidden: 'Jména a čísla z kontaktů nevidí, jen jejich otisky.',
  without: 'Otisky kontaktů i označení soukromých čísel jsou smazané. Soukromá čísla pozná jen podle toho, co jí o nich znovu řekneš.',
  forgets: 'Bára smaže otisky čísel z kontaktů i to, co jsi jí o soukromých číslech řekl. Zpráva od takového čísla pak může založit rozhovor jako od zákazníka.',
};
