import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { textIn, timesOf, type StepReader } from './appointmentStep';

const { offered } = proposalTexts.appointment;

/** `hold_for_customer` (nabídka termínu, #1599): druh a čas, který se zákazníkovi podrží. */
export const holdForCustomer: StepReader = (input) => {
  const parts = timesOf(input.parts);
  const kind = textIn(input, 'kind');

  return {
    ...(kind === undefined ? {} : { kind }),
    ...(parts === undefined ? {} : { time: { parts, role: (of) => (of !== undefined && Object.hasOwn(blockTexts.kinds, of) ? `${offered} · ${blockTexts.kinds[of]}` : offered) } }),
  };
};
