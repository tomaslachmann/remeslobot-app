import { createContext } from 'react';

/**
 * Přehrávač ukázek hlasu (#1650): port, za kterým je zvuk zařízení. Přehrává vždy jen jednu ukázku;
 * `onFinished` zavolá, až doběhne (nebo selže), ať tlačítko zase nabídne „Ukázka“.
 * TODO(#1650): skutečný přehrávač (balíček `expo-audio` není v projektu, přidání schvaluje zakladatel);
 * dokud nikdo přehrávač nepodá, tlačítko ukázky se neukáže a výběr jde i bez něj.
 */
export type SamplePlayer = {
  readonly play: (url: string, onFinished: () => void) => void;
  readonly stop: () => void;
};

export const SamplePlayerContext = createContext<SamplePlayer | null>(null);
