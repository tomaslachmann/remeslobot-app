import { bulletLine } from './kinds/bullet/bulletLine';
import { numberedLine } from './kinds/numbered/numberedLine';
import type { LineKind } from './lineKind';

/** Registr druhů řádku. Nový druh je nový modul a záznam tady, převod se podle druhu nevětví. */
export const lineKinds: readonly LineKind[] = [bulletLine, numberedLine];
