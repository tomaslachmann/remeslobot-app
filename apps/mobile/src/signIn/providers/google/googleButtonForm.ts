import type { TextStyle } from 'react-native';
import type { FramePadding } from '../../../ui/controls/frame/frameStyle';

/**
 * Tlačítko „Sign in with Google“ pro iOS podle pravidel značky Google (Sign in with Google
 * branding guidelines) při výšce 44: logo „G“ 20, vlevo 16, mezi logem a textem 12, vpravo 16,
 * písmo 14/20 v řezu Medium. Tlačítko se smí zvětšit, jen se musí zachovat poměry.
 */
export const googleButtonSpec = { height: 44, logo: 20, paddingStart: 16, gap: 12, paddingEnd: 16, fontSize: 14, lineHeight: 20 } as const;

/** Rozměry tlačítka Google ve výšce: logo, odsazení, mezera a velikost písma (rodinu dává `useGoogleSans`). */
export type GoogleButtonForm = {
  readonly height: number;
  readonly logo: number;
  readonly padding: FramePadding;
  readonly gap: number;
  readonly label: TextStyle;
};

/**
 * Rozměry z pravidel Google zvětšené na výšku tlačítka (naše L 52, ať je Google stejně
 * výrazný jako ostatní tlačítka přihlášení). Zaokrouhlí se na celé body.
 */
export function googleButtonForm(height: number): GoogleButtonForm {
  const scale = height / googleButtonSpec.height;
  const at = (value: number) => Math.round(value * scale);

  return {
    height,
    logo: at(googleButtonSpec.logo),
    padding: { start: at(googleButtonSpec.paddingStart), end: at(googleButtonSpec.paddingEnd) },
    gap: at(googleButtonSpec.gap),
    label: { fontSize: at(googleButtonSpec.fontSize), lineHeight: at(googleButtonSpec.lineHeight) },
  };
}
