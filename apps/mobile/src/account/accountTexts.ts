import { countForm } from '@/text/countForm';
import { amountOf } from '@/text/figures';
import type { Assistant, ByAssistant } from '@/ui/identity/assistant/assistantIdentity';

/** Částka v haléřích jako text pro člověka („100 Kč“). */
const money = (hellers: number, currency?: string) => amountOf(hellers, currency);

/** Co dostane zákazník v úsporném režimu (příběh 150): stejné ve všech důvodech; jméno parťáka je z API (#457). */
const customersAcknowledged = ({ name }: Assistant) => `${name} zákazníkům zatím jen potvrdí, že zpráva došla, a zprávy předá tobě.`;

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

  /**
   * Minuty v ceně tarifu (zakladatel 20. 12. 2026: „Jen „30 minut v ceně“ (Doporučeno)“). Spotřeba se neukazuje,
   * dokud ji server neměří: REST přehled zatím nenese, jestli se minuty měří, a `used` je do #321 vždy 0.
   * TODO(#321): až přehled ponese, že se minuty měří (jako nástroj Báry `minutes.counted`), vrátit „použito z“ a proužek.
   */
  minutesIncluded: (included: number) => countForm(included, { zero: 'Žádné minuty v ceně', one: 'minuta v ceně', few: 'minuty v ceně', many: 'minut v ceně' }),
  overageCapTitle: 'Strop doplatku',
  overageCapNote: ({ forms }: Assistant) => `Změníš ho přes ${forms.accusative}.`,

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
    hard_cap: (assistant) => `Útrata za AI dosáhla tvrdého stropu. ${customersAcknowledged(assistant)} Začátkem dalšího měsíce se to samo vrátí.`,
    trial_end: (assistant) => `Skončilo zkušební období. ${customersAcknowledged(assistant)}`,
    payment_failed: (assistant) => `Neprošla platba předplatného. ${customersAcknowledged(assistant)}`,
    account_deletion: (assistant) => `Účet je ke smazání. ${customersAcknowledged(assistant)}`,
  } as Readonly<Record<string, ByAssistant>>,
  reducedUnknown: customersAcknowledged,

  documentsTitle: 'Dokumenty',

  signOut: 'Odhlásit se',
  signOutTitle: 'Odhlásit tenhle telefon?',
  signOutLead: 'Oznámení sem chodit přestanou. Přihlásit se můžeš zase kdykoli.',
  signOutConfirm: 'Odhlásit',
  signOutCancel: 'Zrušit',

  noCompanyTitle: 'Zatím nemáš žádnou firmu.',
  noCompanyLead: ({ name }: Assistant) => `Tenhle účet nepatří k žádné firmě, takže tu ${name} nemá co dělat. Když je to špatný účet, odhlas se a přihlas se tím správným.`,
} as const;
