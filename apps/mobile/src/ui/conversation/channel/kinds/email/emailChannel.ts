import type { ChannelKind } from '../../channelKind';

/**
 * E-mail v historii místnosti (#183). Návrh ho v popisku nekreslí a ikona není rozhodnutá
 * (rozhodnutí manažera k #183: ikonu si nevymýšlet), proto má zatím jen slovo „e-mail“. Ikona
 * přibude sem, až ji návrh nakreslí (`email` v `icons.ts` pro kanál potvrzená není).
 */
export const emailChannel: ChannelKind = { label: 'e-mail' };
