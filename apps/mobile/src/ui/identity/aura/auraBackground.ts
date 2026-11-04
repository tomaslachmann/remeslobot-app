import type { ViewStyle } from 'react-native';
import type { AuraSky } from '../../theme';

/**
 * Obloha jako `backgroundImage` Reactu Native (eliptický přechod od horního okraje), tvar
 * odpovídá CSS z návrhu 8c `radial-gradient(150% 58% at 50% 0%, …)`.
 * https://reactnative.dev/docs/view-style-props#backgroundimage
 */
export function auraBackground(sky: AuraSky): ViewStyle['backgroundImage'] {
  return [
    {
      type: 'radial-gradient',
      shape: 'ellipse',
      size: sky.size,
      position: { top: '0%', left: '50%' },
      colorStops: sky.stops.map(({ color, at }) => ({ color, positions: [`${at * 100}%`] })),
    },
  ];
}
