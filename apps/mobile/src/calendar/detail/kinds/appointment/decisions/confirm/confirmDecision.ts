import { calendarDetailTexts as texts } from '../../../../calendarDetailTexts';
import type { AppointmentDecision } from '../appointmentDecision';

/** „Potvrdit termín“ (#607): totéž jako „Potvrdit“ na kartě žádosti o termín, server provede `confirm_appointment`. */
export const confirmDecision: AppointmentDecision = {
  option: 'confirm',
  label: texts.confirm.label,
  hint: texts.confirm.hint,
  icon: 'check',
  variant: 'primary',
  handedOver: null,
  unseen: texts.confirm.unseen,
  rejected: texts.confirm.rejected,
};
