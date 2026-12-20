import type { components } from '@remeslobot/contracts';
import { countForm } from '@/text/countForm';

/** Texty přihrádky Doklady (#292): přepínač, prázdné stavy, dlaždice, datum slovy a detail dokladu. */
export const documentsTexts = {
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
  } satisfies Readonly<Record<components['schemas']['DocumentDateKind'], (day: string) => string>>,
  /** Detail nabídky (#292, díl c; návrh 34e). */
  quote: {
    back: 'Zpět na doklady',
    loading: 'Načítám nabídku',
    fallbackTitle: 'Nabídka',
    title: (job: string) => `Nabídka: ${job}`,
    revisions: 'Verze nabídky',
    revision: (no: number) => `Verze ${no}`,
    shown: 'zákazník vidí',
    accepted: 'přijata',
    unsent: 'Nad touhle verzí je neodeslaná úprava.',
    declinedWords: (words: string) => `Zákazník napsal: „${words}“`,
    story: 'Příběh nabídky',
    emptyStory: 'Zatím se s nabídkou nic nestalo.',
    /** Krok příběhu podle kódu z kontraktu; kdo krok provedl (`by`) mění jen odmítnutí. Kód, který aplikace nezná, krok nemá. */
    steps: {
      created: () => 'Nabídka založena',
      edited: () => 'Nabídka upravena',
      sent: () => 'Odeslána zákazníkovi',
      accepted: () => 'Zákazník nabídku přijal',
      declined: (by: string) => (by === 'customer' ? 'Zákazník nabídku odmítl' : 'Nabídka odmítnuta'),
      withdrawn: () => 'Nabídka stažena',
    } as Readonly<Record<string, (by: string) => string>>,
    withRevision: (when: string, no: number) => `${when} · verze ${no}`,
  },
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
} as const;
