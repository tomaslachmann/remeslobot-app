import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { previousTime, type StepReader } from './appointmentStep';

const { cancelledTime } = proposalTexts.appointment;

/** `cancel_for_tradesman` (zrušení termínu a stažení nabídky, #1602): čas rušeného termínu (#1978). */
export const cancelForTradesman: StepReader = (input) => previousTime(input, cancelledTime);
