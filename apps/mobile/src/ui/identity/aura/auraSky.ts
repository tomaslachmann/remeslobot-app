import { colors, type AuraSky } from '../../theme';
import type { AuraBlend } from './auraPhases';
import { mixSkies } from './sky/mixSkies';

/** Jedna obloha aury pro prolínání dvou fází (návrh 8c). */
export function auraSkyAt(blend: AuraBlend): AuraSky {
  return mixSkies(colors.aura[blend.from.sky], colors.aura[blend.to.sky], blend.mix);
}
