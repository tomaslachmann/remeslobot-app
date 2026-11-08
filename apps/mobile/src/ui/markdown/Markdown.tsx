import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useMarkdown, type MarkedStyles } from 'react-native-marked';
import { colors, typography } from '@/ui/theme';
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
  text: { ...typography.body, color: colors.text.ink },
  h1: { ...typography.title, color: colors.text.ink },
  h2: { ...typography.heading, color: colors.text.ink },
  link: { color: colors.text.ink, textDecorationLine: 'underline' },
  tableCell: { borderColor: colors.line.divider },
});
