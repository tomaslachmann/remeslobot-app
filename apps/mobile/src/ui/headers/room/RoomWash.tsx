import { StyleSheet, View } from 'react-native';
import { colors, personSoftFill, roomHeaderSizes } from '../../theme';

type Props = {
  /** Stabilní ID člověka z API: podklad je v jeho barvě, stejné jako jeho bublina. */
  personId: string;
};

/**
 * Podklad místnosti (17a): světlá barva člověka nahoře, do 260 vybledne do papíru. Stojí za
 * hlavičkou a historií, je jen ozdoba, čtečka ho přeskočí.
 */
export function RoomWash({ personId }: Props) {
  const colorStops = [personSoftFill(personId), colors.fill.paper].map((color) => ({ color }));

  return (
    <View
      pointerEvents="none"
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      style={[styles.wash, { backgroundImage: [{ type: 'linear-gradient', direction: 'to bottom', colorStops }] }]}
    />
  );
}

const styles = StyleSheet.create({ wash: { position: 'absolute', top: 0, left: 0, right: 0, height: roomHeaderSizes.washHeight } });
