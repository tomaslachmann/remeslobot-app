import { calendarDay, longDate } from '@/time/calendar/calendarDates';
import { proposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';
import { limitCard } from './limitCard';

const texts = proposalTexts.initiatedLimit;

const labelOf = labelsFrom({ send_anyway: texts.sendAnyway, do_not_send: texts.doNotSend });

/**
 * Strop zahajovaných zpráv stáhl další zprávu zákazníkovi: poslat ji i tak? Možnosti posílá server
 * právě u otázky s odkazem na staženou zprávu (`withdrawal`, #665). Odkaz si server drží sám, aplikace
 * podle něj jen pozná otázku a odešle vybranou možnost; zprávu pošle jedině `send_anyway`. Datum měsícem
 * slovem pro oko i čtečku: otázka může čekat do dalšího dne. Pod otázkou karta, komu, kudy a co odejde
 * ({@link limitCard}); text zprávy i kanál u starší otázky chybí (`withdrawal.text` po #685,
 * `withdrawal.channel` po #781); adresa (`recipient`) je z dnešního kontaktu, ne z karty (#788), a chybí tam, kam zpráva nepůjde.
 *
 * Otázka založená před #682 odkaz ani možnosti nemá a odeslat nic neumí. Zůstává oznámením: „Dobře.“
 * ji jako odpověď vlastními slovy zavře bez odeslání, jinak by otevřená zůstala navždy (otázka nemá
 * nabídku zrušení ani platnost).
 */
export const initiatedLimitContent: QuestionContent<'initiated_limit'> = ({ local_date, limit, withdrawal }, references, _reader, assistant) => {
  const sentence = texts.sentence(longDate(calendarDay(local_date)), limit, assistant);

  if (!withdrawal) return { sentence, labelOf, written: [proposalTexts.notice.acknowledge] };

  const widget = limitCard(proposalPerson(references), withdrawal, references.recipient);

  return { sentence: `${sentence} ${texts.question}`, ...(widget ? { widget } : {}), labelOf };
};
