import type { StateKinds, StateProps } from '../../../kinds/stateSwitch';
import { MissingPriceItem, type MissingPriceItemProps } from './missing/MissingPriceItem';
import { PricedItem, type PricedItemProps } from './priced/PricedItem';

/** Co která podoba položky potřebuje. */
type KindProps = { priced: PricedItemProps; missing: MissingPriceItemProps };

/** Vlastnosti položky ceníku v podobě `state`: každá podoba chce svoje údaje. */
export type PriceListItemRowProps = StateProps<KindProps>;

/**
 * Registr podob položky ceníku (obrazovka 11f, rozhodnutí manažera k #427): s cenou, nebo
 * bez ceny. Nová podoba = nový modul a záznam tady.
 */
export const priceItemKinds: StateKinds<KindProps> = {
  priced: PricedItem,
  missing: MissingPriceItem,
};
