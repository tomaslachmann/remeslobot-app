import type { components } from '@remeslobot/contracts';
import type { RejectionCode } from '@/api/rejection';
import { gendered as yours, ungendered as anyone, type ByGender } from '@/text/byGender';
import { countForm } from '@/text/countForm';

/** Tvary jména zákazníka kroku, jak je dodal model; aplikace je ze jména neodvozuje (ADR 0041). */
type NameForms = NonNullable<NonNullable<components['schemas']['DrawerStepResource']['customer']>['name_forms']>;

/** Počet kroků („1 krok“, „11 kroků“); nula je „zatím žádný“. */
const steps = (count: number) => countForm(count, { zero: 'zatím žádný', one: 'krok', few: 'kroky', many: 'kroků' });

/** Čím krok jde pojmenovat, vše z výčtů kontraktu (#1979): příkaz, změna, zpráva a druh návrhu. Překlep shodí kontrolu typů. */
type SubjectKey = components['schemas']['CommandName'] | components['schemas']['StepChange'] | 'message' | 'approval' | 'question' | 'notice';

/** Název kroku bez jména a se jménem v pádě, který věta chce. */
const subject = (plain: string, named: (forms: NameForms) => string) => ({ plain, named });

/**
 * Texty přihrádky Co udělala Bára (#291, návrh 11h): „Vše“, „Odeslala“, „Zahodila“,
 * „Dnes · 11 kroků“, „schválil jsi ty“, „zahodila, …“ a „vrátil jsi, nic neodešlo“ jsou z návrhu.
 * Názvy kroků, slova stavů a důvodů a věty o nevráceném kroku jsou volby agenta k #291. Co říkají
 * o tom, kdo čte, je v jeho rodě („schválila jsi ty“; bez rodu dosavadní tvar), rozhodnutí
 * zakladatele 11. 11. 2026 (#992).
 *
 * Slova kroků jsou v ženském rodě kvůli výchozímu jménu parťáka (TODO(#457) v `drawerTexts`).
 */
export const stepLogTexts = {
  toggle: 'Které kroky chceš vidět',
  all: 'Vše',
  today: 'Dnes',
  loading: 'Načítám kroky',
  moreFailed: 'Další kroky se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
  tile: steps,
  /** Nadpis dne s počtem jeho kroků ve zvoleném výběru („Dnes · 11 kroků“); bez počtu jen den. */
  day: (day: string, count: number | null) => (count === null ? day : `${day} · ${steps(count)}`),
  /**
   * Druh kroku: volba přepínače a druhý řádek z toho, jak krok dopadl (`detail`). Zahozený řádek sám
   * přidá „zahodila,“. Návrhy mají vlastní volbu jen ve „Vše“; schválený návrh je v „Odeslala“ krokem,
   * který ho provedl (rozhodnutí zakladatele 11. 11. 2026).
   */
  kinds: {
    did: { label: 'Odeslala', origin: (detail: string | null) => detail ?? 'udělala sama' },
    proposed: { origin: (detail: string | null) => (detail === null ? 'navrhla' : `navrhla, ${detail}`) },
    discarded: { label: 'Zahodila', origin: (detail: string | null) => detail ?? 'důvod si nezapsala' },
  },
  /** Druh, který aplikace ještě nezná (novější server). */
  unknownKind: (detail: string | null) => detail ?? 'udělala',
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
    /** Dohoda z věty řemeslníka nebo z návrhu Báry (#261); větu a rozsah nese Šuplík Dohody, ne název kroku (#295). */
    agree_rule: subject('Nová dohoda', () => 'Nová dohoda'),
    /** Ukončení dohody bez náhrady (#1616); kterou dohodu, nese Šuplík Dohody, ne název kroku. */
    end_rule: subject('Konec dohody', () => 'Konec dohody'),
    set_weekend_reminders: subject('Připomínky termínů o víkendu', () => 'Připomínky termínů o víkendu'),
    approval: subject('Návrh ke schválení', ({ accusative }) => `Návrh pro ${accusative}`),
    question: subject('Otázka pro tebe', ({ genitive }) => `Otázka ohledně ${genitive}`),
    notice: subject('Oznámení pro tebe', ({ dative }) => `Oznámení kvůli ${dative}`),
    /** Krok bez příkazu, zprávy i návrhu: co změnil, říká `change` (#1038). Zákazník Báře zakázal psát, nebo jí to zase dovolil. */
    access_revoked: subject('Vypnutí přístupu', () => 'Vypnutí přístupu'),
    contact_refused: subject('Zákaz zpráv od Báry', ({ accusative }) => `Zákaz zpráv od Báry pro ${accusative}`),
    contact_allowed: subject('Zrušení zákazu zpráv od Báry', ({ accusative }) => `Zrušení zákazu zpráv od Báry pro ${accusative}`),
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
    data_exported: subject('Připravila jsem export', () => 'Připravila jsem export'),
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
    pending: anyone('čeká na tebe'),
    approved: yours('schválila jsi ty', 'schválil jsi ty'),
    declined: yours('zamítla jsi', 'zamítl jsi'),
    answered: yours('odpověděla jsi', 'odpověděl jsi'),
    withdrawn: anyone('už nebyl potřeba'),
    failed: anyone('nakonec nešel provést'),
  } satisfies Record<components['schemas']['SettlementOutcome'] | 'pending', ByGender<string>>,
  /** Proč příkaz kroku neprošel; provedený a rozpracovaný nic neříkají. */
  outcome: {
    pending: null,
    ok: null,
    rejected: 'nešlo to udělat',
    rejected_hard_limit: 'narazila na pevnou hranici',
    rejected_signature: 'chybělo tvoje potvrzení',
    conflict: 'mezitím se to změnilo',
  } satisfies Record<components['schemas']['Outcome'], string | null>,
  /** Kde je zpráva, kterou krok nese; staženou říká `withdrawn` i s důvodem. */
  message: {
    queued: anyone('čeká na odeslání'),
    dispatching: anyone('právě odchází'),
    sent: anyone('poslala'),
    delivered: anyone('poslala, doručeno'),
    read: anyone('poslala, přečteno'),
    failed: anyone('nedošla'),
    unknown: anyone('poslala, nevím, jestli došla'),
    undone: yours('vrátila jsi, nic neodešlo', 'vrátil jsi, nic neodešlo'),
  } satisfies Record<Exclude<components['schemas']['OutboundStatus'], 'withdrawn'>, ByGender<string>>,
  withdrawn: (because: string | null) => (because === null ? 'nakonec neposlala' : `nakonec neposlala, protože ${because}`),
  /** Proč dispečer zprávu stáhl (`status_reason`); důvod, který aplikace nezná, se neříká. */
  withdrawnBecause: {
    customer_wrote: anyone('zákazník mezitím napsal'),
    expired: anyone('čekala moc dlouho'),
    past_valid_until: anyone('už to neplatilo'),
    appointment_not_agreed: anyone('termín už nebyl domluvený'),
    initiated_limit: anyone('by překročila denní strop zpráv'),
    initiation_closed: yours('jsi jí psaní zákazníkům sama od sebe vypnula', 'jsi jí psaní zákazníkům sama od sebe vypnul'),
    room_unassigned: anyone('se zpráva vrátila do původní místnosti'),
    silent_mode: yours('jsi zákazníkovi zapnula „mluvím jen já“', 'jsi zákazníkovi zapnul „mluvím jen já“'),
    /** Zákaz kontaktu (#1038): zprávu od Báry dispečer stáhl, protože zákazník mezitím zprávy od ní zakázal. */
    contact_refused: anyone('zákazník nechce zprávy od Báry'),
  } as Readonly<Record<string, ByGender<string>>>,
  /** Vrácení, které server odmítl (`code`); jiný kód řekne větou ze serveru. */
  undoRefused: {
    already_dispatched: 'Už je na cestě k zákazníkovi, vrátit ji nejde.',
    not_queued: 'Tahle zpráva už nečeká na odeslání, vrátit ji nejde.',
  } satisfies Readonly<Partial<Record<RejectionCode, string>>>,
} as const;
