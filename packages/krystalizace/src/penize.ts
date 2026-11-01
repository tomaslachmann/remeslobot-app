// Celočíselná aritmetika náhledu. Peníze v haléřích, množství v tisícinách, žádné floaty.
// Zaokrouhlení half-up od nuly jako v ADR 0039. Závazné součty počítá server.

const TISIC = 1000n;

function vydel(citatel: bigint, jmenovatel: bigint): number {
  const podil = citatel / jmenovatel;
  const zbytek = citatel % jmenovatel;
  const absZbytek = zbytek < 0n ? -zbytek : zbytek;
  const vysledek = absZbytek * 2n >= jmenovatel ? podil + (citatel < 0n ? -1n : 1n) : podil;
  return Number(vysledek);
}

/** Součin dvou hodnot v tisícinách, výsledek v tisícinách. */
export function nasobTisiciny(a: number, b: number): number {
  return vydel(BigInt(Math.round(a)) * BigInt(Math.round(b)), TISIC);
}

/** Množství v tisícinách krát cena v haléřích, výsledek v haléřích. */
export function castkaHalere(tisiciny: number, cenaHalere: number): number {
  return vydel(BigInt(Math.round(tisiciny)) * BigInt(Math.round(cenaHalere)), TISIC);
}

/** Tisíciny koruny na haléře. */
export function naHalere(tisicinyKoruny: number): number {
  return vydel(BigInt(Math.round(tisicinyKoruny)), 10n);
}
