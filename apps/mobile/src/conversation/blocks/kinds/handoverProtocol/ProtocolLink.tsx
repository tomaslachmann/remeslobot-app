import { openProtocolLabel } from '@/handover/handoverTexts';
import { useProtocolRead } from '@/handover/useProtocolRead';
import { Button } from '@/ui/controls/button/Button';
import type { ProtocolAccess } from '@/conversation/blocks/blockModule';

/**
 * Odkaz pod kartou protokolu (#280). Blok je uložený záznam a stav protokolu nezná, proto ho čte odsud:
 * po podpisu se popisek změní sám. Protokol, který už není (404), odkaz nemá.
 */
export function ProtocolLink({ protocolId, protocols }: { readonly protocolId: string; readonly protocols: ProtocolAccess }) {
  const { data, retryable } = useProtocolRead(protocols.companyId, protocolId);

  if (retryable === false) return null;

  return <Button variant="link" label={openProtocolLabel(data === null ? null : data.signed_at !== null)} onPress={() => protocols.open(protocolId)} />;
}
