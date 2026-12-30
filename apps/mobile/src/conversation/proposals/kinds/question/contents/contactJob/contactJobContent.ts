import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';

/**
 * Které zakázky se týká zpráva kontaktní osoby (#137): větu s jejími slovy i názvy zakázek na tlačítkách skládá server.
 * Odpověď vlastními slovy nebere (`free_text_field` je `null`).
 */
export const contactJobContent: QuestionContent<'contact_job'> = ({ text }) => ({ sentence: text, labelOf: (option) => option });
