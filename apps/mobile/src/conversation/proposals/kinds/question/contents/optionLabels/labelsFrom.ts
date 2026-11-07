/**
 * Popisky možností otázky z dvojic možnost → popisek. Možnost, kterou aplikace nezná (novější
 * server), popisek nemá a neukáže se; hledá se jen ve vlastních klíčích, ne v prototypu objektu.
 */
export function labelsFrom(pairs: Readonly<Record<string, string>>): (option: string) => string | undefined {
  const labels = new Map(Object.entries(pairs));

  return (option) => labels.get(option);
}
