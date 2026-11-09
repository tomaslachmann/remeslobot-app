import { isNetworkFailure } from '@/api/rejection';

/**
 * Říká tenhle neúspěch lišta „nejsi online“? Jen síťová chyba nad daty, která už jsou vidět, a jen
 * když lišta svítí: jinak by o něm nikdo neřekl nic. Obrazovka o něm pak mlčí (ADR 0043).
 */
export const coveredByOfflineBar = (online: boolean, failure: unknown, dataVisible: boolean): boolean => !online && dataVisible && isNetworkFailure(failure);
