import { Redirect, useCanGoBack, useLocalSearchParams, useRouter } from 'expo-router';
import { useCallback, useEffect } from 'react';
import { Loading } from '@/ui/screen/Loading';
import { useRegistrationFlow } from '@/consents/RegistrationFlow';
import type { ReadableDocument } from '@/consents/RegistrationTexts';
import { useLoadedTexts } from '@/consents/useRegistrationTexts';
import { DocumentScreen } from './DocumentScreen';

/**
 * Dokument k přečtení otevřený z obrazovky souhlasů (#178): ze stejné odpovědi
 * `GET /legal-documents`, ze které jsou souhlasy. Zobrazení si zapamatuje i se zněním
 * a registrace ho pošle serveru.
 */
export function RegistrationDocumentScreen() {
  const router = useRouter();
  const canGoBack = useCanGoBack();
  const { name } = useLocalSearchParams<{ name: string }>();
  const { views } = useRegistrationFlow();
  const state = useLoadedTexts();
  const document = state.status === 'failed' ? undefined : state.texts?.documents.find((candidate) => candidate.name === name);
  const record = useCallback((shown: ReadableDocument) => views.record(shown), [views]);

  const missing = document === undefined;
  const back = missing && canGoBack;

  useEffect(() => {
    if (back) router.back();
  }, [back, router]);

  // Bez načtených textů se dokument otevírá znovu ze souhlasů: návratem, jsou-li pod ním
  // (druhá obrazovka souhlasů ve stacku nevznikne), jinak (obnovená trasa) přesměrováním.
  if (missing) return back ? <Loading /> : <Redirect href="/(auth)/consents" />;

  return <DocumentScreen document={document} onShown={record} />;
}
