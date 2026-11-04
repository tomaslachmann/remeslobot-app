import { expect, it } from 'vitest';
import { prague, sunTimes } from './sunTimes';

/** Minuty mezi vypočteným a známým okamžikem. */
const minutesApart = (computed: number, known: string) => Math.abs(computed - Date.parse(known)) / 60_000;

/**
 * Známé časy východu a západu slunce v Praze z tabulky NOAA Solar Calculator (50.0875 N,
 * 14.4213 E, Europe/Prague), zaokrouhlené na minuty. Výpočet má sedět do tří minut.
 * https://gml.noaa.gov/grad/solcalc/table.php?lat=50.0875&lon=14.4213&year=2026
 */
it.each([
  ['zimní slunovrat', '2026-12-21T12:00:00+01:00', '2026-12-21T07:59:00+01:00', '2026-12-21T16:02:00+01:00'],
  ['jarní rovnodennost', '2026-03-20T12:00:00+01:00', '2026-03-20T06:05:00+01:00', '2026-03-20T18:15:00+01:00'],
  ['letní slunovrat', '2026-06-21T12:00:00+02:00', '2026-06-21T04:52:00+02:00', '2026-06-21T21:16:00+02:00'],
])('%s v Praze: východ a západ na pár minut přesně', (_name, day, sunrise, sunset) => {
  const times = sunTimes(Date.parse(day), prague);

  expect(minutesApart(times.sunrise, sunrise)).toBeLessThan(3);
  expect(minutesApart(times.sunset, sunset)).toBeLessThan(3);
});

it('den patří k nejbližšímu poledni: časně ráno i pozdě večer dají tentýž den', () => {
  const morning = sunTimes(Date.parse('2026-11-04T00:30:00+01:00'), prague);
  const evening = sunTimes(Date.parse('2026-11-04T23:30:00+01:00'), prague);

  expect(morning).toEqual(evening);
  expect(minutesApart(morning.sunrise, '2026-11-04T06:57:00+01:00')).toBeLessThan(3);
  expect(minutesApart(morning.sunset, '2026-11-04T16:34:00+01:00')).toBeLessThan(3);
});
