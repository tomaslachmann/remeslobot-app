import { useLocalSearchParams } from 'expo-router';
import { useCallback } from 'react';
import { requestKey } from '../../api/idempotency/RequestKey';
import { DocumentScreen } from '../../consents/documents/DocumentScreen';
import type { ReadableDocument } from '../../consents/RegistrationTexts';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/controls/button/Button';
import { Loading } from '../../ui/screen/Loading';
import { Screen } from '../../ui/screen/Screen';
import { recordDocumentView } from './recordDocumentView';
import { useReadableDocuments } from './useReadableDocuments';

/**
 * Dokument k přečtení, který si přihlášený uživatel otevřel z účtu (#342), například informace
 * o zpracování údajů. Aktuální znění načte z `GET /legal-documents` (stejně jako registrace)
 * a po zobrazení ho zapíše na serveru. Zápis čtení neblokuje: když se nepovede, dokument
 * zůstane na obrazovce a zapíše se při dalším otevření (nic se neodkládá, ADR 0043).
 */
export function AccountDocumentScreen() {
  const { api, newUuid } = useServices();
  const { name } = useLocalSearchParams<{ name: string }>();
  const { state, reload } = useReadableDocuments();
  // Každé otevření je nový zápis s novým klíčem; nic se neopakuje samo.
  const record = useCallback(
    (shown: ReadableDocument) => void recordDocumentView(api, shown, requestKey(newUuid)).catch(() => false),
    [api, newUuid],
  );

  if (state.status === 'failed') {
    return (
      <Screen
        title="Dokument teď nejde otevřít."
        error="Dokument se nepodařilo načíst. Zkus to znovu."
        actions={<Button label="Zkusit znovu" onPress={reload} />}
      />
    );
  }
  if (state.texts === null) return <Loading />;
  const document = state.texts.documents.find((candidate) => candidate.name === name);
  if (document === undefined) return <Screen title="Dokument teď nejde otevřít." error="Tenhle dokument už v aplikaci není." />;

  return <DocumentScreen document={document} onShown={record} />;
}
