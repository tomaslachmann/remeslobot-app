import { withStorybook } from '@storybook/react-native/metro/withStorybook';
import { getDefaultConfig } from 'expo/metro-config';
import { storybookOptions } from './metro/storybook.ts';

// Storybook bez telemetrie: `withStorybook` jinak při startu Metra posílá údaje o použití.
process.env.STORYBOOK_DISABLE_TELEMETRY = 'true';

// Expo a Storybook typují konfiguraci Metra každý ze své kopie typů Metra (`@expo/metro`
// a `metro-config`) a ty si navzájem neodpovídají ani při přetypování; za běhu je to tentýž
// objekt, který Expo vytvoří a Storybook jen rozšíří.
type StorybookMetroConfig = Parameters<typeof withStorybook>[0];

export default withStorybook(getDefaultConfig(__dirname) as unknown as StorybookMetroConfig, storybookOptions(__dirname, process.env.NODE_ENV));
