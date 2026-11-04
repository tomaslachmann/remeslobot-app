import { colors, personColor, type ColorPair } from '../../theme';

/**
 * Registr druhů avataru (návrh „Identita“). Každý druh si řekne, co o člověku potřebuje:
 * člověk má barvu z otisku svého ID (8a) a text tmavým odstínem téže barvy (8b, pravidlo 2).
 * Vlastní avatar uživatele („FH“ v návrhu) nepotřebuje nic: je to inkoust s bílými
 * iniciálami, protože to nejsi jiný člověk, ale ty sám (rozhodnutí zakladatele k #424).
 * Nový druh = nový záznam, avatar se podle druhu nevětví.
 */
const kinds = {
  person: { tone: ({ personId }: { readonly personId: string }) => personColor(personId) },
  self: { tone: () => ({ background: colors.fill.ink, foreground: colors.text.onInk }) },
} as const;

export type AvatarKindName = keyof typeof kinds;

/** Co druh avataru potřebuje znát (u člověka jeho ID, u vlastního avataru nic). */
export type AvatarInput<Kind extends AvatarKindName> = Parameters<(typeof kinds)[Kind]['tone']> extends [infer Input] ? Input : object;

/** Druh avataru: barva kolečka a iniciál z toho, co druh potřebuje. */
export type AvatarKind<Input> = { readonly tone: (input: Input) => ColorPair };

export const avatarKinds: { readonly [Kind in AvatarKindName]: AvatarKind<AvatarInput<Kind>> } = kinds;

/** Barva avataru druhu `kind`. */
export function avatarTone<Kind extends AvatarKindName>(kind: Kind, input: AvatarInput<Kind>): ColorPair {
  return avatarKinds[kind].tone(input);
}
