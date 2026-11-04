import { colors } from '../../theme';
import type { TextPair } from '../../theme/colors/textPairs';
import { buttonVariants } from './buttonVariants';

/**
 * Popisek a podklad každé varianty v klidu (i „pracuju“ a jeho indikátor) a při stisku; test
 * kontrastu i příběh berou dvojice odsud. Odkaz nemá vlastní podklad, stojí na papíru.
 * Vypnuté tlačítko tu není: WCAG 1.4.3 neaktivní ovládací prvky z požadavku na kontrast
 * vyjímá a návrh je tak kreslí.
 */
export const buttonTextPairs: readonly TextPair[] = Object.entries(buttonVariants).flatMap(([variant, looks]) =>
  (['idle', 'pressed'] as const).map((state) => ({
    name: `tlačítko ${variant} (${state})`,
    foreground: looks[state].label,
    background: looks[state].background ?? colors.fill.paper,
  })),
);
