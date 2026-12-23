import { openProtocolLabel } from '@/handover/handoverTexts';
import { useProtocolRead } from '@/handover/useProtocolRead';
import { Button } from '@/ui/controls/button/Button';

/**
 * Odkaz pod kartou protokolu (#280). Blok je uložený záznam a stav protokolu nezná, proto ho čte odsud:
 * po podpisu se popisek změní sám. Protokol, který už není (404), odkaz nemá. Skládá ho obrazovka rozhovoru,
 * ať registr bloků nezávisí na službách aplikace.
 */
export function ProtocolLink({ companyId, protocolId, onOpen }: { readonly companyId: string; readonly protocolId: string; readonly onOpen: () => void }) {
  const { data, retryable } = useProtocolRead(companyId, protocolId);

  if (retryable === false) return null;

  return <Button variant="link" label={openProtocolLabel(data === null ? null : data.signed_at !== null)} onPress={onOpen} />;
}
