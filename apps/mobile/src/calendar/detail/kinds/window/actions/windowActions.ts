import type { DetailDecision, DetailNotice } from '../../../DetailSheet';
import type { WindowData } from '../windowContent';
import { useLeaveFree } from './leaveFree/useLeaveFree';
import { useOffer } from './offer/useOffer';

/** Co akce nad volným oknem dostane; `data` jsou `null`, dokud se detail nenačetl. */
export type WindowActionContext = { readonly companyId: string; readonly data: WindowData | null };

/**
 * Akce v detailu volného okna: hook, který vrátí tlačítko rozhodnutí (`null`, když se u tohohle okna nenabízí) a větu,
 * jak poslední pokus dopadl (`info`, že je zapsáno, `warning`, proč neprošel). Nová akce = nový modul a záznam ve `windowActions`.
 */
export type WindowAction = (context: WindowActionContext) => { readonly decision: DetailDecision | null; readonly notice: DetailNotice | null };

/** Registr akcí detailu volného okna v pořadí tlačítek; obrazovka se podle akce nevětví. Seznam je neměnný, hooky se volají pokaždé všechny. */
export const windowActions: readonly WindowAction[] = [useOffer, useLeaveFree];
