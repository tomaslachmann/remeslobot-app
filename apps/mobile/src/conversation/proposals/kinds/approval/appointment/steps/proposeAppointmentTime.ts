import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { timesOf, type StepReader } from './appointmentStep';

const { newTime } = proposalTexts.appointment;

/**
 * `propose_appointment_time` (přesun termínu, #1601): nový čas. Starý čas krok nenese (kontrakt ho neposílá).
 * TODO(#1978): starý čas přesunu, až ho server pošle.
 */
export const proposeAppointmentTime: StepReader = (input) => {
  const parts = timesOf(input.parts);

  return parts === undefined ? {} : { time: { parts, role: () => newTime } };
};
