import type { AuraSky } from '../../../theme';
import { mixHex } from '../../../theme/colors/mix';
import { fillColor } from '../../../theme/colors/roles';

/** Barva oblohy v místě `position` (0–1 od horního okraje): přechod mezi sousedními body. */
export function skyColorAt(sky: AuraSky, position: number): string {
  const { stops } = sky;
  const next = stops.findIndex((stop) => stop.at >= position);

  if (next <= 0) {
    return stops[next < 0 ? stops.length - 1 : 0].color;
  }
  const [from, to] = [stops[next - 1], stops[next]];

  return mixHex(from.color, to.color, (position - from.at) / (to.at - from.at));
}

/**
 * Obloha v podílu `mix` (0–1) cesty od `from` k `to`: obě oblohy převzorkované na stejná místa
 * bodů a barvy smíchané. Je to jedna obloha, takže na hranici fáze (`mix` 1 → další fáze s 0)
 * nic neposkočí, ani v průhledné spodní části.
 */
export function mixSkies(from: AuraSky, to: AuraSky, mix: number): AuraSky {
  const places = [...new Set([...from.stops, ...to.stops].map((stop) => stop.at))].sort((first, second) => first - second);

  return {
    stops: places
      .map((at) => [at, fillColor(mixHex(skyColorAt(from, at), skyColorAt(to, at), mix))] as const)
      .map(([at, color]) => ({ at, color })),
  };
}
