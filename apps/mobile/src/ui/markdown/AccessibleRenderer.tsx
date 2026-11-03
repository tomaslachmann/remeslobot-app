import type { ReactNode } from 'react';
import { Linking, Text, type TextStyle } from 'react-native';
import { Renderer } from 'react-native-marked';

/**
 * Vykreslení Markdownu pro čtečku: nadpis je nadpis a odkaz čtečka přečte jeho textem. Výchozí
 * vykreslení knihovny dává odkazu anglický popisek „Link“ místo textu a nadpisy nijak neoznačí.
 * Text jde označit jako ve zbytku dokumentu (výchozí `selectable` knihovny).
 */
export class AccessibleRenderer extends Renderer {
  heading(text: string | ReactNode[], styles?: TextStyle): ReactNode {
    return (
      <Text accessibilityRole="header" key={this.getKey()} selectable style={styles}>
        {text}
      </Text>
    );
  }

  link(children: string | ReactNode[], href: string, styles?: TextStyle): ReactNode {
    return (
      <Text accessibilityRole="link" key={this.getKey()} onPress={() => openLink(href)} selectable style={styles}>
        {children}
      </Text>
    );
  }
}

/** Odkaz otevře systém; když ho otevřít nejde (žádná aplikace pro adresu), ťuknutí nic neudělá. */
function openLink(href: string): void {
  Linking.openURL(href).catch(() => undefined);
}
