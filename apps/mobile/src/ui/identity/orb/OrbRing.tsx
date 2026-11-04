import { memo, useId } from 'react';
import Svg, { Defs, FeGaussianBlur, Filter, G, Path } from 'react-native-svg';
import { colors, emberPlaces } from '../../theme';
import { conicWedges } from './conicWedges';
import { wedgePath } from './orbGeometry';

/** Výsečí je dost na to, aby po rozmazání nebyly hrany vidět ani u koule 96. */
const wedgeCount = 72;

/** O kolik stupňů výseč přesahuje sousední, aby mezi nimi neprosvítala mezera. */
const seam = 0.6;

const wedges = conicWedges(colors.orb.ring.map(emberPlaces.orb), wedgeCount);

type Props = { size: number; blur: number };

/** Rozmazaný kuželový přechod koule (čtverec přesahující kouli; ořízne ho koule). */
export const OrbRing = memo(function OrbRing({ size, blur }: Props) {
  const filterId = `orb-blur-${useId().replace(/[^A-Za-z0-9_-]/g, '')}`;
  const center = size / 2;
  // Výseče sahají až do rohů čtverce, aby rozmazání na okraji koule nebralo průhlednou barvu.
  const radius = center * Math.SQRT2;

  return (
    <Svg width={size} height={size}>
      <Defs>
        <Filter id={filterId} x="-20%" y="-20%" width="140%" height="140%">
          <FeGaussianBlur stdDeviation={blur} />
        </Filter>
      </Defs>
      <G filter={`url(#${filterId})`}>
        {wedges.map((wedge) => (
          <Path key={wedge.from} d={wedgePath(center, radius, wedge.from, wedge.to + seam)} fill={wedge.fill} />
        ))}
      </G>
    </Svg>
  );
});
