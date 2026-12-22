import type { components } from '@remeslobot/contracts';
import { cancelForTradesman } from './cancelForTradesman';
import { holdForCustomer } from './holdForCustomer';
import { proposeAppointmentTime } from './proposeAppointmentTime';
import { timeMessage } from './timeMessage';
import type { StepReader } from './appointmentStep';

/** Jméno kroku řetězu, jak ho vypisuje kontrakt z registru příkazů na serveru (#1979): překlep neprojde kontrolou typů. */
type ChainStepName = components['schemas']['ChainStepName'];

/**
 * Kroky řetězů termínu, kterým karta rozumí. Nový krok je nový modul a řádek tady; krok mimo registr
 * karta přeskočí. Hledá se obecným řetězcem: vstup příkazu je volný JSON a novější server může poslat krok mimo výčet.
 */
export const appointmentSteps: ReadonlyMap<string, StepReader> = new Map<ChainStepName, StepReader>([
  ['hold_for_customer', holdForCustomer],
  ['cancel_for_tradesman', cancelForTradesman],
  ['propose_appointment_time', proposeAppointmentTime],
  ['offered_time_message', timeMessage],
  ['ended_time_message', timeMessage],
]);
