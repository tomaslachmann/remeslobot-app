import type { ViewStyle } from 'react-native';
import { auraShape, type AuraSky } from '../../theme';

/**
 * Obloha jako `backgroundImage` Reactu Native: eliptický přechod od horního okraje, CSS
 * `radial-gradient(150% 36% at 50% 0%, …)` z prototypu obrazovky dne.
 * https://reactnative.dev/docs/view-style-props#backgroundimage
 * Velikost elipsy jako objekt `{ x, y }` dokumentace 0.88 neuvádí, zdroj ji ale podporuje
 * (`RadialGradientSize` v `StyleSheetTypes`, zpracování v `processBackgroundImage.js`).
 */
export function auraBackground(sky: AuraSky): ViewStyle['backgroundImage'] {
  return [
    {
      type: 'radial-gradient',
      shape: 'ellipse',
      size: auraShape,
      position: { top: '0%', left: '50%' },
      colorStops: sky.stops.map(({ color, at }) => ({ color, positions: [`${at * 100}%`] })),
    },
  ];
}
