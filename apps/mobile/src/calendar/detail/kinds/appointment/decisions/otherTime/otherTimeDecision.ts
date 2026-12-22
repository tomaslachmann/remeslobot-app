import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { calendarDetailTexts as texts } from '../../../../calendarDetailTexts';
import type { AppointmentDecision } from '../appointmentDecision';

/**
 * „Jiný čas“ (#608): totéž jako „Jiný čas“ na kartě žádosti o termín. Čas vybere Bára a dá ho řemeslníkovi na kartu
 * v rozhovoru (#1073); teprve její potvrzení provede na serveru `propose_appointment_time`. Termín se do té doby nemění.
 */
export const otherTimeDecision: AppointmentDecision = {
  option: 'propose',
  label: proposalTexts.appointmentRequest.propose,
  hint: texts.otherTime.hint,
  icon: 'clock',
  variant: 'outline',
  handedOver: texts.otherTime.handedOver,
  unseen: texts.otherTime.unseen,
  rejected: texts.otherTime.rejected,
};
