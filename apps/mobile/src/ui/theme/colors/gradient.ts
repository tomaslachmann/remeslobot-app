import { mixHex } from './mix';

/** Bod přechodu: barva (`#rrggbb` nebo `#rrggbbaa`) a místo 0–1. */
export type GradientStop = { readonly color: string; readonly at: number };

/**
 * Barva lineárního přechodu v místě `position` (0–1): přechod mezi sousedními body, mimo body
 * krajní barva. Body jsou seřazené podle místa. Sdílí ho aura (body oblohy) i kuželový přechod
 * koule (barvy rovnoměrně dokola, první znovu na konci).
 */
export function gradientColorAt(stops: readonly GradientStop[], position: number): string {
  const next = stops.findIndex((stop) => stop.at >= position);

  if (next <= 0) {
    return stops[next < 0 ? stops.length - 1 : 0].color;
  }
  const [from, to] = [stops[next - 1], stops[next]];

  return mixHex(from.color, to.color, (position - from.at) / (to.at - from.at));
}
