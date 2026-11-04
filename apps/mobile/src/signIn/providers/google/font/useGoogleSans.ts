import { useFonts } from 'expo-font';
import type { TextStyle } from 'react-native';
import { googleLabelFont, googleSansFamily } from './googleLabelFont';

const fontMap = { [googleSansFamily]: require('./GoogleSans-Medium.ttf') };

/**
 * Načte Google Sans za běhu (`useFonts` z `expo-font`, žádný nový nativní build) jednou pro
 * všechna tlačítka Google a vrátí písmo popisku.
 */
export function useGoogleSans(): TextStyle {
  const [loaded] = useFonts(fontMap);

  return googleLabelFont(loaded);
}
