import { useRouter } from 'expo-router';
import { Button } from '../../ui/Button';
import type { OpenedDocument } from './recordDocumentView';

/** Informace o zpracování údajů (Informace o zpracování údajů v `CONTEXT.md`); jméno je z kontraktu. */
const PRIVACY_NOTICE: OpenedDocument['name'] = 'privacy_notice';

/**
 * Odkaz „Ochrana osobních údajů“, kterým si přihlášený uživatel otevře informaci o zpracování
 * údajů (#342; zakladatel: „V účtu/nastavení (Doporučeno)“, odkaz v přehledu účtu #315).
 */
export function PrivacyNoticeLink() {
  const router = useRouter();

  return (
    <Button
      label="Ochrana osobních údajů"
      variant="secondary"
      onPress={() => router.push({ pathname: '/(app)/document', params: { name: PRIVACY_NOTICE } })}
    />
  );
}
