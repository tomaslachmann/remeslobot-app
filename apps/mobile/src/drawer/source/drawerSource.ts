import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';

export type Drawer = components['schemas']['DrawerResource'];
export type DrawerDay = components['schemas']['FoldedDayResource'];
export type DrawerSection = components['schemas']['DrawerSectionResource'];

/** Odkud se čte vstup do šuplíku. Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export type DrawerSource = {
  /** Dnešek firmy, poslední dny s věcmi od nejnovějšího a přihrádky v pevném pořadí. */
  readonly entry: () => Promise<Drawer>;
};

/** Klíč šuplíku v cache. Nese i uživatele: telefon může střídat účty (`null`, dokud přihlášený není). */
export const drawerKey = (userId: string | null, companyId: string) => ['drawer', userId, companyId];

/** Šuplík firmy `companyId` z API (#287). */
export function apiDrawerSource(api: ApiClient, companyId: string): DrawerSource {
  return {
    entry: () => answer(api.GET('/companies/{company}/drawer', { params: { path: { company: companyId } } })),
  };
}
