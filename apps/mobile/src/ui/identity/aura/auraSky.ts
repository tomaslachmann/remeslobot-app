import { colors, mixSkies, type AuraSky } from '../../theme';
import type { AuraBlend } from './auraPhases';

/** Jedna obloha aury pro prolínání dvou fází (návrh 8c). */
export function auraSkyAt(blend: AuraBlend): AuraSky {
  return mixSkies(colors.aura[blend.from.sky], colors.aura[blend.to.sky], blend.mix);
}
