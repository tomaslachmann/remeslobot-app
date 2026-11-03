import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useMarkdown, type MarkedStyles } from 'react-native-marked';
import { colors } from '../theme';
import { AccessibleRenderer } from './AccessibleRenderer';

/**
 * Znění v Markdownu (právní dokumenty z API) uvnitř posuvné obrazovky. Tabulky se posouvají
 * vodorovně, odkazy otevře systém. Písmo roste se systémovým nastavením.
 */
export function Markdown({ content }: { content: string }) {
  const [renderer] = useState(() => new AccessibleRenderer());
  const elements = useMarkdown(content, { colorScheme: 'light', renderer, styles: markdownStyles });

  return <View>{elements}</View>;
}

const markdownStyles: MarkedStyles = StyleSheet.create({
  text: { color: colors.text },
  h1: { fontSize: 28, fontWeight: '800', color: colors.text },
  h2: { fontSize: 21, fontWeight: '700', color: colors.text },
  link: { color: colors.text, textDecorationLine: 'underline' },
  tableCell: { borderColor: colors.border },
});
