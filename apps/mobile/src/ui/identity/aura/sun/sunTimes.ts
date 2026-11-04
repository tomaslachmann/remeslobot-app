/** Místo na Zemi ve stupních: šířka kladná na sever, délka kladná na východ. */
export type Place = { readonly latitude: number; readonly longitude: number };

/** Praha (Staroměstské náměstí); aura má barvu oblohy v Praze (návrh 8c). */
export const prague: Place = { latitude: 50.0875, longitude: 14.4213 };

/** Východ, poledne a západ slunce jako okamžiky (milisekundy od 1. 1. 1970 UTC). */
export type SunTimes = { readonly sunrise: number; readonly noon: number; readonly sunset: number };

const rad = Math.PI / 180;
const dayMs = 86_400_000;
const julian1970 = 2_440_588;
const julian2000 = 2_451_545;
/** Sklon zemské osy. */
const obliquity = rad * 23.4397;
/** Výška středu slunce při východu a západu: lom světla a poloměr slunečního disku. */
const horizon = rad * -0.833;
const transitOffset = 0.0009;

/**
 * Východ, poledne a západ slunce v den, do kterého patří okamžik `at` (nejbližší sluneční
 * poledne). Astronomický výpočet podle NOAA a knihovny SunCalc (V. Agafonkin, BSD), přesný
 * na minuty. Za polárním kruhem by v létě ani v zimě neplatil; Praha tam neleží.
 * https://github.com/mourner/suncalc · https://gml.noaa.gov/grad/solcalc/calcdetails.html
 */
export function sunTimes(at: number, place: Place): SunTimes {
  const west = rad * -place.longitude;
  const latitude = rad * place.latitude;
  const days = at / dayMs - 0.5 + julian1970 - julian2000;
  const cycle = Math.round(days - transitOffset - west / (2 * Math.PI));
  const approximateNoon = transitOffset + west / (2 * Math.PI) + cycle;
  const anomaly = rad * (357.5291 + 0.98560028 * approximateNoon);
  const center = rad * (1.9148 * Math.sin(anomaly) + 0.02 * Math.sin(2 * anomaly) + 0.0003 * Math.sin(3 * anomaly));
  const longitude = anomaly + center + rad * 102.9372 + Math.PI;
  const declination = Math.asin(Math.sin(longitude) * Math.sin(obliquity));
  const transit = (approximate: number) => julian2000 + approximate + 0.0053 * Math.sin(anomaly) - 0.0069 * Math.sin(2 * longitude);
  const hourAngle = Math.acos((Math.sin(horizon) - Math.sin(latitude) * Math.sin(declination)) / (Math.cos(latitude) * Math.cos(declination)));
  const noon = transit(approximateNoon);
  const sunset = transit(transitOffset + (hourAngle + west) / (2 * Math.PI) + cycle);

  return { sunrise: fromJulian(noon - (sunset - noon)), noon: fromJulian(noon), sunset: fromJulian(sunset) };
}

function fromJulian(julian: number): number {
  return (julian + 0.5 - julian1970) * dayMs;
}
