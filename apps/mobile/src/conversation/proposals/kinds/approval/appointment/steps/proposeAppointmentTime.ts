import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { sendTimeTexts } from '@/conversation/proposals/kinds/approval/sendTime/sendTimeTexts';
import { previousTime, timesOf, type StepReader } from './appointmentStep';

const { newTime, previousTime: previousRole } = proposalTexts.appointment;

/** `propose_appointment_time` (přesun termínu, #1601): nový čas a původní čas přesouvaného termínu (#1978). */
export const proposeAppointmentTime: StepReader = (input) => {
  const parts = timesOf(input.parts);

  return { ...previousTime(input, previousRole), sends: sendTimeTexts.move, ...(parts === undefined ? {} : { time: { parts, role: () => newTime } }) };
};
