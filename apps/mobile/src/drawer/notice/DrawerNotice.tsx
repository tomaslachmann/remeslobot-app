import { createContext, useContext, useEffect, type ReactNode } from 'react';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';

type SetNotice = (message: string | null) => void;

const NoticeContext = createContext<SetNotice>(() => undefined);

/** Dává obsahu přihrádky místo pro větu, která musí být vidět vždy; kostra ji drží nad lištou dole, mimo posuvný obsah. */
export const DrawerNoticeProvider = NoticeContext.Provider;

/**
 * Věta o tom, co se po akci nepovedlo (třeba odmítnutí od serveru), přilepená nad lištou dole jako chyba hledání,
 * takže ji řemeslník uvidí i s odscrollovaným seznamem. Zmizí, když obsah pošle `null` nebo zmizí sám. Čtečka ji
 * ohlásí, jakmile se objeví (`InfoStrip`). Mimo kostru přihrádky nic neukáže.
 */
export function useDrawerNotice(message: string | null): void {
  const setNotice = useContext(NoticeContext);

  useEffect(() => {
    setNotice(message);

    return () => setNotice(null);
  }, [message, setNotice]);
}

/** Pruh s větou z `useDrawerNotice` nad lištou dole; bez věty nic. */
export function DrawerNoticeStrip({ message }: { message: string | null }): ReactNode {
  return message === null ? null : <InfoStrip kind="warning" message={message} />;
}
