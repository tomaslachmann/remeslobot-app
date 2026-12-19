import type { components } from '@remeslobot/contracts';
import { roomTexts } from '@/room/roomTexts';
import { countForm } from '@/text/countForm';
import { moneyTexts } from './sections/money/moneyTexts';
import { notebookTexts } from './sections/notebook/notebookTexts';
import { stepLogTexts } from './sections/stepLog/stepLogTexts';

/**
 * Texty šuplíku na jednom místě. Nadpisy, „Otevřít celý šuplík“, „Zpět k Báře“, věta pod nadpisem
 * a názvy přihrádek jsou z návrhu (10a, 10b). Prázdný stav bez dnů, „Zkusit znovu“ a popisek
 * načítání návrh nekreslí, jsou to volby agenta k #878. Pilulka zpět v přihrádce nese podle návrhu 11
 * jen „Šuplík“ (`title`); čtečce řekne `backToDrawer`, kam vede (volba agenta k #879, schválená
 * zakladatelem 10. 11. 2026).
 *
 * Prázdné stavy přihrádek (`sections.*.empty`) říká Bára: co tu zatím není a jak se to naplní.
 * Z návrhu je jen Ceník („Prázdný stav“), ostatní jsou návrh agenta k #890, který zakladatel
 * schválil 10. 11. 2026 (#879). Dny říkají totéž co vstup bez dnů.
 *
 * Zakázky (`jobs`, #913): „Rozdělané / Hotové“ s počtem („Rozdělané · 3“, #929) a „3 rozdělané“ na
 * dlaždici jsou z návrhu (11c, 10b), slova stavu podle CONTEXT (Stav zakázky). Popisek přepínače
 * pro čtečku, dlaždice bez rozdělaných, prázdný stav hotových, „Ukázat další“ a věta o nenačtené
 * další stránce v návrhu nejsou, jsou to volby agenta k #913.
 *
 * Hledání (`search`, `sections.*.searching`, #849): „Hledám v Dokladech…“ je z návrhu (12a). Věty
 * ostatních přihrádek, „Hledám v šuplíku…“ pro otázku mimo přihrádku, kterou aplikace zná, a popisek
 * načítání jsou volby agenta k #849. Větu skládá aplikace celou, název přihrádky se neskloňuje
 * kódem. Že nic nenašla („V šuplíku nic takového není.“, 12b), říká Bára sama, v aplikaci ta věta není.
 *
 * Lidé (`people`, #288): „Lidé“ a „24 lidí“ na dlaždici jsou z návrhu (10b), přepínač Zákazníci /
 * Ostatní z vize (5.7) a `docs/vize/ui-chybi.md` (A7), příklad „Liška je kolega, truhlář“ z návrhu 29f.
 * Popisek přepínače pro čtečku, počet v přepínači („Zákazníci · 24“ jako u zakázek), prázdný stav
 * ostatních, „Ukázat další“, věta o nenačtené další stránce a popisek načítání jsou volby agenta k #288.
 * V detailu člověka (`people.detail`) jsou „Kapitoly“, „Co si pamatuju“, „Do místnosti“, „od 2024“
 * a „z hovoru“ z návrhu (11b, rozhodnutí zakladatele 4. 11. 2026 k nadpisu); ostatní slova původu
 * paměti, prázdný stav paměti, popisky načítání a pilulky pro čtečku jsou volby agenta k #288.
 *
 * Řádek zakázky (#950, návrh 11c): „Navrženo“, „2. den ze 3 · zítra 7:30“ a „nabídka 22. 10. · bez
 * odpovědi“ jsou z návrhu, „Čeká na Novákovou“ z rozhodnutí zakladatele (#949). „Čeká na zákazníka“,
 * „dnes“ a počet dnů před prvním dnem práce návrh nekreslí, jsou to volby agenta k #950.
 *
 * Paměť (`memories`, #285): „Co si pamatuju“ s větou a původem pod ní je z návrhu (11b) a platí
 * v detailu člověka i zakázky. „řekl jsi“ a „řekl Pavel“ u věty, kterou Báře někdo z firmy řekl,
 * a „už neplatí“ u prošlé paměti jsou rozhodnutí zakladatele 11. 11. 2026; „platí do 15. 11.“ je
 * volba agenta k #285 podle řádku paměti ve výpisu Šuplíku. „řekla jsi“ a „řekla Jana“ podle rodu
 * účtu, bez něj dosavadní „řekl“, jsou rozhodnutí zakladatele 11. 11. 2026 (#992).
 *
 * Detail zakázky (`jobs.detail`, #914): „Kroky“ a „Do místnosti“ jsou z návrhu (25b), „od 29. 10.“
 * také. Popisek pilulky zpět pro čtečku, popisek načítání, slovo kroku „Návštěva“ a řádek
 * o starších návštěvách návrh nekreslí, jsou to volby agenta k #914.
 *
 * Dny (`days`, #290, návrh 10b, 11e): „Dny“ a prázdný stav jsou z návrhu a ze vstupu do šuplíku. Dlaždice
 * „12 dnů“ (návrh říká „od března“, ale server posílá počet), popisek načítání a věta o nenačtené další
 * stránce jsou volby agenta k #290. Detail dne (`days.detail`, návrh 25a): datum slovy v nadpisu a
 * řádek „11 věcí · 2 zastávky“ jsou z návrhu; „Zpět na dny“, popisek načítání, prázdný den a slova kroků
 * („Bára udělala“) jsou volby agenta k #290, věty kroků z návrhu („Faktura vystavena“) v datech nejsou.
 *
 * Co udělala Bára (`stepLog`, #291), Peníze (`money`, #1526) a Zápisník (`notebook`, #1585) mají texty ve vlastním souboru přihrádky (`stepLogTexts`, `moneyTexts`, `notebookTexts`).
 *
 * TODO(#457): tvary jména parťáka („k Báře“, „Co udělala Bára“) z API; zatím výchozí „Bára“.
 * Se jménem jde i rod: „udělala“ v názvu přihrádky `stepLog` je v ženském rodě jen kvůli
 * výchozímu jménu, stejně jako „udělala“ ve větě hledání téže přihrádky a slova kroků v `stepLog`.
 */
const noDays = { title: 'Zatím tu žádný den není', message: 'Jakmile spolu něco vyřídíme, najdeš tu každý den na jednom řádku.' };

/** Řádek o starších záznamech, které server neposlal („+ 3 starší“). */
const older = (count: number) => `+ ${count} ${count >= 5 ? 'starších' : 'starší'}`;

/** Kdo z firmy to Báře řekl, v mužském rodě; stejně se mluví o účtu, který rod nemá. */
const saidByHim = { you: 'řekl jsi', colleague: (name: string) => `řekl ${name}` };

/** Paměť Báry pod větou, stejná v detailu člověka i zakázky (`MemorySection`). */
const memories = {
  title: 'Co si pamatuju',
  loading: 'Načítám, co si pamatuju',
  moreFailed: 'Další věci, které si pamatuju, se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
  /** Odkud to Bára ví (`origin` řádku paměti); původ, který aplikace nezná, slovo nemá. */
  origin: { said: 'z hovoru', observed: 'můj postřeh', onboarding: 'ze seznámení', from_customer: 'od zákazníka' } satisfies Record<components['schemas']['MemoryOrigin'], string>,
  /**
   * Kdo to Báře řekl, u původu, kde na tom záleží, místo slova původu („řekl Pavel“), v rodě účtu
   * autora (`unknown`, když ho účet nemá); jméno je z účtu, neskloňuje se.
   */
  toldBy: {
    said: { female: { you: 'řekla jsi', colleague: (name: string) => `řekla ${name}` }, male: saidByHim, unknown: saidByHim },
  } satisfies Partial<Record<components['schemas']['MemoryOrigin'], Record<components['schemas']['AccountGender'] | 'unknown', unknown>>>,
  /** Dokdy paměť platí („platí do 15. 11.“), nebo že už neplatí. */
  validUntil: (day: string) => `platí do ${day}`,
  lapsed: 'už neplatí',
  /** Prázdný stav, když detail nemá vlastní (člověk má); zakázka s prázdnou pamětí oddíl neukáže vůbec. */
  empty: { title: 'Zatím si nic nepamatuju', message: 'Zatím mi k tomu nikdo nic neřekl.' },
};

/** Volba přepínače s počtem záznamů v pohledu („Rozdělané · 3“, „Zákazníci · 24“); bez počtu jen název. */
const counted = (label: string, count: number | null) => (count === null ? label : `${label} · ${count}`);

export const drawerTexts = {
  title: 'Šuplík',
  memories,
  recentDays: 'Poslední dny',
  openWhole: 'Otevřít celý šuplík',
  back: 'Zpět k Báře',
  backToDrawer: 'Zpět do šuplíku',
  lead: 'Všechno, co se stalo. Mění se jen tím, co uděláš ty.',
  retry: 'Zkusit znovu',
  /** Tlačítko pod seznamem záznamů, které načte další stránku. */
  more: 'Ukázat další',
  loading: 'Načítám šuplík',
  noDays,
  counted,
  records: {
    // Pilulka zpět z detailu záznamu otevřeného odjinud než ze své přihrádky: z výsledku hledání (#934, vrací na
    // odpověď Báry) nebo z přihrádky Peníze (#1526).
    backFrom: {
      search: { label: 'Zpět na hledání', title: 'Hledání' },
      money: { label: 'Zpět na peníze', title: 'Peníze' },
    },
  },
  search: {
    assistantName: roomTexts.assistantName,
    searching: 'Hledám v šuplíku…',
    loading: 'Načítám hledání',
    cancelled: 'Hledání zrušeno.',
  },
  jobs: {
    toggle: 'Které zakázky chceš vidět',
    open: 'Rozdělané',
    closed: 'Hotové',
    emptyClosed: { title: 'Zatím tu žádná hotová zakázka není', message: 'Až některou zakázku uzavřeme, najdeš ji tady, i tu, která nedopadla.' },
    moreFailed: 'Další zakázky se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
    loading: 'Načítám zakázky',
    tile: (count: number) => countForm(count, { zero: 'žádná rozdělaná', one: 'rozdělaná', few: 'rozdělané', many: 'rozdělaných' }),
    /** Slovo ke stavu zakázky (`JobStatus` z kontraktu). */
    status: {
      enquiry: 'Poptávka',
      quoted: 'Nabídnuto',
      agreed: 'Domluveno',
      in_progress: 'Probíhá',
      completed: 'Dokončeno',
      lost: 'Ztraceno',
      cancelled: 'Zrušeno',
    } satisfies Record<components['schemas']['JobStatus'], string>,
    /**
     * Věta stavu (`job.sentence` z kontraktu, #949): na kom nebo na čem zakázka stojí. „Čeká na
     * tebe“ je slovo odznaku z registru odznaků; „Čeká na Novákovou“ je 4. pád krátkého jména,
     * jak ho dodal model, bez něj „Čeká na zákazníka“ (zakladatel 10. 11. 2026).
     */
    sentence: {
      proposed: 'Navrženo',
      waitingOnCustomer: (accusative: string | null) => (accusative === null ? 'Čeká na zákazníka' : `Čeká na ${accusative}`),
    },
    /** Průběh rozdělané práce („2. den ze 3 · zítra 7:30“, návrh 11c); dokud žádný den nezačal, jen kolik dnů práce bude („3 dny“). */
    progress: {
      day: (day: number, days: number) => `${day}. den ze ${days}`,
      notStarted: (days: number) => countForm(days, { zero: 'žádný den', one: 'den', few: 'dny', many: 'dnů' }),
      /** Kdy se pokračuje, podle dnů od dneška firmy; další dny zkratkou dne a datem („čt 12. 11.“). */
      relativeDays: ['dnes', 'zítra'],
      at: (day: string, clock: string) => `${day} ${clock}`,
    },
    /** Ztlumená nabídka, na kterou zákazník 14 dní nenapsal („nabídka 22. 10. · bez odpovědi“, návrh 11c). */
    muted: { quoted: (date: string) => `nabídka ${date}`, unanswered: 'bez odpovědi' },
    detail: {
      back: 'Zpět na zakázky',
      loading: 'Načítám zakázku',
      since: (date: string) => `od ${date}`,
      steps: 'Kroky',
      visit: 'Návštěva',
      olderVisits: older,
      openRoom: 'Do místnosti',
      // Sedmý pád krátkého jména, jak ho dodal model; aplikace ho ze jména neodvozuje (ADR 0041).
      openRoomWith: (instrumental: string) => `Do místnosti s ${instrumental}`,
    },
  },
  days: {
    moreFailed: 'Další dny se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
    loading: 'Načítám dny',
    tile: (count: number) => countForm(count, { zero: 'zatím žádný', one: 'den', few: 'dny', many: 'dnů' }),
    detail: {
      back: 'Zpět na dny',
      loading: 'Načítám den',
      things: (count: number) => countForm(count, { zero: 'žádná věc', one: 'věc', few: 'věci', many: 'věcí' }),
      stops: (count: number) => countForm(count, { zero: 'žádná zastávka', one: 'zastávka', few: 'zastávky', many: 'zastávek' }),
      empty: { title: 'Na ose dne zatím nic není', message: 'Zastávka ani krok Báry z tohohle dne tu zatím nejsou.' },
      /** Co udělala Bára (`kind` kroku z deníku); co přesně krok byl, řekne až přihrádka Co udělala Bára (#291). */
      step: { did: 'Bára udělala', proposed: 'Bára navrhla', discarded: 'Bára zahodila' } satisfies Record<components['schemas']['StepKind'], string>,
    },
  },
  priceList: {
    moreFailed: 'Další položky se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
    loading: 'Načítám ceník',
    tile: (count: number) => countForm(count, { zero: 'zatím prázdný', one: 'položka', few: 'položky', many: 'položek' }),
    /** Slovo vpravo u položky, kterou řemeslník ještě nepotvrdil. */
    unconfirmed: 'Nepotvrzeno',
  },
  people: {
    toggle: 'Koho chceš vidět',
    customers: 'Zákazníci',
    others: 'Ostatní',
    emptyOthers: { title: 'Zatím tu nikdo další není', message: 'Řekni mi o prodejně, kolegovi nebo účetní, třeba „Liška je kolega, truhlář“, a zapíšu si je sem.' },
    moreFailed: 'Další lidi se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
    loading: 'Načítám lidi',
    tile: (count: number) => countForm(count, { zero: 'zatím nikdo', one: 'člověk', few: 'lidé', many: 'lidí' }),
    detail: {
      back: 'Zpět na lidi',
      loading: 'Načítám člověka',
      openRoom: 'Do místnosti',
      write: { label: 'Napsat', hint: 'Otevře místnost, kde napíšeš sám' },
      since: (year: number) => `od ${year}`,
      chapters: 'Kapitoly',
      olderJobs: older,
      memories: {
        ...memories,
        empty: { title: 'Zatím si nic nepamatuju', message: 'Řekni mi, co mám o tomhle člověku vědět, třeba že mají psa, a zapamatuju si to.' },
      },
    },
  },
  documents: {
    toggle: 'Které doklady chceš vidět',
    all: 'Vše', invoices: 'Faktury', quotes: 'Nabídky',
    emptyInvoices: { title: 'Zatím tu žádná faktura není', message: 'Řekni mi, komu a za co chceš fakturu, a připravím ti ji ke schválení.' },
    emptyQuotes: { title: 'Zatím tu žádná nabídka není', message: 'Řekni mi, komu a za co chceš nabídku, a připravím ti ji ke schválení.' },
    tile: (count: number) => countForm(count, { zero: 'zatím žádný', one: 'doklad', few: 'doklady', many: 'dokladů' }),
    /** Slovo ke dni dokladu podle `DocumentDateKind` z kontraktu; den se v řádku ani v hlavičce nezalomí (nedělitelné mezery), ať věta nekončí „12.“ a „11.“ na dalším řádku. */
    date: {
      due: (day: string) => `splatnost\u00a0${day.replaceAll(' ', '\u00a0')}`,
      valid_until: (day: string) => `platí\u00a0do\u00a0${day.replaceAll(' ', '\u00a0')}`,
      lapsed: (day: string) => `platnost\u00a0skončila\u00a0${day.replaceAll(' ', '\u00a0')}`,
    } as Readonly<Record<components['schemas']['DocumentDateKind'], (day: string) => string>>,
    moreFailed: 'Další doklady se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
    loading: 'Načítám doklady',
    detail: {
      back: 'Zpět na doklady',
      loading: 'Načítám doklad',
      loadingStory: 'Načítám příběh dokladu',
      fallbackTitle: 'Doklad',
      invoice: (number: string) => `Faktura ${number}`,
      remaining: (amount: string) => `zbývá ${amount}`,
      overpaid: (amount: string) => `přeplatek ${amount}`,
      /** Pečeť vystaveného dokladu (návrh 34e, ticket #292). */
      seal: 'Tohle se už nemění',
      story: 'Příběh dokladu',
      emptyStory: 'Zatím se s dokladem nic dalšího nestalo.',
      /** Krok příběhu podle kódu z kontraktu; kód, který aplikace nezná (novější server), krok nemá. */
      steps: {
        issued: 'Vystaveno',
        pdf_ready: 'PDF připraveno',
        sent: 'Odesláno zákazníkovi',
        opened: 'Zákazník otevřel v portálu',
        payment_recorded: 'Platba zapsána',
        payment_reversed: 'Platba stornována',
        correction: 'Opraveno dobropisem',
      } as Readonly<Record<string, string>>,
    },
  },
  stepLog: stepLogTexts,
  money: moneyTexts,
  notebook: notebookTexts,
  sections: {
    people: {
      title: 'Lidé',
      searching: 'Hledám v Lidech…',
      empty: { title: 'Zatím tu nikdo není', message: 'Řekni mi, pro koho děláš, nebo počkej, až se někdo ozve. Každého si sem zapíšu.' },
    },
    jobs: {
      title: 'Zakázky',
      searching: 'Hledám v Zakázkách…',
      empty: { title: 'Zatím tu žádná zakázka není', message: 'Řekni mi, na čem děláš nebo co tě čeká, a založím ji.' },
    },
    documents: {
      title: 'Doklady',
      searching: 'Hledám v Dokladech…',
      empty: { title: 'Zatím tu žádný doklad není', message: 'Řekni mi, komu a za co chceš nabídku nebo fakturu, a připravím ti ji ke schválení.' },
    },
    money: {
      title: 'Peníze',
      searching: 'Hledám v Penězích…',
      empty: { title: 'Zatím tu není co počítat', message: 'Až pošleme první fakturu, uvidíš tu, kdo zaplatil a kdo ti ještě dluží.' },
    },
    days: { title: 'Dny', searching: 'Hledám ve Dnech…', empty: noDays },
    notebook: {
      title: 'Zápisník',
      searching: 'Hledám v Zápisníku…',
      empty: { title: 'Zápisník je zatím prázdný', message: 'Řekni mi, co máš koupit, co udělat nebo co ti mám připomenout, a zapíšu to sem.' },
    },
    priceList: {
      title: 'Ceník',
      searching: 'Hledám v Ceníku…',
      empty: { title: 'Ceník je zatím prázdný', message: 'Řekni mi cenu, až ji budeš potřebovat, nebo mi vyfoť starou fakturu.' },
    },
    agreements: {
      title: 'Dohody',
      searching: 'Hledám v Dohodách…',
      empty: { title: 'Zatím jsme se na ničem nedohodli', message: 'Řekni mi, jak to chceš dělat, třeba komu nemám psát. Zopakuju ti to, a až kývneš, budu se toho držet.' },
    },
    stepLog: {
      title: 'Co udělala Bára',
      searching: 'Hledám v tom, co jsem udělala…',
      empty: { title: 'Zatím tu ode mě nic není', message: 'Každý můj krok se zapíše sem, i s tím, z čeho vzešel a jestli jde ještě vrátit.' },
    },
  },
} as const;
