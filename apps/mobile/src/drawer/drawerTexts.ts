/**
 * Texty šuplíku na jednom místě. Nadpisy, „Otevřít celý šuplík“, „Zpět k Báře“, věta pod nadpisem
 * a názvy přihrádek jsou z návrhu (10a, 10b). Prázdný stav bez dnů, „Zkusit znovu“ a popisek
 * načítání návrh nekreslí, jsou to volby agenta k #878.
 *
 * Prázdné stavy přihrádek (`sections.*.empty`) říká Bára: co tu zatím není a jak se to naplní.
 * Z návrhu je jen Ceník („Prázdný stav“), ostatní jsou návrh agenta k #890 a čekají na schválení
 * zakladatele ve Storybooku před sloučením #879. Dny říkají totéž co vstup bez dnů.
 *
 * TODO(#457): tvary jména parťáka („k Báře“, „Co udělala Bára“) z API; zatím výchozí „Bára“.
 * Se jménem jde i rod: „udělala“ v názvu přihrádky a „neudělala“, „udělala“ v prázdném stavu
 * `stepLog` jsou v ženském rodě jen kvůli výchozímu jménu.
 */
const noDays = { title: 'Zatím tu žádný den není', message: 'Jakmile spolu něco vyřídíme, najdeš tu každý den na jednom řádku.' };

export const drawerTexts = {
  title: 'Šuplík',
  recentDays: 'Poslední dny',
  openWhole: 'Otevřít celý šuplík',
  back: 'Zpět k Báře',
  lead: 'Všechno, co se stalo. Mění se jen tím, co uděláš ty.',
  retry: 'Zkusit znovu',
  loading: 'Načítám šuplík',
  noDays,
  sections: {
    people: {
      title: 'Lidé',
      empty: { title: 'Zatím tu nikdo není', message: 'Řekni mi, pro koho děláš, nebo počkej, až se někdo ozve. Každého si sem zapíšu.' },
    },
    jobs: {
      title: 'Zakázky',
      empty: { title: 'Zatím tu žádná zakázka není', message: 'Řekni mi, na čem děláš nebo co tě čeká, a založím ji.' },
    },
    documents: {
      title: 'Doklady',
      empty: { title: 'Zatím tu žádný doklad není', message: 'Řekni mi, komu a za co chceš nabídku nebo fakturu, a připravím ti ji ke schválení.' },
    },
    money: {
      title: 'Peníze',
      empty: { title: 'Zatím tu žádné peníze nejsou', message: 'Až pošleme první fakturu, uvidíš tu, kdo zaplatil a kdo ti ještě dluží.' },
    },
    days: { title: 'Dny', empty: noDays },
    notebook: {
      title: 'Zápisník',
      empty: { title: 'Zápisník je zatím prázdný', message: 'Řekni mi, co si mám zapamatovat nebo co ti mám připomenout, a zapíšu to sem.' },
    },
    priceList: {
      title: 'Ceník',
      empty: { title: 'Ceník je zatím prázdný', message: 'Řekni mi cenu, až ji budeš potřebovat, nebo mi vyfoť starou fakturu.' },
    },
    agreements: {
      title: 'Dohody',
      empty: { title: 'Zatím jsme se na ničem nedohodli', message: 'Řekni mi, jak to chceš dělat, třeba komu nemám psát. Zopakuju ti to, a až kývneš, budu se toho držet.' },
    },
    stepLog: {
      title: 'Co udělala Bára',
      empty: { title: 'Zatím jsem nic neudělala', message: 'Každý můj krok se zapíše sem, i s tím, proč jsem ho udělala a jestli jde vrátit.' },
    },
  },
} as const;
