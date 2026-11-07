import { calendarDay, shortDate } from '../../../../../blocks/calendar/calendarDates';
import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

/**
 * Strop zahajovaných zpráv zastavil další zprávu zákazníkovi. Server možnosti neposílá, řemeslník
 * odpovídá vlastními slovy, takže je to jen věta. Datum číslem: otázka může čekat do dalšího dne.
 * TODO(#547): komu to je a „Otevřít místnost“; výpis nese jen `room_id`, ne jméno zákazníka.
 * TODO(#616): odpověď v rozhovoru otázku nezavře, rozsah #616 je zatím jen karta předání.
 */
export const initiatedLimitContent: QuestionContent<'initiated_limit'> = ({ local_date, limit }) => ({
  sentence: proposalTexts.initiatedLimit.sentence(shortDate(calendarDay(local_date)), limit),
  labelOf: () => undefined,
});
