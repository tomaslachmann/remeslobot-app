import { identitySizes } from '@/ui/theme';

/** Velikost koule Báry i avataru člověka: 96 / 48 / 40 / 18 (návrh „Identita“). */
export type IdentitySize = keyof typeof identitySizes;

export const identitySizeNames = Object.keys(identitySizes) as IdentitySize[];
