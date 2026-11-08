import { bulletLine } from './kinds/bullet/bulletLine';
import { dashedNumberLine } from './kinds/dashedNumber/dashedNumberLine';
import { numberedLine } from './kinds/numbered/numberedLine';
import type { LineKind } from './lineKind';

/**
 * Registr druhů řádku, první shoda vyhrává (pomlčka před číslem má přednost před odrážkou).
 * Nový druh je nový modul a záznam tady, převod se podle druhu nevětví.
 */
export const lineKinds: readonly LineKind[] = [dashedNumberLine, bulletLine, numberedLine];
