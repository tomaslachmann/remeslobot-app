import type { AuraSky } from './aura';
import { gradientColorAt } from './gradient';
import { mixHex } from './mix';
import { fillColor } from './roles';

/**
 * Obloha aury v podílu `mix` (0–1) cesty od `from` k `to`: obě oblohy převzorkované na stejná
 * místa bodů a barvy smíchané. Je to jedna obloha, takže na hranici fáze (`mix` 1 → další fáze
 * s 0) nic neposkočí, ani v průhledné spodní části.
 */
export function mixSkies(from: AuraSky, to: AuraSky, mix: number): AuraSky {
  const places = [...new Set([...from.stops, ...to.stops].map((stop) => stop.at))].sort((first, second) => first - second);

  return {
    stops: places.map((at) => ({ at, color: fillColor(mixHex(gradientColorAt(from.stops, at), gradientColorAt(to.stops, at), mix)) })),
  };
}
