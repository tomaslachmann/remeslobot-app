import { View } from 'react-native';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { Orb } from '@/ui/identity/orb/Orb';
import { barSizes } from '@/ui/theme';

/** Malá koule na začátku pole: dotaz jde Báře. Čtečka ji přeskočí, čte popisek pole. */
function OrbLeading() {
  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Orb size="bar" />
    </View>
  );
}

/**
 * Hledání přes Báru v Šuplíku (návrh „Hledání přes Báru“, 12a „Klid“): v Šuplíku se nehledá
 * filtrem, lišta s malou koulí pošle dotaz Báře.
 */
export const searchKind = {
  placeholder: ({ forms }: Assistant) => `Zeptej se ${forms.genitive}, najde to za tebe`,
  Leading: OrbLeading,
  paddingStart: barSizes.orbPaddingStart,
  placeholderMaxScale: 1,
} as const;
