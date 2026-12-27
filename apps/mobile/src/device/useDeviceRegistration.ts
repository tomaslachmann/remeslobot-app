import { focusManager } from '@tanstack/react-query';
import { useEffect } from 'react';
import { useServices } from '@/services/ServicesContext';

/**
 * Po přihlášení (i po restartu) zaregistruje zařízení i s veřejným podpisovým klíčem (#276): klíč
 * vznikne v telefonu při první registraci a server ho potřebuje dřív, než řemeslník poprvé podepíše.
 * Když registrace s klíčem neprošla (slabý signál, telefon bez kódu), zkusí se znovu po návratu do
 * popředí (`focusManager`, jako `useMeRefresh`) a před každým podpisem; jinak v mobilu nic
 * nečeká (ADR 0043). S registrací jde push token telefonu (#304); nový se zaregistruje hned, jak ho telefon ohlásí
 * (povolená oznámení, výměna systémem). Odhlášení zařízení na serveru smaže i s tokenem.
 */
export function useDeviceRegistration(): void {
  const { signingKey, pushToken } = useServices();

  useEffect(() => {
    void signingKey.register();
    const stopToken = pushToken.onToken((token) => void signingKey.tokenIs(token));
    const stopFocus = focusManager.subscribe((focused) => {
      if (focused) void signingKey.refresh();
    });

    return () => {
      stopToken();
      stopFocus();
    };
  }, [pushToken, signingKey]);
}
