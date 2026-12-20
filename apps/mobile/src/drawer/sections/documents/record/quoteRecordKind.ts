import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { documentSubtitle } from '../documentDate';

/**
 * Záznam nabídky (`quotes`) v přihrádce Doklady: podtitulek z věty ze serveru a data „platí do“ / „platnost skončila“
 * slovy (`documentSubtitle`), u konceptu slovo Koncept vpravo. Detail nabídky zatím není, řádek se čte a nikam nevede.
 * TODO(#292): detail nabídky se všemi verzemi a příběhem (díl c) přidá `detailHref` a stav nabídky slovem.
 */
export const quoteRecordKind: RecordKindModule = {
  kind: 'quotes',
  subtitle: documentSubtitle,
  trailing: ({ status }) => (status === 'draft' ? { kind: 'badge', badge: 'draft' } : undefined),
};
