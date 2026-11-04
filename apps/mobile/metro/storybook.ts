/** Volby `withStorybook` z `@storybook/react-native`, které aplikace používá. */
export type StorybookMetroOptions = { enabled: boolean; configPath: string; liteMode: boolean };

/**
 * Storybook jen ve vývojovém buildu (rozhodnutí zakladatele „Storybook pro React Native“).
 * Expo CLI nastaví `NODE_ENV` dřív, než načte konfiguraci Metra: `expo start` a vývojové
 * sestavení `development`, `expo export` a vydání z Xcode (`export:embed --dev false`)
 * `production`. Storybook je jen v `development`; v čemkoli jiném ho `withStorybook` z balíčku
 * vyřadí (importy `@storybook/*` jsou prázdné moduly, `.rnstorybook/index` je stub).
 * Lehké UI (`liteMode`) nepotřebuje Reanimated ani jiné nativní moduly navíc.
 */
export function storybookOptions(projectRoot: string, nodeEnv: string | undefined): StorybookMetroOptions {
  return { enabled: nodeEnv === 'development', configPath: `${projectRoot}/.rnstorybook`, liteMode: true };
}
