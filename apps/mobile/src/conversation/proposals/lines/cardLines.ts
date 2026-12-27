import { createContext } from 'react';
import { unitCatalog, type components, type Unit } from '@remeslobot/contracts';
import { objectOf, objectsOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';

/** Položka karty, jak ji server bere při úpravě (`CardLinesRequest` z kontraktu). */
export type CardLine = components['schemas']['CardLinesRequest']['lines'][number];

/** Co server vrátí po úpravě položek: verze konceptu, nová karta (`null`, když koncept vystavit nejde) a důvody. */
export type RevisedCard = components['schemas']['RevisedCardResource'];

/** Kód sazby DPH, jak ho vypisuje kontrakt z tabulky sazeb na serveru (#1979). */
export type VatCode = NonNullable<CardLine['vat_code']>;

/**
 * Kódy sazeb, které smí řemeslník na kartě zvolit, v pořadí nabídky (neplátce má `null` a sazbu nemění).
 * Kód mimo výčet kontraktu neprojde kontrolou typů.
 */
export const vatCodes = ['standard', 'reduced'] as const satisfies readonly VatCode[];

const isUnit = (value: unknown): value is Unit => typeof value === 'string' && Object.hasOwn(unitCatalog, value);

/**
 * Položky z `preview.lines` vstupu karty tak, jak je server při úpravě chce zpět (název, množství, jednotka, cena
 * v haléřích, kód sazby). Nic se nepočítá. Co nejde přečíst, je `undefined`: karta se pak neupravuje vůbec, ať se
 * neposílá položka, kterou aplikace nechápe. Řádky slev (`discount`, #2444) se neposílají: nejsou to položky a server
 * je po úpravě dopočítá sám.
 */
export function cardLinesOf(preview: unknown): readonly CardLine[] | undefined {
  const items = objectsOf(objectOf(preview)?.lines)?.filter(({ discount }) => discount !== true);
  const lines = items?.map(({ name, quantity, unit, unit_price: price, vat_code: vat }): CardLine | undefined =>
    typeof name === 'string' && typeof quantity === 'string' && isUnit(unit) && Number.isInteger(price) && typeof price === 'number' && (vat === null || typeof vat === 'string')
      ? { name, quantity, unit, unit_price: price, vat_code: vat as CardLine['vat_code'] } // kód mimo výčet (novější server) se vrací beze změny
      : undefined,
  );

  return lines?.every((line) => line !== undefined) && lines.length > 0 ? (lines as CardLine[]) : undefined;
}

/** Položky karty ve tvaru pro server a verze, nad kterou je karta (`expected_version` ve vstupu karty). */
export type EditableCardLines = { readonly lines: readonly CardLine[]; readonly expectedVersion: number };

/**
 * Položky a verze, které karta při úpravě pošle serveru (faktura #1490, nabídka #1536); bez verze nebo čitelných
 * položek se karta neupravuje.
 */
export function editableOf(input: ProposalAnswer): EditableCardLines | undefined {
  const lines = cardLinesOf(input.preview);
  const version = input.expected_version;

  return lines !== undefined && typeof version === 'number' && Number.isInteger(version) ? { lines, expectedVersion: version } : undefined;
}

/** Tytéž položky, jen položka `index` je nahrazená. */
export const withLine = (lines: readonly CardLine[], index: number, line: CardLine): CardLine[] => lines.map((each, at) => (at === index ? line : each));

/**
 * Úprava položek přímo na kartě: co karta smí poslat serveru a jestli právě něco odchází. Dává ji
 * rozhovor kartě (`ProposalCard`); karta, která ji nemá (příběh, náhled), položky jen ukazuje.
 * `revise` vrátí `true`, když server úpravu vzal, jinak důvod ukáže karta a pole zůstane otevřené.
 */
export type CardLinesEditing = {
  readonly busy: boolean;
  readonly revise: (expectedVersion: number, lines: readonly CardLine[]) => Promise<boolean>;
};

export const CardLinesContext = createContext<CardLinesEditing | null>(null);
