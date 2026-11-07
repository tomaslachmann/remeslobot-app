/** Texty bloků kalendáře a návštěv v rozhovoru na jednom místě (návrh 7f). */
export const blockTexts = {
  emptyDay: 'Nic v kalendáři',
  emptyWeek: 'Celý týden volno',
  noWindows: 'Žádné volné okno',
  /** Části kalendáře, které Bára zatím nevidí (`unknown` v bloku volna, #79, #80). */
  unknownSources: { busy_time: 'soukromé obsazení', absence: 'nepřítomnosti' } as Record<string, string>,
  unknown: (sources: readonly string[]) => `Nevidím ${sources.join(' ani ')}, volno ověř.`,
  freeDay: 'volno',
  /** Počet návštěv („1 návštěva“, „2 návštěvy“, „5 návštěv“). */
  visits: (count: number) => `${count} ${count === 1 ? 'návštěva' : count >= 2 && count <= 4 ? 'návštěvy' : 'návštěv'}`,
  noVisits: 'Zatím žádná návštěva',
  /** Druh termínu (`kind`) slovem. */
  kinds: { survey: 'zaměření', work: 'práce' } as Record<string, string>,
};
