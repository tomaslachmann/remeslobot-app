import type { TextColor } from './roles';

/**
 * Styl barvy textu (popisek, ikona, indikátor) z registru vzhledu. Parametr je `TextColor`,
 * takže výplň, okraj ani vypnutý text sem neprojde typovou kontrolou; test zdrojáků proto
 * mimo tuhle funkci pustí u `color` jen `colors.text.*`.
 */
export function textColorStyle(color: TextColor): { readonly color: TextColor } {
  return { color };
}

/** Barva nápovědy v poli (`placeholderTextColor`) z registru vzhledu; jen `TextColor`. */
export function placeholderColorProps(color: TextColor): { readonly placeholderTextColor: TextColor } {
  return { placeholderTextColor: color };
}
