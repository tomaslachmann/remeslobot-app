import { Redirect, useLocalSearchParams, useRouter } from 'expo-router';
import { useEffect } from 'react';
import { Loading } from '../../ui/Loading';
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
  const router = useRouter();
  const { name } = useLocalSearchParams<{ name: string }>();
  const { views } = useRegistrationFlow();
  const state = useLoadedTexts();
  const document = state.status === 'failed' ? undefined : state.texts?.documents.find((candidate) => candidate.name === name);

  const missing = document === undefined;
  const back = missing && router.canGoBack();

  useEffect(() => {
    if (document !== undefined) views.record(document);
  }, [document, views]);

  useEffect(() => {
    if (back) router.back();
  }, [back, router]);

  // Bez načtených textů se dokument otevírá znovu ze souhlasů: návratem, jsou-li pod ním
  // (druhá obrazovka souhlasů ve stacku nevznikne), jinak (obnovená trasa) přesměrováním.
  if (missing) return back ? <Loading /> : <Redirect href="/(auth)/consents" />;

  return (
    <Screen>
      <Markdown content={document.content} />
    </Screen>
  );
}
