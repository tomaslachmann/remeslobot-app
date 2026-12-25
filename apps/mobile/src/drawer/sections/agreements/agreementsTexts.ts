import { assistantAlone, assistantSays, toAssistant, type Assistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { drawerTexts } from '../../drawerTexts';

/** „Sama“ / „sám“ v rodě parťáka (#457); rod je z API. */
const aloneCapital = assistantSays('Sama', 'Sám');
const learned = assistantSays('naučila', 'naučil');

/**
 * Texty přihrádky Dohody (#295, návrh 33a, 33b). Úvod, nadpisy oddílů, úrovně samostatnosti, „Řekni
 * „tohle zapomeň“…“, věty pevných hranic a „Tyhle nejdou vypnout.“ jsou z návrhu 33; „Na všechno se ptám“
 * a „Změnit“ z ticketu (zakladatel 25. 11. 2026). Hranice o penězích a o slevě, stornu a faktuře: zakladatel 22. 12. 2026 (#1617). Ostatní znění jsou volby agenta, ke kontrole zakladatelem.
 * Jméno parťáka v pádě a rod sloves o něm jsou z API (#457, `useAssistant`).
 */
export const agreementsTexts = {
  lead: ({ forms }: Assistant) => `Na čem jsme se domluvili. Měníš to větou ${forms.dative}.`,
  loading: 'Načítám dohody…',
  /** Nadpis oddílu s pořadím jako v návrhu 33 („1 · Co smí Bára sama“). */
  heading: (position: number, title: string) => `${position} · ${title}`,
  change: 'Změnit',
  autonomy: {
    title: (assistant: Assistant) => `Co smí ${assistant.name} ${assistantAlone(assistant)}`,
    empty: (assistant: Assistant) => ({ title: 'Na všechno se ptám', message: `Až mi řekneš, co smím dělat ${assistantAlone(assistant)}, uvidíš to tady.` }),
    /**
     * `invoice_facts`: jen částka, splatnost a položky vystavené faktury, které Bára řekne zákazníkovi (#1930, #635). `messages`: jen
     * zprávy, které Bára zákazníkovi píše vlastními slovy, ne šablony (zakladatel 14. 12. 2026: „Jen vlastní zprávy Báry
     * (Doporučeno)“, #2023). `quote_follow_ups`: šablona připomenutí nabídky, rozhoduje o ní i novější dohoda o penězích (#56).
     */
    areas: { appointments: 'Termíny', messages: 'Zprávy vlastními slovy', money: 'Peníze', invoice_facts: 'Částka, splatnost a položky faktury', accountant_pack: 'Podklady pro účetní', quote_follow_ups: 'Připomínání nabídek', papers: 'Poslání dokumentů zákazníkovi' } as Readonly<Record<string, string>>,
    levels: { ask: 'vždy se zeptá', do_and_tell: 'udělá a řekne', alone: assistantAlone } as Readonly<Record<string, string | ByAssistant>>,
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
    title: (assistant: Assistant) => `Co se ${learned(assistant)}`,
    empty: (assistant: Assistant) => ({ title: assistantSays('Zatím jsem se nic nenaučila', 'Zatím jsem se nic nenaučil')(assistant), message: 'Co mi řekneš nebo co uvidím opakovaně, si zapíšu sem.' }),
    forget: ({ name }: Assistant) => `Řekni „tohle zapomeň“ a ${name} to smaže.`,
    /** Server posílá první stránku; počet je z délky seznamu. */
    olderOnRequest: (shown: number, { forms }: Assistant) => `Tohle je posledních ${shown}. Na starší se zeptej ${forms.genitive}.`,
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
    moneyNeverAlone: (assistant: Assistant) => `Platbu, dobropis ani změnu ceníku nikdy nepotvrdí ${assistantAlone(assistant)}`,
    saysItIsAi: 'Vždy řekne, že je AI',
    quietHours: (from: string, until: string, assistant: Assistant) => `Mezi ${from} a ${until} zákazníkům ${assistantAlone(assistant)} nezačne`,
    initiatedDailyLimit: (messages: string, assistant: Assistant) => `${aloneCapital(assistant)} zahájí nejvýš ${messages} zákazníkovi denně`,
    /** `zero` je prázdné, protože strop 0 říká celá věta `neverInitiates`, ne tvar slova. */
    messages: { zero: '', one: 'zprávu', few: 'zprávy', many: 'zpráv' },
    neverInitiates: (assistant: Assistant) => `${aloneCapital(assistant)} zákazníkům psát nezačne`,
    noDiscountCancelDocument: (assistant: Assistant) => `Slevu ani storno neudělá ${assistantAlone(assistant)}, fakturu jen podle dohody, kterou ${toAssistant(assistant)} potvrdíš`,
  },
};
