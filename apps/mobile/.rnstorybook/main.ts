import type { StorybookConfig } from '@storybook/react-native';

/** Příběhy leží vedle komponent (`src/ui/<doména>/*.stories.tsx`). */
const main: StorybookConfig = {
  stories: ['../src/**/*.stories.?(ts|tsx)'],
  deviceAddons: [],
};

export default main;
