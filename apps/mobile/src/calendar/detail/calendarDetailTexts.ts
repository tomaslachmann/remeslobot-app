import { countForm } from '@/text/countForm';
import { assistantSays, type Assistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Texty detailu po klepnutí na kalendář (#606, návrh 7f) na jednom místě. Věty dole („Řekni Báře…“) jsou
 * k schválení zakladateli, viz PR. Jméno parťáka, jeho tvary a rod sloves jsou data z API (#457, `useAssistant`).
 */
export const calendarDetailTexts = {
  loading: 'Načítám detail',
  /** Nadpis listu, dokud se detail načítá nebo když se nenačetl. */
  appointmentTitle: 'Termín',
  windowTitle: 'Volno',
  /** Odkaz z cesty, kterou aplikace nezná (starý odkaz, ručně napsaná adresa). */
  unknownDetail: 'Tenhle detail aplikace neumí otevřít.',
  /** Co ťuknutí na řádek kalendáře v rozhovoru udělá, pro čtečku. */
  hints: { appointment: 'Otevře podrobnosti termínu', window: 'Otevře podrobnosti volného času', dayCollapsed: 'Ukáže termíny toho dne', dayExpanded: 'Schová termíny toho dne' },
  /** Tlačítko pod rozbaleným dnem: řemeslník si řekne Báře o shrnutí dne; věta odejde jeho jménem. */
  summarizeDay: { label: 'Shrň mi den', spoken: (day: string) => `Shrň mi den, ${day}`, hint: ({ forms }: Assistant) => `Pošle ${forms.dative} prosbu o shrnutí toho dne`, ask: (day: string) => `Shrň mi den: ${day}` },
  navigate: { label: 'Navigovat', hint: 'Otevře adresu v mapách' },
  /** Rozhodnutí o termínu, který čeká na řemeslníka (#607). */
  confirm: {
    label: 'Potvrdit termín',
    hint: 'Potvrdí navržený čas',
    /** Odpověď odešla, ale termín se do chvíle nezměnil. */
    unseen: 'Potvrzení se tu zatím neukázalo. Jak to dopadlo, uvidíš v rozhovoru.',
    /** Server odpověď odmítl: kartu mezitím vyřídila jiná odpověď, nebo ji stáhl přesun termínu; termín přitom může čekat dál. */
    rejected: 'Potvrzení neprošlo: žádost o termín už je vyřízená nebo stažená. Jak to je teď, uvidíš v rozhovoru.',
  },
  /** „Jiný čas“ (#608); popisek je společný s kartou v rozhovoru (`proposalTexts`). */
  otherTime: {
    hint: ({ name }: Assistant) => `${name} vybere jiný čas a dá ti ho v rozhovoru k potvrzení`,
    /** Odesláno: detail zůstane otevřený a větu ukáže i ohlásí. */
    handedOver: ({ forms }: Assistant) => `Předáno ${forms.dative}. Jiný čas ti dá v rozhovoru k potvrzení.`,
    /** Vypadlo spojení nebo server skončil chybou: odpověď mohla dorazit, ale nevíme to. */
    unseen: 'Prosba o jiný čas možná odešla, jisté to není. Jak to je teď, uvidíš v rozhovoru.',
    rejected: 'Prosba o jiný čas neprošla: žádost o termín už je vyřízená nebo stažená. Jak to je teď, uvidíš v rozhovoru.',
  },
  call: { label: 'Zavolat', hint: 'Otevře volání na telefon zákazníka' },
  /** Co se ukáže, když o termínu nevíme, co by se jinak vyplnilo. */
  noCustomer: 'Bez zákazníka',
  /** Štítek stavu: slovo, které termín má v kalendáři. */
  states: {
    agreed: 'potvrzeno',
    awaitingTradesman: 'návrh · čeká na tebe',
    awaitingCustomer: 'návrh · čeká na zákazníka',
    cancelled: 'zrušeno',
    released: 'uvolněno',
  },
  /** Kdo navrhl čas a do kdy platí podržení v kalendáři. */
  proposedBy: { customer: 'Navrhl zákazník', assistant: (assistant: Assistant) => `${assistantSays('Navrhla', 'Navrhl')(assistant)} ${assistant.name}`, tradesman: 'Navrhl jsi ty' },
  holdUntil: (when: string) => `Podržíme do ${when}`,
  /** Řádek zakázky: co a jaký druh termínu. */
  kinds: { survey: 'zaměření', work: 'práce' } as Record<string, string>,
  replaces: 'Přesouvá dřívější termín',
  /** Zápis poptávky a materiál. */
  enquiryNote: 'Zákazník napsal',
  companyNote: 'Tvůj zápis',
  material: 'Materiál',
  /** Proběhlá návštěva: fotky zakázky a faktury. */
  photos: (count: number) => countForm(count, { zero: 'Bez fotek', one: 'fotka', few: 'fotky', many: 'fotek' }),
  invoice: { paid: (number: string, payable: string, day: string) => `Faktura ${number} · ${payable} · zaplaceno ${day}`, open: (number: string, payable: string) => `Faktura ${number} · ${payable}` },
  /** Věta dole: co se k termínu dá říct Báře, podle toho, na koho čeká. */
  say: {
    agreed: ({ forms }: Assistant) => `Posunout nebo zrušit? Řekni to ${forms.dative}.`,
    // Zakladatel 22. 12. 2026: „Ano, a „jí“ přepsat neutrálně (Doporučeno)“; proto „zákazníkovi“.
    awaitingTradesman: ({ forms }: Assistant) => `Řekni ${forms.dative}, co má zákazníkovi napsat.`,
    awaitingTradesmanDecision: ({ forms }: Assistant) => `Nebo řekni ${forms.dative}, co má zákazníkovi napsat.`,
    awaitingCustomer: ({ forms }: Assistant) => `Mám ho popohnat? Řekni ${forms.dative}.`,
    free: ({ forms }: Assistant) => `Řekni ${forms.dative}, co s tímhle časem.`,
    /** Volné okno, když je nad větou tlačítko. */
    freeDecision: ({ forms }: Assistant) => `Nebo řekni ${forms.dative}, co s ním.`,
  },
  /** „Nabídni“ u volného okna (#609): `ask` je věta, která odejde Báře jménem řemeslníka; `when` je den a rozmezí slovy. */
  offer: {
    label: 'Nabídni zákazníkovi',
    hint: ({ forms }: Assistant) => `Pošle ${forms.dative} tvou prosbu, ať tenhle čas nabídne zákazníkovi`,
    ask: (when: string) => `Nabídni zákazníkovi volný čas: ${when}`,
    handedOver: ({ forms }: Assistant) => `Předáno ${forms.dative}. Komu a co napíše, s tebou dořeší v rozhovoru.`,
  },
  /** „Nech mi volno“ u volného okna (#610). */
  leaveFree: { label: 'Nech mi volno', hint: 'Zapíše tenhle čas jako obsazený, zákazníkům se nenabídne', done: 'Zapsáno jako obsazené.', taken: 'Tenhle čas už není celý volný.' },
  /** Detail volného okna. */
  window: {
    free: 'volno',
    taken: 'už není celé volné',
    offered: 'Výloha tenhle čas zákazníkům nabízí',
    notOffered: 'Výloha tenhle čas zákazníkům nenabízí',
    proposal: (who: string, range: string, state: string) => `${who} · ${range} · ${state}`,
    proposalState: { awaiting_tradesman: 'čeká na tebe', awaiting_customer: 'čeká na zákazníka', agreed: 'potvrzeno', released: 'uvolněno', cancelled: 'zrušeno' } as Record<string, string>,
  },
} as const;
