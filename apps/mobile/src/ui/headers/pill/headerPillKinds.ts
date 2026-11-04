import type { HeaderPillKind } from './headerPillKind';
import { backPill } from './kinds/back/backPill';
import { baraPill } from './kinds/bara/baraPill';
import { drawerPill } from './kinds/drawer/drawerPill';

/**
 * Registr pilulek hlavičky (návrh „Vstup a hlavička“, „Hlavička stránky“, 17a): Zpět, Šuplík
 * a Bára v místnosti. Nový druh = nový modul a záznam tady, pilulka se podle druhu nevětví.
 */
export const headerPillKinds = {
  back: backPill,
  drawer: drawerPill,
  bara: baraPill,
} as const satisfies Record<string, HeaderPillKind>;

export type HeaderPillKindName = keyof typeof headerPillKinds;
