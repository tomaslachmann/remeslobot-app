import { amountOf } from '@/text/figures';

/** Částka v haléřích jako text pro člověka („100 Kč“). */
const money = (hellers: number, currency?: string) => amountOf(hellers, currency);

/** Co dostane zákazník v úsporném režimu (příběh 150): stejné ve všech důvodech. */
const customersAcknowledged = 'Zákazníkům zatím jen potvrdí, že zpráva došla, a zprávy předá tobě.';

/**
 * Texty obrazovky Účet (#315, návrh 22a) a obrazovky pro uživatele bez firmy. Tykání. Vše, co čtou
 * oko i čtečka, je tady; kód texty neskládá z přirozeného jazyka, jen dosadí čísla a částky.
 */
export const accountTexts = {
  title: 'Účet',
  /** Odkaz pod dlaždicemi celého šuplíku (návrh 10b) a pilulka zpět z Účtu. */
  entry: 'Účet a předplatné',
  back: 'Šuplík',
  loading: 'Načítám účet',
  retry: 'Zkusit znovu',

  /**
   * Název tarifu podle jména z API (CONTEXT: Tarif „Parťák“; návrh 22a kreslí „Pilotní tarif“). Tarif,
   * který aplikace nezná (novější server), je jen „Tarif“. Dnes je jediný tarif `assistant` (#1639 přidá další).
   */
  plans: { assistant: 'Tarif Parťák' } as Readonly<Record<string, string>>,
  unknownPlan: 'Tarif',

  minutesTitle: 'Minuty tento měsíc',
  minutesValue: (used: number, included: number) => `${used} / ${included}`,
  minutesSpoken: (used: number, included: number) => `použito ${used}, v ceně ${included}`,
  overageCapTitle: 'Strop doplatku',
  overageCapNote: 'Změníš ho přes Báru.',

  spendTitle: 'Útrata za AI tento měsíc',
  spendValue: (spent: number, hardCap: number) => `${money(spent)} / ${money(hardCap)}`,
  spendSpoken: (spent: number, hardCap: number) => `${money(spent)} ze stropu ${money(hardCap)}`,
  spendCaps: (softCap: number, hardCap: number) => `Od ${money(softCap)} se šetří, od ${money(hardCap)} je úsporný režim.`,
  spendUnknown: 'Útratu teď nejde spočítat, chybí kurz ČNB.',

  paymentTitle: 'Platba',
  /** Období platby podle jména z API; neznámé období se nevypíše. */
  periods: { month: 'měsíčně', year: 'ročně' } as Readonly<Record<string, string>>,
  paymentValue: (withVat: number, currency: string, period: string | undefined) => `${money(withVat, currency)} s DPH${period === undefined ? '' : ` ${period}`}`,
  paymentWithoutVat: (price: number, currency: string) => `${money(price, currency)} bez DPH`,
  trialEnds: (date: string) => `Zkušební období do ${date}`,

  /** Stav firmy (běží, šetří, úsporný režim): slovo na odznaku dá druh odznaku, tady je věta pod ním. */
  states: {
    running: null,
    saving: 'Šetří se: diktát se zpracuje až po domluvení a práce na pozadí je omezená. Zákazníkům se odpovídá dál jako obvykle.',
  },
  /** Proč je firma v úsporném režimu, podle důvodu z API (`mode_reason`); neznámý důvod řekne jen, co dostane zákazník. */
  reducedReasons: {
    hard_cap: `Útrata za AI dosáhla tvrdého stropu. ${customersAcknowledged} Začátkem dalšího měsíce se to samo vrátí.`,
    trial_end: `Skončilo zkušební období. ${customersAcknowledged}`,
    payment_failed: `Neprošla platba předplatného. ${customersAcknowledged}`,
  } as Readonly<Record<string, string>>,
  reducedUnknown: customersAcknowledged,

  documentsTitle: 'Dokumenty',

  signOut: 'Odhlásit se',
  signOutTitle: 'Odhlásit tenhle telefon?',
  signOutLead: 'Oznámení sem chodit přestanou. Přihlásit se můžeš zase kdykoli.',
  signOutConfirm: 'Odhlásit',
  signOutCancel: 'Zrušit',

  noCompanyTitle: 'Zatím nemáš žádnou firmu.',
  noCompanyLead: 'Tenhle účet nepatří k žádné firmě, takže tu Bára nemá co dělat. Když je to špatný účet, odhlas se a přihlas se tím správným.',
} as const;
