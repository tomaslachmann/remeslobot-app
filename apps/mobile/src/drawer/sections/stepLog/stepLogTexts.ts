import type { components } from '@remeslobot/contracts';
import { countForm } from '@/text/countForm';

/** Tvary jména zákazníka kroku, jak je dodal model; aplikace je ze jména neodvozuje (ADR 0041). */
type NameForms = NonNullable<NonNullable<components['schemas']['DrawerStepResource']['customer']>['name_forms']>;

/** Počet kroků („1 krok“, „11 kroků“); nula je „zatím žádný“. */
const steps = (count: number) => countForm(count, { zero: 'zatím žádný', one: 'krok', few: 'kroky', many: 'kroků' });

/** Název kroku bez jména a se jménem v pádě, který věta chce. */
const subject = (plain: string, named: (forms: NameForms) => string) => ({ plain, named });

/**
 * Texty přihrádky Co udělala Bára (#291, návrh 11h): „Vše“, „Odeslala“, „Zahodila“,
 * „Dnes · 11 kroků“, „schválil jsi ty“, „zahodila, …“ a „vrátil jsi, nic neodešlo“ jsou z návrhu.
 * Názvy kroků, slova stavů a důvodů a věty o nevráceném kroku jsou volby agenta k #291.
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
   * Co krok byl: příkaz (`command`), jinak zpráva, kterou nese, jinak druh návrhu, ze kterého vznikl
   * (`proposal.type`). Název se jménem zákazníka v pádě, který věta chce.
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
    set_weekend_reminders: subject('Připomínky termínů o víkendu', () => 'Připomínky termínů o víkendu'),
    approval: subject('Návrh ke schválení', ({ accusative }) => `Návrh pro ${accusative}`),
    question: subject('Otázka pro tebe', ({ genitive }) => `Otázka ohledně ${genitive}`),
    notice: subject('Oznámení pro tebe', ({ dative }) => `Oznámení kvůli ${dative}`),
  },
  /** Krok, jehož příkaz aplikace nezná. */
  unknownSubject: subject('Krok', ({ accusative }) => `Krok pro ${accusative}`),
  /** Zákazník bez tvarů jména: název kroku a jméno, jak je. */
  unnamed: (what: string, name: string) => `${what} · ${name}`,
  /** Jak řemeslník vyřídil návrh, ze kterého krok vznikl (`pending`: ještě nevyřídil). */
  proposal: {
    pending: 'čeká na tebe',
    approved: 'schválil jsi ty',
    declined: 'zamítl jsi',
    answered: 'odpověděl jsi',
    withdrawn: 'už nebyl potřeba',
    failed: 'nakonec nešel provést',
  } satisfies Record<components['schemas']['SettlementOutcome'] | 'pending', string>,
  /** Proč příkaz kroku neprošel; provedený a rozpracovaný nic neříkají. */
  outcome: {
    pending: null,
    ok: null,
    rejected: 'nešlo to udělat',
    rejected_hard_limit: 'narazila na pevnou hranici',
    rejected_signature: 'chyběl tvůj podpis',
    conflict: 'mezitím se to změnilo',
  } satisfies Record<components['schemas']['Outcome'], string | null>,
  /** Kde je zpráva, kterou krok nese; staženou říká `withdrawn` i s důvodem. */
  message: {
    queued: 'čeká na odeslání',
    dispatching: 'právě odchází',
    sent: 'poslala',
    delivered: 'poslala, doručeno',
    read: 'poslala, přečteno',
    failed: 'nedošla',
    unknown: 'poslala, nevím, jestli došla',
    undone: 'vrátil jsi, nic neodešlo',
  } satisfies Record<Exclude<components['schemas']['OutboundStatus'], 'withdrawn'>, string>,
  withdrawn: (because: string | null) => (because === null ? 'nakonec neposlala' : `nakonec neposlala, protože ${because}`),
  /** Proč dispečer zprávu stáhl (`status_reason`); důvod, který aplikace nezná, se neříká. */
  withdrawnBecause: {
    customer_wrote: 'zákazník mezitím napsal',
    expired: 'čekala moc dlouho',
    past_valid_until: 'už to neplatilo',
    appointment_not_agreed: 'termín už nebyl domluvený',
    initiated_limit: 'by překročila denní strop zpráv',
    initiation_closed: 'jsi jí psaní zákazníkům sama od sebe vypnul',
    room_unassigned: 'se zpráva vrátila do původní místnosti',
  } as Readonly<Record<string, string>>,
  /** Vrácení, které server odmítl (`code`); jiný kód řekne větou ze serveru. */
  undoRefused: {
    already_dispatched: 'Už je na cestě k zákazníkovi, vrátit ji nejde.',
    not_queued: 'Tahle zpráva už nečeká na odeslání, vrátit ji nejde.',
  } as Readonly<Record<string, string>>,
  undone: 'Vráceno, nic neodešlo.',
} as const;
