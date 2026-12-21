import { accessKindTitles } from '@/access/AccessKind';
import { calendarAccess } from '@/access/kinds/calendar/calendarAccess';
import type { AccessKindModule } from '../accessKind';

/** Kalendář telefonu: po vypnutí se smažou načtené obsazené časy, věty řemeslníka o jeho čase zůstanou. */
export const calendarKind: AccessKindModule = {
  name: 'calendar',
  title: accessKindTitles.calendar,
  sees: 'Bára uvidí, kdy máš v kalendáři obsazeno, aby uměla nabídnout volné termíny.',
  hidden: 'Názvy a popisy událostí neuvidí.',
  without: 'Obsazené časy z kalendáře jsou smazané. Termíny nabídne jen podle toho, co jí řekneš sám.',
  forgets: 'Bára smaže obsazené časy načtené z kalendáře. To, co jsi jí o svém čase řekl sám, zůstane.',
  permission: calendarAccess,
};
