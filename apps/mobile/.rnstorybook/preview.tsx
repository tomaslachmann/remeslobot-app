import type { Preview } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { colors, spacing } from '../src/ui/theme';

/**
 * Každý příběh stojí na Papíru s okrajem obrazovky, jako v aplikaci. Celá obrazovka
 * (`layout: 'fullscreen'`) má okraj sama.
 */
const preview: Preview = {
  decorators: [
    (Story, { parameters }) => (
      <View style={[styles.canvas, parameters.layout === 'fullscreen' && styles.fullscreen]}>
        <Story />
      </View>
    ),
  ],
};

const styles = StyleSheet.create({
  canvas: { flex: 1, backgroundColor: colors.fill.paper, padding: spacing.screen },
  fullscreen: { padding: 0 },
});

export default preview;
