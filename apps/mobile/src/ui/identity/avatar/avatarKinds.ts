import { colors, personColor, type ColorPair } from '../../theme';

/** Druh avataru: barva kolečka a iniciál podle ID člověka. */
export type AvatarKind = { readonly tone: (personId: string) => ColorPair };

/**
 * Registr druhů avataru (návrh „Identita“). Člověk má barvu z otisku svého ID (8a) a text
 * tmavým odstínem téže barvy (8b, pravidlo 2). Vlastní avatar uživatele („FH“ v návrhu) je
 * inkoust s bílými iniciálami: není to barva člověka, ale ty sám (rozhodnutí zakladatele
 * k #424). Nový druh = nový záznam, avatar se podle druhu nevětví.
 */
export const avatarKinds = {
  person: { tone: personColor },
  self: { tone: (_personId: string) => ({ background: colors.fill.ink, foreground: colors.text.onInk }) },
} as const satisfies Record<string, AvatarKind>;

export type AvatarKindName = keyof typeof avatarKinds;
