import { expect, it } from 'vitest';
import { colors, gradientColorAt } from '../../theme';
import { hexAlpha, hexChannels } from '../../theme/colors/hex';
import { auraAt } from './auraAt';
import { auraPhases } from './auraPhases';
import { auraSkyAt } from './auraSky';
import { prague, sunTimes } from './sun/sunTimes';

const minute = 60_000;
const day = 86_400_000;

/**
 * Místa, ve kterých se obloha porovnává: všechny body všech oblohy. Mezi body je přechod
 * lineární, takže největší rozdíl dvou oblohy leží vždy v některém bodě.
 */
const places = [...new Set(Object.values(colors.aura).flatMap((sky) => sky.stops.map((stop) => stop.at)))];

/** Obloha v okamžiku jako složky s vynásobenou průhledností (0–255) ve všech místech. */
function look(instant: number): number[] {
  const { stops } = auraSkyAt(auraAt(new Date(instant)));

  return places.flatMap((place) => {
    const color = gradientColorAt(stops, place);
    const alpha = hexAlpha(color);

    return [...hexChannels(color).map((channel) => channel * alpha), alpha * 255];
  });
}

/** Největší rozdíl jedné složky mezi dvěma pohledy. */
const difference = (first: number[], second: number[]) => Math.max(...first.map((value, index) => Math.abs(value - second[index])));

/**
 * Okolí, kde se aura může zlomit: body fází (±3 min) a sluneční půlnoc (±20 min), kde výpočet
 * slunce přejde na další den; půlnoc výpočtu se od poledne + 12 h liší až o rovnici času.
 * Mimo ně se podíl prolínání mění lineárně s časem a smíchaná obloha je spojitá z konstrukce.
 */
function windows(sun: ReturnType<typeof sunTimes>): [number, number][] {
  const around = (instant: number, reach: number): [number, number] => [instant - reach * minute, instant + reach * minute];

  return [...auraPhases.map((phase) => around(phase.at(sun), 3)), around(sun.noon + day / 2, 20)];
}

it('aura v Praze se celý rok 2026 mění plynule: sousední minuty se liší nejvýš o 3 z 255', () => {
  const noon = Date.parse('2026-01-01T12:00:00+01:00');
  let worst = { instant: noon, change: 0 };

  for (let index = 0; index < 365; index += 1) {
    for (const [from, to] of windows(sunTimes(noon + index * day, prague))) {
      let previous = look(from);

      for (let instant = from + minute; instant <= to; instant += minute) {
        const current = look(instant);
        const change = difference(previous, current);

        if (change > worst.change) worst = { instant, change };
        previous = current;
      }
    }
  }

  expect(worst.change, `největší skok v ${new Date(worst.instant).toISOString()}`).toBeLessThanOrEqual(3);
});
