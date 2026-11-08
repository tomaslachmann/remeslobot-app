import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';

/** Otázka větou parťáka (`ask_tradesman`, 9a): věta a možnosti tak, jak je napsal. */
export const textContent: QuestionContent<'text'> = ({ text }) => ({ sentence: text, labelOf: (option) => option });
