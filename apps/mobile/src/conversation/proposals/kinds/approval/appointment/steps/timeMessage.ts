import { textIn, type StepReader } from './appointmentStep';

/**
 * Zpráva zákazníkovi, jak odejde, i s podpisem řemeslníka na konci. Stejný tvar mají `offered_time_message`
 * (nabídka a přesun, #1599, #1601) i `ended_time_message` (zrušení a stažení nabídky, #1602).
 */
export const timeMessage: StepReader = (input) => {
  const message = textIn(input, 'text');

  return message === undefined ? {} : { message };
};
