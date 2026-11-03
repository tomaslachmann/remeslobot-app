import { Redirect, useLocalSearchParams } from 'expo-router';
import { useEffect } from 'react';
import { Markdown } from '../../ui/markdown/Markdown';
import { Screen } from '../../ui/Screen';
import { useRegistrationFlow } from '../RegistrationFlow';
import { useLoadedTexts } from '../useRegistrationTexts';

/**
 * Dokument k přečtení otevřený z obrazovky souhlasů (#178), například informace o zpracování
 * údajů: celé znění v Markdownu ze stejné odpovědi `GET /legal-documents`, ze které jsou
 * souhlasy. Zobrazení si zapamatuje i se zněním a registrace ho pošle serveru.
 */
export function DocumentScreen() {
  const { name } = useLocalSearchParams<{ name: string }>();
  const { views } = useRegistrationFlow();
  const state = useLoadedTexts();
  const document = state.status === 'failed' ? undefined : state.texts?.documents.find((candidate) => candidate.name === name);

  useEffect(() => {
    if (document !== undefined) views.record(document);
  }, [document, views]);

  // Bez načtených textů (například po obnovení trasy) se dokument otevírá znovu ze souhlasů.
  if (document === undefined) return <Redirect href="/(auth)/consents" />;

  return (
    <Screen>
      <Markdown content={document.content} />
    </Screen>
  );
}
