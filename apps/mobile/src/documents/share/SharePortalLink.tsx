import { SharePortalLinkAction } from './SharePortalLinkAction';
import { useSharePortalLink } from './useSharePortalLink';

/**
 * Sdílení odkazu do portálu u vystaveného dokladu, odeslané nabídky nebo podepsaného protokolu (#2038). Patří
 * na místo, které zná firmu a ID záznamu (Šuplík Doklady #292), vedle {@link OpenDocumentPdf}.
 */
export function SharePortalLink({ companyId, recordId }: { companyId: string; recordId: string }) {
  const { share, busy, disabled, failure } = useSharePortalLink(companyId, recordId);

  return <SharePortalLinkAction onShare={share} busy={busy} disabled={disabled} failure={failure} />;
}
