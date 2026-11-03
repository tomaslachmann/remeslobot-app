import { useRouter } from 'expo-router';
import { Button } from '../../ui/Button';
import { useReadableDocuments } from './useReadableDocuments';

/**
 * Odkazy, kterými si přihlášený uživatel otevře dokumenty k přečtení, například informaci
 * o zpracování údajů (#342; zakladatel: „V účtu/nastavení (Doporučeno)“). Text odkazu i jméno
 * dokumentu dodá API (`GET /legal-documents`), stejně jako u registrace (#178); nový dokument
 * k přečtení se tu ukáže sám. Dokud se dokumenty načítají, odkaz tu není; když se načíst
 * nepovedou, je tu místo nich „Zkusit znovu“.
 */
export function ReadableDocumentLinks() {
  const router = useRouter();
  const { state, reload } = useReadableDocuments();

  if (state.status === 'failed') return <Button label="Zkusit znovu načíst dokumenty" variant="secondary" onPress={reload} />;
  if (state.texts === null) return null;

  return state.texts.documents.map((document) => (
    <Button
      key={document.name}
      label={document.title}
      variant="secondary"
      onPress={() => router.push({ pathname: '/(app)/document', params: { name: document.name } })}
    />
  ));
}
