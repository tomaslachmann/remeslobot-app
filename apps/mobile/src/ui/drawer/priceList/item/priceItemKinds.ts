import type { ComponentType } from 'react';
import { MissingPriceItem, type MissingPriceItemProps } from './missing/MissingPriceItem';
import { PricedItem, type PricedItemProps } from './priced/PricedItem';

/** Co která podoba položky potřebuje. */
type KindProps = { priced: PricedItemProps; missing: MissingPriceItemProps };

export type PriceItemKindName = keyof KindProps;

/** Vlastnosti položky ceníku v podobě `state`: každá podoba chce svoje údaje. */
export type PriceListItemRowProps = { [Kind in PriceItemKindName]: { readonly state: Kind } & KindProps[Kind] }[PriceItemKindName];

/**
 * Registr podob položky ceníku (obrazovka 11f, rozhodnutí manažera k #427): s cenou, nebo
 * bez ceny. Nová podoba = nový modul a záznam tady.
 */
export const priceItemKinds: { readonly [Kind in PriceItemKindName]: ComponentType<KindProps[Kind]> } = {
  priced: PricedItem,
  missing: MissingPriceItem,
};
