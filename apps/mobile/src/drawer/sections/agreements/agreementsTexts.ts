import { drawerTexts } from '../../drawerTexts';

/**
 * Texty přihrádky Dohody (#295, návrh 33a, 33b). Úvod, nadpisy oddílů, úrovně samostatnosti, „Řekni
 * „tohle zapomeň“…“, věty pevných hranic a „Tyhle nejdou vypnout.“ jsou z návrhu 33; „Na všechno se ptám“
 * a „Změnit“ z ticketu (zakladatel 25. 11. 2026). Hranice o penězích a o slevě, stornu a faktuře: zakladatel 22. 12. 2026 (#1617). Ostatní znění jsou volby agenta, ke kontrole zakladatelem.
 */
export const agreementsTexts = {
  lead: 'Na čem jsme se domluvili. Měníš to větou Báře.',
  loading: 'Načítám dohody…',
  /** Nadpis oddílu s pořadím jako v návrhu 33 („1 · Co smí Bára sama“). */
  heading: (position: number, title: string) => `${position} · ${title}`,
  change: 'Změnit',
  autonomy: {
    title: 'Co smí Bára sama',
    empty: { title: 'Na všechno se ptám', message: 'Až mi řekneš, co smím dělat sama, uvidíš to tady.' },
    /**
     * `invoice_facts`: jen částka, splatnost a položky vystavené faktury, které Bára řekne zákazníkovi (#1930, #635). `messages`: jen
     * zprávy, které Bára zákazníkovi píše vlastními slovy; upomínky a další šablony dál schvaluješ (zakladatel 14. 12. 2026:
     * „Jen vlastní zprávy Báry (Doporučeno)“, #2023).
     */
    areas: { appointments: 'Termíny', messages: 'Zprávy vlastními slovy', money: 'Peníze', invoice_facts: 'Částka, splatnost a položky faktury' } as Readonly<Record<string, string>>,
    levels: { ask: 'vždy se zeptá', do_and_tell: 'udělá a řekne', alone: 'sama' } as Readonly<Record<string, string>>,
    /** Úroveň, která dnes nic nepovolí (`allows: false`): v oblasti zatím žádný úkon samostatnost nemá. */
    notYet: 'zatím se stejně zeptá',
  },
  rules: {
    title: 'Pravidla',
    empty: drawerTexts.sections.agreements.empty,
    sentence: (sentence: string) => `„${sentence}“`,
    origins: {
      sentence: 'z tvé věty',
      onboarding: 'ze seznámení',
      template: 'ze šablony oboru',
      proposal: 'z mého návrhu',
      person_merge: 'ze sloučení lidí',
      default: 'výchozí',
    } as Readonly<Record<string, string>>,
    enforced: 'platí natvrdo',
    free: 'řídím se tím',
  },
  learned: {
    title: 'Co se naučila',
    empty: { title: 'Zatím jsem se nic nenaučila', message: 'Co mi řekneš nebo co uvidím opakovaně, si zapíšu sem.' },
    forget: 'Řekni „tohle zapomeň“ a Bára to smaže.',
    /** Server posílá první stránku; počet je z délky seznamu. */
    olderOnRequest: (shown: number) => `Tohle je posledních ${shown}. Na starší se zeptej Báry.`,
  },
  waiting: {
    title: 'Čeká na tvoje ano',
    since: (date: string) => `čeká od ${date}`,
    /** Návrh se schvaluje nebo odmítá v rozhovoru, proto ne „Změnit“. */
    respond: 'Odpovědět',
  },
  fixedBoundaries: {
    title: 'Pevné hranice',
    locked: 'Tyhle nejdou vypnout.',
    moneyNeverAlone: 'Platbu, dobropis ani změnu ceníku nikdy nepotvrdí sama',
    saysItIsAi: 'Vždy řekne, že je AI',
    quietHours: (from: string, until: string) => `Mezi ${from} a ${until} zákazníkům sama nezačne`,
    initiatedDailyLimit: (messages: string) => `Sama zahájí nejvýš ${messages} zákazníkovi denně`,
    /** `zero` je prázdné, protože strop 0 říká celá věta `neverInitiates`, ne tvar slova. */
    messages: { zero: '', one: 'zprávu', few: 'zprávy', many: 'zpráv' },
    neverInitiates: 'Sama zákazníkům psát nezačne',
    noDiscountCancelDocument: 'Slevu ani storno neudělá sama, fakturu jen podle dohody, kterou jí potvrdíš',
  },
};
