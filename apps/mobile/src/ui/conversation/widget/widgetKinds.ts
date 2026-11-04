import { cardKind } from './kinds/card/cardKind';
import { quietKind } from './kinds/quiet/quietKind';
import { traceKind } from './kinds/trace/traceKind';
import type { WidgetKind } from './widgetKind';

/**
 * Registr druhů widgetu (návrh „Widget“): karta, tichá varianta a stopa. Nový druh = nový
 * modul a záznam tady, widget se podle druhu nevětví.
 */
const kinds = { card: cardKind, quiet: quietKind, trace: traceKind } as const;

export type WidgetKindName = keyof typeof kinds;

type Contents = { [Kind in WidgetKindName]: (typeof kinds)[Kind] extends WidgetKind<infer Content extends object> ? Content : never };

/** Vstup obsahu druhu (řádky a součet karty, věta tiché varianty, text a vrácení stopy). */
export type WidgetContent<Kind extends WidgetKindName> = Contents[Kind];

export const widgetKinds: { readonly [Kind in WidgetKindName]: WidgetKind<WidgetContent<Kind>> } = kinds;
