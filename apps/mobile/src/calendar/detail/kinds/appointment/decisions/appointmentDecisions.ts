import type { AppointmentDecision } from './appointmentDecision';
import { confirmDecision } from './confirm/confirmDecision';
import { otherTimeDecision } from './otherTime/otherTimeDecision';

/**
 * Registr rozhodnutí v detailu termínu v pořadí tlačítek. Nové rozhodnutí = nový modul a řádek tady; čtení karty,
 * odeslání ani detail se podle něj nevětví.
 */
export const appointmentDecisions: readonly AppointmentDecision[] = [confirmDecision, otherTimeDecision];
