import type { IconName } from '../../icon/icons';
import { colors, type ColorPair } from '../../theme';

/** Kategorie dlaždice: ikona a barva podkladu s ikonou. */
export type CategoryKind = { readonly icon: IconName; readonly look: ColorPair };

/**
 * Registr kategorií dlaždice v řádku seznamu (návrh „Dlaždice · kategorie“): zakázka, doklad,
 * peníze, termín, lidé, připomínka a systém. Nová kategorie = nový záznam a barva v tokenech;
 * dlaždice se podle kategorie nevětví.
 */
export const categoryKinds = {
  job: { icon: 'hammer', look: colors.category.job },
  document: { icon: 'receipt', look: colors.category.document },
  money: { icon: 'coins', look: colors.category.money },
  appointment: { icon: 'calendar', look: colors.category.appointment },
  people: { icon: 'users', look: colors.category.people },
  reminder: { icon: 'bell', look: colors.category.reminder },
  system: { icon: 'gear', look: colors.category.system },
} as const satisfies Record<string, CategoryKind>;

export type CategoryName = keyof typeof categoryKinds;
