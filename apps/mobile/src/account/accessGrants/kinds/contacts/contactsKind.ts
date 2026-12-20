import { onServer, type AccessKindModule } from '../accessKind';

/**
 * Kontakty telefonu: po vypnutí server smaže, co z nich dostal. Mobil kontakty zatím nesynchronizuje
 * (TODO(#1635): dotaz na oprávnění a synchronizace), takže po odebrání nemá co přestat posílat.
 */
export const contactsKind: AccessKindModule = {
  name: 'contacts',
  title: 'Kontakty',
  sees: 'Bára pozná soukromá čísla a nevede je jako zákazníky.',
  hidden: 'Jména a čísla z kontaktů nevidí, jen jejich otisky.',
  without: 'Bez kontaktů pozná soukromá čísla jen podle toho, co jí o nich řekneš.',
  turnOn: null,
  turnOff: onServer,
};
