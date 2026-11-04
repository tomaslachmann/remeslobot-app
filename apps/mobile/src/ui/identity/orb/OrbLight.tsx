import { memo, useId } from 'react';
import Svg, { Circle, Defs, RadialGradient, Stop } from 'react-native-svg';
import { colors, emberPlaces } from '../../theme';

const highlight = emberPlaces.orb(colors.orb.highlight);

type Props = { size: number; light: { cx: number; cy: number; r: number } };

/** Světlo na kouli vlevo nahoře; neotáčí se s přechodem. */
export const OrbLight = memo(function OrbLight({ size, light }: Props) {
  const gradientId = `orb-light-${useId().replace(/[^A-Za-z0-9_-]/g, '')}`;

  return (
    <Svg width={size} height={size} style={{ position: 'absolute' }}>
      <Defs>
        <RadialGradient id={gradientId} gradientUnits="userSpaceOnUse" cx={light.cx} cy={light.cy} r={light.r} fx={light.cx} fy={light.cy}>
          <Stop offset={0} stopColor={highlight} stopOpacity={colors.orb.highlightOpacity} />
          <Stop offset={1} stopColor={highlight} stopOpacity={0} />
        </RadialGradient>
      </Defs>
      <Circle cx={size / 2} cy={size / 2} r={size / 2} fill={`url(#${gradientId})`} />
    </Svg>
  );
});
