import type { ReactNode } from 'react';
import { Linking, Text, type TextStyle } from 'react-native';
import { Renderer } from 'react-native-marked';

/**
 * Vykreslení Markdownu pro čtečku: nadpis je nadpis a odkaz čtečka přečte jeho textem. Výchozí
 * vykreslení knihovny dává odkazu anglický popisek „Link“ místo textu a nadpisy nijak neoznačí.
 */
export class AccessibleRenderer extends Renderer {
  heading(text: string | ReactNode[], styles?: TextStyle): ReactNode {
    return (
      <Text accessibilityRole="header" key={this.getKey()} style={styles}>
        {text}
      </Text>
    );
  }

  link(children: string | ReactNode[], href: string, styles?: TextStyle): ReactNode {
    return (
      <Text accessibilityRole="link" key={this.getKey()} onPress={() => void Linking.openURL(href)} style={styles}>
        {children}
      </Text>
    );
  }
}
