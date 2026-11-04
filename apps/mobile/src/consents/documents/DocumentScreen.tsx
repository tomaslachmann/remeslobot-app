import { useEffect } from 'react';
import { Markdown } from '../../ui/markdown/Markdown';
import { Screen } from '../../ui/screen/Screen';
import type { ReadableDocument } from '../RegistrationTexts';

type Props = {
  document: ReadableDocument;
  /** Dokument je na obrazovce; volající zapamatuje (registrace) nebo zapíše (účet) ukázané znění. */
  onShown: (document: ReadableDocument) => void;
};

/**
 * Dokument k přečtení (#178, #342), například informace o zpracování údajů: celé znění
 * v Markdownu z `GET /legal-documents`. Stejná obrazovka pro registraci i přihlášeného
 * uživatele; co se zobrazením stane, určí volající.
 */
export function DocumentScreen({ document, onShown }: Props) {
  useEffect(() => {
    onShown(document);
  }, [document, onShown]);

  return (
    <Screen>
      <Markdown content={document.content} />
    </Screen>
  );
}
