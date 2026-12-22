import { accessKindTitles } from '@/access/AccessKind';
import { calendarAccess } from '@/access/kinds/calendar/calendarAccess';
import { assistantSays, toAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { AccessKindModule } from '../accessKind';

/** Kalendář telefonu: po vypnutí se smažou načtené obsazené časy, věty řemeslníka o jeho čase zůstanou. */
export const calendarKind: AccessKindModule = {
  name: 'calendar',
  title: accessKindTitles.calendar,
  sees: (assistant) => `${assistant.name} uvidí, kdy máš v kalendáři obsazeno, aby ${assistantSays('uměla', 'uměl')(assistant)} nabídnout volné termíny.`,
  hidden: 'Názvy a popisy událostí neuvidí.',
  without: (assistant) => `Obsazené časy z kalendáře jsou smazané. Termíny nabídne jen podle toho, co ${toAssistant(assistant)} řekneš sám.`,
  forgets: (assistant) => `${assistant.name} smaže obsazené časy načtené z kalendáře. To, co jsi ${toAssistant(assistant)} o svém čase řekl sám, zůstane.`,
  permission: calendarAccess,
};
