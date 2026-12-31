import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { amountOf, decimalOf, percentOf } from '@/text/figures';

const texts = proposalTexts.document;

/**
 * Položka dokladu, jak ji karta ukáže: název, „24 m² × 350 Kč“, sazba, příznak odhadu sazby a částka položky.
 * Řádek slevy (`discount`, #2444) tvoří server: má jen název, sazbu a zápornou částku a upravit ho nejde.
 */
export type DocumentLine = {
  readonly name: string;
  readonly quantity?: string;
  readonly vat?: string;
  readonly estimated: boolean;
  readonly discount: boolean;
  readonly total: string;
};

/** Položky bez řádků slev: jen ty jde upravit a jen ty se počítají jako položky. */
export const itemsOf = (lines: readonly DocumentLine[]): readonly DocumentLine[] => lines.filter(({ discount }) => !discount);

/** Řádek rekapitulace DPH: sazba, základ a daň. */
export type DocumentRecap = { readonly vat: string; readonly base: string; readonly tax: string };

/** Popisek a hodnota v souhrnu dokladu („Základ“, „7 600 Kč“); bez hodnoty je popisek celá věta (upozornění). */
export type DocumentFigure = { readonly label: string; readonly value?: string };

/** Co karta z náhledu dokladu ukáže; všechny částky jsou z API, karta je jen zapíše. */
export type DocumentFigures = {
  readonly lines: readonly DocumentLine[];
  readonly recap: readonly DocumentRecap[];
  /** Základ a DPH celkem (jen u plátce), celkem (jen když se liší od částky k úhradě, ta je v patičce karty jednou) a zaokrouhlení (jen když není nulové). */
  readonly sums: readonly DocumentFigure[];
};

type Json = Readonly<Record<string, unknown>>;

export const objectOf = (value: unknown): Json | undefined => (typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Json) : undefined);

export const isAmount = (value: unknown): value is number => Number.isInteger(value);

/** Pole objektů, nebo `undefined`, když jediný prvek objektem není. */
export function objectsOf(value: unknown): readonly Json[] | undefined {
  if (!Array.isArray(value)) return undefined;
  const objects = value.map(objectOf);

  return objects.every((each) => each !== undefined) ? (objects as Json[]) : undefined;
}

/** Množství s jednotkou („24 m²“); jednotku, kterou aplikace nezná, vynechá. */
function quantityOf(quantity: string, unit: unknown): string {
  const label = typeof unit === 'string' && Object.hasOwn(texts.units, unit) ? texts.units[unit] : undefined;

  return label === undefined ? quantity : `${quantity} ${label}`;
}

function lineOf(untaxed: boolean, { name, quantity, unit, unit_price: unitPrice, vat_rate_bp: rate, vat_estimated: estimated, total, discount }: Json): DocumentLine | undefined {
  const amount = typeof quantity === 'string' ? decimalOf(quantity) : undefined;
  if (typeof name !== 'string' || amount === undefined || !isAmount(unitPrice) || !isAmount(rate) || !isAmount(total)) return undefined;

  return {
    name,
    ...(discount === true ? {} : { quantity: texts.line(quantityOf(amount, unit), amountOf(unitPrice)) }),
    ...(untaxed ? {} : { vat: texts.vat(percentOf(rate)) }),
    estimated: estimated === true,
    discount: discount === true,
    total: amountOf(total),
  };
}

function recapOf({ vat_rate_bp: rate, base, vat }: Json): DocumentRecap | undefined {
  if (!isAmount(rate) || !isAmount(base) || !isAmount(vat)) return undefined;

  return { vat: texts.vat(percentOf(rate)), base: texts.recapBase(amountOf(base)), tax: amountOf(vat) };
}

/**
 * Doklad neplátce DPH: každý řádek rekapitulace je v režimu `non_payer` (server u něj posílá sazbu 0 a daň 0).
 * Karta pak sazbu, rekapitulaci ani „DPH celkem“ neukáže, ať neplátce nevypadá jako plátce s nulovou daní.
 */
const isNonPayer = (recap: readonly Json[]): boolean => recap.length > 0 && recap.every(({ vat_mode: mode }) => mode === 'non_payer');

/** Všechny prvky přečtené, nebo `undefined`, když jediný nejde přečíst: polovičatý obsah karta neukáže. */
export function allOf<Item>(items: readonly Json[], read: (item: Json, index: number) => Item | undefined): readonly Item[] | undefined {
  const results = items.map(read);

  return results.every((each) => each !== undefined) ? (results as Item[]) : undefined;
}

/**
 * Položky, rekapitulace DPH a součty z náhledu dokladu (`preview` vstupu karty, tvar `DocumentTotals` na serveru:
 * `lines`, `recap`, `base`, `vat`, `total`, `cash_rounding`). Náhled je v kontraktu volný objekt, čte se proto
 * opatrně: chybí-li cokoli, co karta ukazuje, nebo doklad nemá položky, je výsledek `undefined` a karta položky
 * neukáže vůbec, ne napůl. Nic se nepočítá: každá částka je z API.
 */
export function documentFigures(preview: Json, payable: number): DocumentFigures | undefined {
  const { base, vat, total, cash_rounding: rounding } = preview;
  const lineItems = objectsOf(preview.lines);
  const recapItems = objectsOf(preview.recap);
  const untaxed = recapItems !== undefined && isNonPayer(recapItems);
  const lines = lineItems && allOf(lineItems, (line) => lineOf(untaxed, line));
  const recap = recapItems && allOf(recapItems, recapOf);
  if (lines === undefined || lines.length === 0 || recap === undefined || !isAmount(base) || !isAmount(vat) || !isAmount(total)) return undefined;
  const sums = [
    ...(untaxed ? [] : [{ label: texts.base, value: amountOf(base) }, { label: texts.vatTotal, value: amountOf(vat) }]),
    ...(total === payable ? [] : [{ label: texts.total, value: amountOf(total) }]),
    ...(isAmount(rounding) && rounding !== 0 ? [{ label: texts.cashRounding, value: amountOf(rounding) }] : []),
  ];

  return { lines, recap: untaxed ? [] : recap, sums };
}
