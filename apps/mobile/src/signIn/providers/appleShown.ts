import { Platform } from 'react-native';

/**
 * Jestli příběh ukáže tlačítko Apple. Sign in with Apple je jen na iOS a systémové tlačítko
 * jinde vrátí prázdno s varováním; aplikace ho skryje přes `isAvailable`, příběhy tímhle.
 */
export const appleShown = Platform.OS === 'ios';
