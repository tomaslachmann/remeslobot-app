import type { IconName } from '@/ui/icon/icons';
import { colors, type TextColor } from '@/ui/theme';

/** Krok kapitoly: co se stalo a kdy (hotový krok), nebo na co čeká (čekající krok). */
export type ChapterStep = {
  readonly state: StepStateName;
  /** Krok s podrobností („Zaměření · 24,6 m²“). */
  readonly label: string;
  /** U hotového kroku datum („29. 10.“), u čekajícího důvod („čeká na souhlas“). */
  readonly note: string;
  /** Ťuknutí na krok (např. otevře rozhovor u té věci); bez něj je krok jen čtený a není tlačítko. */
  readonly onPress?: () => void;
};

/** Vzhled stavu kroku: ikona, barva ikony a textu a věta pro čtečku. */
export type StepState = {
  readonly icon: IconName;
  readonly tint: TextColor;
  readonly spoken: (step: Pick<ChapterStep, 'label' | 'note'>) => string;
};

/**
 * Registr stavů kroku kapitoly (návrh „Kapitola (zakázka)“): hotový krok má plnou fajfku
 * a datum, čekající je šedý s prázdným kolečkem a důvodem. Ikona je ozdoba, proto čtečka
 * u hotového kroku slyší slovo „hotovo“ (volba agenta, návrh čtečku nekreslí).
 */
export const stepStates = {
  done: { icon: 'checkCircle', tint: colors.text.ink, spoken: ({ label, note }) => `${label}, hotovo ${note}` },
  waiting: { icon: 'circleLine', tint: colors.text.gray, spoken: ({ label, note }) => `${label}, ${note}` },
} as const satisfies Record<string, StepState>;

export type StepStateName = keyof typeof stepStates;
