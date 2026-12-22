import type { ComponentType } from 'react';

/** Parametry trasy (`useLocalSearchParams`): texty, nebo chybí. */
export type DetailParams = Readonly<Record<string, string | string[] | undefined>>;

/** Co určuje, který detail se otevírá, podle druhu: ID termínu, nebo časy okna s posunem pásma. */
export type DetailTargets = {
  readonly appointment: { readonly id: string };
  readonly window: { readonly starts_at: string; readonly ends_at: string };
};

export type DetailKind = keyof DetailTargets;

/** Co se v kalendáři otevírá: druh a údaje, které ho určují. */
export type DetailRequest = { [Kind in DetailKind]: { readonly kind: Kind } & DetailTargets[Kind] }[DetailKind];

/**
 * Modul druhu detailu (termín, volné okno): jak se z trasy pozná, co se otevírá (`targetOf`), jak se to do trasy
 * zapíše (`params`) a obrazovka nad tím (`Detail`: čtení ze serveru a obsah karty). Nový druh = nový modul
 * a záznam v `detailKinds`, rozhovor ani trasa se podle druhu nevětví.
 */
export type DetailModule<Target extends object> = {
  readonly params: (target: Target) => Record<string, string>;
  /** Co trasa otevírá; `null`, když parametry nejsou použitelné (ručně psaná adresa). */
  readonly targetOf: (params: DetailParams) => Target | null;
  readonly Detail: ComponentType<{ readonly companyId: string; readonly target: Target; readonly onClose: () => void }>;
};

/** Jediná hodnota parametru trasy, nebo `undefined`. */
export const paramOf = (params: DetailParams, name: string): string | undefined => {
  const value = params[name];

  return typeof value === 'string' && value !== '' ? value : undefined;
};
