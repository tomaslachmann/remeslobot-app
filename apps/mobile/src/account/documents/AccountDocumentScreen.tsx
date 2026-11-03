import { useLocalSearchParams } from 'expo-router';
import { useCallback, useEffect, useState, useSyncExternalStore } from 'react';
import { DocumentScreen } from '../../consents/documents/DocumentScreen';
import type { ReadableDocument } from '../../consents/RegistrationTexts';
import { RegistrationTextsLoader } from '../../consents/RegistrationTextsLoader';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/Button';
import { Loading } from '../../ui/Loading';
import { Screen } from '../../ui/Screen';
import { recordDocumentView } from './recordDocumentView';

/**
 * Dokument k přečtení, který si přihlášený uživatel otevřel z účtu (#342), například informace
 * o zpracování údajů. Aktuální znění načte z `GET /legal-documents` (stejně jako registrace)
 * a po zobrazení ho zapíše na serveru. Zápis čtení neblokuje: když se nepovede, dokument
 * zůstane na obrazovce a zapíše se při dalším otevření (nic se neodkládá, ADR 0043).
 */
export function AccountDocumentScreen() {
  const { api, registrationTexts } = useServices();
  const { name } = useLocalSearchParams<{ name: string }>();
  const [loader] = useState(() => new RegistrationTextsLoader(registrationTexts));
  const state = useSyncExternalStore(loader.subscribe, loader.state);
  const record = useCallback((shown: ReadableDocument) => void recordDocumentView(api, shown).catch(() => false), [api]);

  useEffect(() => {
    void loader.load();
  }, [loader]);

  if (state.status === 'failed') {
    return (
      <Screen
        title="Dokument teď nejde otevřít."
        error="Dokument se nepodařilo načíst. Zkus to znovu."
        actions={<Button label="Zkusit znovu" onPress={() => void loader.load()} />}
      />
    );
  }
  if (state.texts === null) return <Loading />;
  const document = state.texts.documents.find((candidate) => candidate.name === name);
  if (document === undefined) return <Screen title="Dokument teď nejde otevřít." error="Tenhle dokument už v aplikaci není." />;

  return <DocumentScreen document={document} onShown={record} />;
}
