import { cancelForTradesman } from './cancelForTradesman';
import { holdForCustomer } from './holdForCustomer';
import { proposeAppointmentTime } from './proposeAppointmentTime';
import { timeMessage } from './timeMessage';
import type { StepReader } from './appointmentStep';

/**
 * Kroky řetězů termínu, kterým karta rozumí. Nový krok je nový modul a řádek tady; krok mimo registr
 * karta přeskočí.
 */
export const appointmentSteps = new Map<string, StepReader>([
  ['hold_for_customer', holdForCustomer],
  ['cancel_for_tradesman', cancelForTradesman],
  ['propose_appointment_time', proposeAppointmentTime],
  ['offered_time_message', timeMessage],
  ['ended_time_message', timeMessage],
]);
