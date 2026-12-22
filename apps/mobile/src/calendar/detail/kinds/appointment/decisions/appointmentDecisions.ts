import type { AppointmentDecision } from './appointmentDecision';
import { confirmDecision } from './confirm/confirmDecision';

/**
 * Registr rozhodnutí v detailu termínu v pořadí tlačítek. Nové rozhodnutí = nový modul a řádek tady; čtení karty,
 * odeslání ani detail se podle něj nevětví. TODO(#608): „Jiný čas“ (možnost `propose`).
 */
export const appointmentDecisions: readonly AppointmentDecision[] = [confirmDecision];
