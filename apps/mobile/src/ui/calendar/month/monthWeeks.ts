const DAYS_IN_WEEK = 7;

/**
 * Dny měsíce po týdnech od pondělí: každý týden má sedm míst, prázdná místa před prvním dnem
 * a za posledním jsou `null`. Řádky se skládají tady, ne zalomením: procentní šířka se v Yoze
 * zaokrouhlí a na některých šířkách displeje se vejde jen šest sloupců.
 */
export function monthWeeks<Day>(leadingBlanks: number, days: readonly Day[]): readonly (readonly (Day | null)[])[] {
  const placed = [...Array.from({ length: leadingBlanks }, () => null), ...days];
  const cells = [...placed, ...Array.from({ length: (DAYS_IN_WEEK - (placed.length % DAYS_IN_WEEK)) % DAYS_IN_WEEK }, () => null)];

  return Array.from({ length: cells.length / DAYS_IN_WEEK }, (_, week) => cells.slice(week * DAYS_IN_WEEK, (week + 1) * DAYS_IN_WEEK));
}
