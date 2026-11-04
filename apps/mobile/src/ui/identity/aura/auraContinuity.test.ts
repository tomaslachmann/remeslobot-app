import { expect, it } from 'vitest';
import { colors } from '../../theme';
import { hexAlpha, hexChannels } from '../../theme/colors/hex';
import { auraAt } from './auraAt';
import { auraSkyAt } from './auraSky';
import { skyColorAt } from './sky/mixSkies';

const minute = 60_000;

/**
 * Místa, ve kterých se obloha porovnává: všechny body všech oblohy. Mezi body je přechod
 * lineární, takže největší rozdíl dvou oblohy leží vždy v některém bodě.
 */
const places = [...new Set(Object.values(colors.aura).flatMap((sky) => sky.stops.map((stop) => stop.at)))];

/** Obloha v okamžiku jako složky s vynásobenou průhledností (0–255) ve všech místech. */
function look(instant: number): number[] {
  const sky = auraSkyAt(auraAt(new Date(instant)));

  return places.flatMap((place) => {
    const color = skyColorAt(sky, place);
    const alpha = hexAlpha(color);

    return [...hexChannels(color).map((channel) => channel * alpha), alpha * 255];
  });
}

/** Největší rozdíl jedné složky mezi dvěma pohledy. */
const difference = (first: number[], second: number[]) => Math.max(...first.map((value, index) => Math.abs(value - second[index])));

it('aura v Praze se celý rok mění plynule: sousední minuty se liší nejvýš o 3 z 255', { timeout: 30_000 }, () => {
  const start = Date.parse('2026-01-01T00:00:00+01:00');
  const end = Date.parse('2027-01-01T00:00:00+01:00');
  let previous = look(start);
  let worst = { instant: start, change: 0 };

  for (let instant = start + minute; instant <= end; instant += minute) {
    const current = look(instant);
    const change = difference(previous, current);

    if (change > worst.change) worst = { instant, change };
    previous = current;
  }

  expect(worst.change, `největší skok v ${new Date(worst.instant).toISOString()}`).toBeLessThanOrEqual(3);
});
