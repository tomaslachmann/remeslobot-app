import { bulletLine } from './kinds/bullet/bulletLine.ts';
import { dashedNumberLine } from './kinds/dashedNumber/dashedNumberLine.ts';
import { numberedLine } from './kinds/numbered/numberedLine.ts';
import type { LineKind } from './lineKind.ts';

/**
 * Registr druhů řádku, první shoda vyhrává (pomlčka před číslem má přednost před odrážkou).
 * Nový druh je nový modul a záznam tady, převod se podle druhu nevětví.
 */
export const lineKinds: readonly LineKind[] = [dashedNumberLine, bulletLine, numberedLine];
