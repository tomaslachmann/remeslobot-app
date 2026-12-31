import type { components } from '@remeslobot/contracts';
import type { RejectionCode } from '@/api/rejection';
import type { ReaderGender } from '@/session/useReaderGender';
import { gendered, inGender, ungendered, type ByGender } from '@/text/byGender';
import { assistantAlone, assistantSays, toAssistant, type Assistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { countForm } from '@/text/countForm';

/** Tvary jména zákazníka kroku, jak je dodal model; aplikace je ze jména neodvozuje (ADR 0041). */
type NameForms = NonNullable<NonNullable<components['schemas']['DrawerStepResource']['customer']>['name_forms']>;

/** Počet kroků („1 krok“, „11 kroků“); nula je „zatím žádný“. */
const steps = (count: number) => countForm(count, { zero: 'zatím žádný', one: 'krok', few: 'kroky', many: 'kroků' });

/** Čím krok jde pojmenovat, vše z výčtů kontraktu (#1979): příkaz, změna, zpráva a druh návrhu. Překlep shodí kontrolu typů. */
type SubjectKey = components['schemas']['CommandName'] | components['schemas']['StepChange'] | 'message' | 'approval' | 'question' | 'notice';

/** Název kroku bez jména a se jménem v pádě, který věta chce; název o parťákovi podle jeho jména a rodu (#457). */
const subject = (plain: string | ByAssistant, named: (forms: NameForms, assistant: Assistant) => string) => ({ plain, named });

/** Kdo ve větě vystupuje: kdo ji čte (rod účtu, #992) a parťák firmy (jméno, rod a tvary z API, #457). */
export type Speakers = { readonly reader: ReaderGender; readonly assistant: Assistant };
/** Věta deníku pro toho, kdo čte, o parťákovi firmy. */
export type Said = (speakers: Speakers) => string;

/** Věta, která na rodu nezávisí. */
const anyone = (text: string): Said => () => text;
/** Věta o tom, kdo čte, v jeho rodě. */
const yours = (female: string, male: string): Said => ({ reader }) => inGender(gendered(female, male), reader);
/** Věta o parťákovi v jeho rodě. */
const hers = (female: string, male: string): Said => ({ assistant }) => assistantSays(female, male)(assistant);

const didAlone = assistantSays('udělala sama', 'udělal sám');
const proposed = assistantSays('navrhla', 'navrhl');
const noReason = assistantSays('důvod si nezapsala', 'důvod si nezapsal');
/** „udělala“ / „udělal“ o parťákovi; sdílí ho název přihrádky a osa dne (`drawerTexts`). */
export const assistantDid = assistantSays('udělala', 'udělal');
const notSent = assistantSays('nakonec neposlala', 'nakonec neposlal');
const exported = assistantSays('Připravila jsem export', 'Připravil jsem export');


/**
 * Texty přihrádky Co udělala Bára (#291, návrh 11h): „Vše“, „Odeslala“, „Zahodila“,
 * „Dnes · 11 kroků“, „schválil jsi ty“, „zahodila, …“ a „vrátil jsi, nic neodešlo“ jsou z návrhu.
 * Názvy kroků, slova stavů a důvodů a věty o nevráceném kroku jsou volby agenta k #291. Co říkají
 * o tom, kdo čte, je v jeho rodě („schválila jsi ty“; bez rodu dosavadní tvar), rozhodnutí
 * zakladatele 11. 11. 2026 (#992).
 *
 * Slova kroků o parťákovi jsou v jeho rodě a jeho jméno v pádě z API (#457); nic se neskloňuje.
 */
export const stepLogTexts = {
  toggle: 'Které kroky chceš vidět',
  all: 'Vše',
  today: 'Dnes',
  loading: 'Načítám kroky',
  moreFailed: 'Další kroky se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
  tile: steps,
  /** Jak krok dopadl a za tím, proč se parťák ozval („navrhla · něco se změnilo“, #197). */
  because: (origin: string, why: string) => `${origin} · ${why}`,
  /** Nadpis dne s počtem jeho kroků ve zvoleném výběru („Dnes · 11 kroků“); bez počtu jen den. */
  day: (day: string, count: number | null) => (count === null ? day : `${day} · ${steps(count)}`),
  /**
   * Druh kroku: volba přepínače a druhý řádek z toho, jak krok dopadl (`detail`). Zahozený řádek sám
   * přidá „zahodila,“. Návrhy mají vlastní volbu jen ve „Vše“; schválený návrh je v „Odeslala“ krokem,
   * který ho provedl (rozhodnutí zakladatele 11. 11. 2026).
   */
  kinds: {
    did: { label: assistantSays('Odeslala', 'Odeslal'), origin: (detail: string | null, assistant: Assistant) => detail ?? didAlone(assistant) },
    proposed: { origin: (detail: string | null, assistant: Assistant) => (detail === null ? proposed(assistant) : `${proposed(assistant)}, ${detail}`) },
    discarded: { label: assistantSays('Zahodila', 'Zahodil'), origin: (detail: string | null, assistant: Assistant) => detail ?? noReason(assistant) },
  },
  /** Druh, který aplikace ještě nezná (novější server). */
  unknownKind: (detail: string | null, assistant: Assistant) => detail ?? assistantDid(assistant),
  /**
   * Co krok byl: příkaz (`command`), jinak co změnil (`change`), jinak zpráva, kterou nese, jinak druh
   * návrhu, ze kterého vznikl (`proposal.type`). Název se jménem zákazníka v pádě, který věta chce.
   */
  subjects: {
    message: subject('Zpráva', ({ dative }) => `Zpráva ${dative}`),
    customer_reply: subject('Odpověď', ({ dative }) => `Odpověď ${dative}`),
    resend_message: subject('Znovu poslaná zpráva', ({ dative }) => `Znovu poslaná zpráva ${dative}`),
    send_over_initiated_limit: subject('Zpráva nad denní strop', ({ dative }) => `Zpráva ${dative} nad denní strop`),
    confirm_appointment: subject('Potvrzení termínu', ({ accusative }) => `Potvrzení termínu pro ${accusative}`),
    decline_appointment: subject('Odmítnutí termínu', ({ accusative }) => `Odmítnutí termínu pro ${accusative}`),
    release_appointment: subject('Uvolnění termínu', ({ accusative }) => `Uvolnění termínu pro ${accusative}`),
    extend_appointment_hold: subject('Delší čekání na termín', ({ accusative }) => `Delší čekání na termín pro ${accusative}`),
    release_lost_collision: subject('Uvolnění souběžného termínu', ({ accusative }) => `Uvolnění souběžného termínu pro ${accusative}`),
    remember_customer_note: subject('Poznámka od zákazníka', ({ genitive }) => `Poznámka od ${genitive}`),
    change_price_list_item_price: subject('Nová cena v ceníku', () => 'Nová cena v ceníku'),
    /** Položka ceníku patří firmě, ne zákazníkovi; cenu nese karta a Šuplík, ne název kroku (#1552). */
    confirm_price_list_item: subject('Uložení do ceníku', () => 'Uložení do ceníku'),
    /** Karta položek z jedné fotky (#63): pro řemeslníka je to totéž uložení, jen víc položek najednou. */
    confirm_price_list_items: subject('Uložení do ceníku', () => 'Uložení do ceníku'),
    /** Dohoda z věty řemeslníka nebo z návrhu Báry (#261); větu a rozsah nese Šuplík Dohody, ne název kroku (#295). */
    agree_rule: subject('Nová dohoda', () => 'Nová dohoda'),
    /** Víc dohod z jedné věty (#2538): pro řemeslníka totéž. */
    agree_rules: subject('Nová dohoda', () => 'Nová dohoda'),
    /** Ukončení dohody bez náhrady (#1616); kterou dohodu, nese Šuplík Dohody, ne název kroku. */
    end_rule: subject('Konec dohody', () => 'Konec dohody'),
    set_weekend_reminders: subject('Připomínky termínů o víkendu', () => 'Připomínky termínů o víkendu'),
    approval: subject('Návrh ke schválení', ({ accusative }) => `Návrh pro ${accusative}`),
    question: subject('Otázka pro tebe', ({ genitive }) => `Otázka ohledně ${genitive}`),
    notice: subject('Oznámení pro tebe', ({ dative }) => `Oznámení kvůli ${dative}`),
    /** Krok bez příkazu, zprávy i návrhu: co změnil, říká `change` (#1038). Zákazník Báře zakázal psát, nebo jí to zase dovolil. */
    access_revoked: subject('Vypnutí přístupu', () => 'Vypnutí přístupu'),
    contact_refused: subject(({ forms }) => `Zákaz zpráv od ${forms.genitive}`, ({ accusative }, { forms }) => `Zákaz zpráv od ${forms.genitive} pro ${accusative}`),
    contact_allowed: subject(({ forms }) => `Zrušení zákazu zpráv od ${forms.genitive}`, ({ accusative }, { forms }) => `Zrušení zákazu zpráv od ${forms.genitive} pro ${accusative}`),
    /** Změny Zápisníku (#1585): která věc to byla, nese přihrádka Zápisník, ne název kroku. */
    notebook_entry_added: subject('Zápis do Zápisníku', () => 'Zápis do Zápisníku'),
    notebook_entry_done: subject('Odškrtnutí v Zápisníku', () => 'Odškrtnutí v Zápisníku'),
    notebook_entry_reopened: subject('Vrácení věci v Zápisníku', () => 'Vrácení věci v Zápisníku'),
    notebook_entry_cancelled: subject('Zrušení věci v Zápisníku', () => 'Zrušení věci v Zápisníku'),
    /** Změny nákladu (#1549): který náklad, říká `cost.text` za názvem („Zápis nákladu · 2 000 Kč, cesta, Novák“). */
    cost_recorded: subject('Zápis nákladu', () => 'Zápis nákladu'),
    cost_receipt_attached: subject('Doložení účtenky', () => 'Doložení účtenky'),
    cost_receipt_detached: subject('Odpojení účtenky', () => 'Odpojení účtenky'),
    cost_clarified: subject('Doplnění nákladu', () => 'Doplnění nákladu'),
    cost_corrected: subject('Oprava nákladu', () => 'Oprava nákladu'),
    cost_cancelled: subject('Zrušení nákladu', () => 'Zrušení nákladu'),
    /** Export dat firmy (#71); název je doslova ze story #72, rozhodnutí zakladatele 22. 12. 2026. */
    data_exported: subject(exported, (_forms, assistant) => exported(assistant)),
    cost_restored: subject('Obnovení nákladu', () => 'Obnovení nákladu'),
  } satisfies Partial<Record<SubjectKey, ReturnType<typeof subject>>>,
  /** Náklad kroku je teď jinak, než ho krok nechal (třeba po „Vrátit“, #1549): druhý řádek to řekne místo „udělala sama“. */
  costNow: { cancelled: 'náklad je teď zrušený', valid: 'náklad teď zase platí', receiptDetached: 'účtenka je teď od nákladu odpojená' },
  /** Co čtečka ohlásí po vrácení kroku (ne zprávy) podle změny kroku; jiná změna jen „Vráceno.“. */
  stepUndone: {
    cost_recorded: 'Vráceno, náklad je zrušený.',
    cost_cancelled: 'Vráceno, náklad zase platí.',
    cost_receipt_attached: 'Vráceno, účtenka je od nákladu odpojená.',
  } as Readonly<Partial<Record<components['schemas']['StepChange'], string>>>,
  stepUndoneOther: 'Vráceno.',
  /** Krok, jehož příkaz aplikace nezná. */
  unknownSubject: subject('Krok', ({ accusative }) => `Krok pro ${accusative}`),
  /** Zákazník bez tvarů jména: název kroku a jméno, jak je. */
  unnamed: (what: string, name: string) => `${what} · ${name}`,
  /** Jak řemeslník vyřídil návrh, ze kterého krok vznikl (`pending`: ještě nevyřídil). */
  proposal: {
    pending: ungendered('čeká na tebe'),
    approved: gendered('schválila jsi ty', 'schválil jsi ty'),
    declined: gendered('zamítla jsi', 'zamítl jsi'),
    answered: gendered('odpověděla jsi', 'odpověděl jsi'),
    withdrawn: ungendered('už nebyl potřeba'),
    failed: ungendered('nakonec nešel provést'),
  } satisfies Record<components['schemas']['SettlementOutcome'] | 'pending', ByGender<string>>,
  /** Proč příkaz kroku neprošel; provedený a rozpracovaný nic neříkají. */
  outcome: {
    pending: null,
    ok: null,
    rejected: 'nešlo to udělat',
    rejected_hard_limit: assistantSays('narazila na pevnou hranici', 'narazil na pevnou hranici'),
    rejected_signature: 'chybělo tvoje potvrzení',
    conflict: 'mezitím se to změnilo',
  } satisfies Record<components['schemas']['Outcome'], string | ByAssistant | null>,
  /** Kde je zpráva, kterou krok nese; staženou říká `withdrawn` i s důvodem. */
  message: {
    queued: anyone('čeká na odeslání'),
    dispatching: anyone('právě odchází'),
    sent: hers('poslala', 'poslal'),
    delivered: hers('poslala, doručeno', 'poslal, doručeno'),
    read: hers('poslala, přečteno', 'poslal, přečteno'),
    failed: anyone('nedošla'),
    unknown: hers('poslala, nevím, jestli došla', 'poslal, nevím, jestli došla'),
    undone: yours('vrátila jsi, nic neodešlo', 'vrátil jsi, nic neodešlo'),
  } satisfies Record<Exclude<components['schemas']['OutboundStatus'], 'withdrawn'>, Said>,
  withdrawn: (because: string | null, assistant: Assistant) => (because === null ? notSent(assistant) : `${notSent(assistant)}, protože ${because}`),
  /** Proč dispečer zprávu stáhl (`status_reason`); důvod, který aplikace nezná, se neříká. */
  withdrawnBecause: {
    customer_wrote: anyone('zákazník mezitím napsal'),
    expired: hers('čekala moc dlouho', 'čekal moc dlouho'),
    past_valid_until: anyone('už to neplatilo'),
    appointment_not_agreed: anyone('termín už nebyl domluvený'),
    initiated_limit: hers('by překročila denní strop zpráv', 'by překročil denní strop zpráv'),
    initiation_closed: ({ reader, assistant }) => `jsi ${toAssistant(assistant)} psaní zákazníkům ${assistantAlone(assistant)} od sebe ${inGender(gendered('vypnula', 'vypnul'), reader)}`,
    room_unassigned: anyone('se zpráva vrátila do původní místnosti'),
    silent_mode: yours('jsi zákazníkovi zapnula „mluvím jen já“', 'jsi zákazníkovi zapnul „mluvím jen já“'),
    /** Dohoda „odpovědi zákazníkům mi napřed ukaž“ (#1446): z odpovědi, která ještě čekala na odeslání, je karta. */
    reply_shown_first: anyone('odpovědi zákazníkům chceš napřed vidět'),
    /** Zákaz kontaktu (#1038): zprávu od Báry dispečer stáhl, protože zákazník mezitím zprávy od ní zakázal. */
    contact_refused: ({ assistant }) => `zákazník nechce zprávy od ${assistant.forms.genitive}`,
  } as Readonly<Record<string, Said>>,
  /** Vrácení, které server odmítl (`code`); jiný kód řekne větou ze serveru. */
  undoRefused: {
    already_dispatched: 'Už je na cestě k zákazníkovi, vrátit ji nejde.',
    not_queued: 'Tahle zpráva už nečeká na odeslání, vrátit ji nejde.',
  } satisfies Readonly<Partial<Record<RejectionCode, string>>>,
} as const;
