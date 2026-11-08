import { calendarDay, longDate } from '@/conversation/blocks/calendar/calendarDates';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';

/**
 * Strop zahajovaných zpráv zastavil další zprávu zákazníkovi. Podle rozhodnutí zakladatele
 * 7. 11. 2026 je to oznámení: věta bez otázky a jediná bublina „Dobře.“ jako u oznámení. Server
 * možnosti neposílá, „Dobře.“ proto odejde jako odpověď vlastními slovy a návrh vyřídí, žádný příkaz
 * neběží. Datum měsícem slovem pro oko i čtečku: otázka může čekat do dalšího dne.
 * TODO(#547): komu to je a „Otevřít místnost“; výpis nese jen `room_id`, ne jméno zákazníka.
 * TODO(#665): „Poslat i tak“, které zprávu zákazníkovi opravdu pošle.
 */
export const initiatedLimitContent: QuestionContent<'initiated_limit'> = ({ local_date, limit }) => ({
  sentence: proposalTexts.initiatedLimit.sentence(longDate(calendarDay(local_date)), limit),
  labelOf: () => undefined,
  written: [proposalTexts.notice.acknowledge],
});
