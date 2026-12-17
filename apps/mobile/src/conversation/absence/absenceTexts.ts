import type { ConversationDay } from '@/conversation/conversationSource';
import { dayBefore, shortDateOf } from '@/time/calendar/calendarDates';

/** Nepřítomnost z hlavičky dne rozhovoru (#1607); `null`: řemeslník dnes pryč není. */
export type Absence = ConversationDay['absence'];

/**
 * Co Báře pošle „Ukončit“ (rozhodnutí zakladatele 25. 11. 2026, #1608: zpráva, nepřítomnost ukončí Bára sama). Samotné „Už jsem
 * zpátky“ model v měření nepřítomnost neukončil, proto je přání řečené výslovně (znění ke schválení).
 */
export const COME_BACK_MESSAGE = 'Už jsem zpátky, ukonči mi nepřítomnost.';

/** Poslední den nepřítomnosti slovy po „do“ („pátku 7. 11.“); server posílá den návratu, tedy den po něm. */
const lastDayOf = (absence: NonNullable<Absence>) => shortDateOf(dayBefore(absence.return_date));

/** Texty pruhu nepřítomnosti a podtitulu hlavičky (návrh 26b); znění je volba agenta, schvaluje zakladatel. */
export const absenceTexts = {
  strip: (absence: NonNullable<Absence>) => `Jsi pryč do ${lastDayOf(absence)}`,
  subtitle: (absence: NonNullable<Absence>) => `jsi pryč do ${lastDayOf(absence)}`,
  end: 'Ukončit',
  endLabel: 'Ukončit nepřítomnost',
  endHint: 'Pošle Báře zprávu, že jsi zpátky.',
};
