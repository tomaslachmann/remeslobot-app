import { useEffect, useState } from 'react';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useServices } from '@/services/ServicesContext';
import { issuePortalLink } from './issuePortalLink';
import { sharePortalLinkTexts } from './sharePortalLinkTexts';

export type SharePortalLink = {
  /** Vydá odkaz a otevře systémové sdílení. */
  readonly share: () => void;
  /** Vydávání běží, nebo aplikace není online: tlačítko nejde ťuknout. */
  readonly disabled: boolean;
  readonly busy: boolean;
  /** Věta serveru, proč odkaz nevznikl, nebo věta, že telefon sdílení neotevřel; jinak `null`. */
  readonly failure: string | null;
};

/**
 * Vydá odkaz do portálu k dokladu `recordId` firmy `companyId` a otevře systémové sdílení (#2038). Odmítnutí
 * serveru (zakázka skončila, odkaz nejde vydat) řekne jeho větou. Opakované ťuknutí po výpadku sítě nese stejný
 * idempotenční klíč, ťuknutí po odpovědi je nová akce s novým klíčem a u zakázky vydá nový odkaz (ADR 0043,
 * #2047); nic nečeká ve frontě. Odkaz se neukládá ani nezobrazuje, jen se předá systému.
 */
export function useSharePortalLink(companyId: string, recordId: string): SharePortalLink {
  const { api, linkSharer } = useServices();
  const online = useOnline();
  const [offerFailed, setOfferFailed] = useState(false);
  const { mutate, isPending, error, reset, resetKey } = useIdempotentMutation((key) => issuePortalLink(api, companyId, recordId, key));

  // Jiný doklad je nová akce: klíč a chyba po výpadku sítě patří k tomu předchozímu (jinak by týž klíč nesl jiné tělo).
  useEffect(() => {
    resetKey();
    reset();
    setOfferFailed(false);
    // `resetKey` a `reset` se mění s každým renderem, vstupem je jen záznam.
  }, [companyId, recordId]);

  const share = () => {
    setOfferFailed(false);
    mutate(undefined, {
      onSuccess: async (url) => {
        // Chyba nativního sdílení má `code` i `message` jako odmítnutí serveru; ukáže se jen čitelná věta.
        await linkSharer.share(url).catch(() => setOfferFailed(true));
      },
    });
  };

  return {
    share,
    disabled: isPending || !online,
    busy: isPending,
    failure: isRejection(error) ? error.message : offerFailed ? sharePortalLinkTexts.shareFailed : null,
  };
}
