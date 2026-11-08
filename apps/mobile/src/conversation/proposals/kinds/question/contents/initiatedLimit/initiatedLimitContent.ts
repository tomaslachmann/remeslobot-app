import { calendarDay, longDate } from '@/conversation/blocks/calendar/calendarDates';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.initiatedLimit;

const labelOf = labelsFrom({ send_anyway: texts.sendAnyway, do_not_send: texts.doNotSend });

/**
 * Strop zahajovaných zpráv stáhl další zprávu zákazníkovi: poslat ji i tak? Možnosti posílá server
 * právě u otázky s odkazem na staženou zprávu (`withdrawal`, #665). Odkaz si server drží sám, aplikace
 * podle něj jen pozná otázku a odešle vybranou možnost; zprávu pošle jedině `send_anyway`. Datum měsícem
 * slovem pro oko i čtečku: otázka může čekat do dalšího dne.
 *
 * Otázka založená před #682 odkaz ani možnosti nemá a odeslat nic neumí. Zůstává oznámením: „Dobře.“
 * ji jako odpověď vlastními slovy zavře bez odeslání, jinak by otevřená zůstala navždy (otázka nemá
 * nabídku zrušení ani platnost).
 * TODO(#547): komu to je; výpis nese jen `room_id`, jméno zákazníka u návrhu je první bod #547 (API).
 * TODO(#698): karta s textem zprávy, se kterou řemeslník souhlasí; výpis ho zatím nenese.
 */
export const initiatedLimitContent: QuestionContent<'initiated_limit'> = ({ local_date, limit, withdrawal }) => {
  const sentence = texts.sentence(longDate(calendarDay(local_date)), limit);

  return withdrawal ? { sentence: `${sentence} ${texts.question}`, labelOf } : { sentence, labelOf, written: [proposalTexts.notice.acknowledge] };
};
