import { onServer, type AccessKindModule } from '../accessKind';

/** Kalendář telefonu: po vypnutí zmizí obsazené časy z kalendáře, zapnout jde odpovědí na nabídku Báry. */
export const calendarKind: AccessKindModule = {
  name: 'calendar',
  title: 'Kalendář',
  sees: 'Bára uvidí, kdy máš v kalendáři obsazeno, aby uměla nabídnout volné termíny.',
  hidden: 'Názvy a popisy událostí neuvidí.',
  without: 'Bez kalendáře nabídne termíny jen podle toho, co jí řekneš sám.',
  // TODO(#1635): zapnutí z Účtu potřebuje dotaz na oprávnění kalendáře v telefonu (expo-calendar), zatím jen z nabídky.
  turnOn: null,
  turnOff: onServer,
};
