import { focusManager } from '@tanstack/react-query';
import { useEffect } from 'react';
import { useServices } from '@/services/ServicesContext';

/**
 * Po přihlášení (i po restartu) zaregistruje zařízení i s veřejným podpisovým klíčem (#276): klíč
 * vznikne v telefonu při první registraci a server ho potřebuje dřív, než řemeslník poprvé podepíše.
 * Když registrace s klíčem neprošla (slabý signál, telefon bez kódu), zkusí se znovu po návratu do
 * popředí (`focusManager`, jako `useMissingGenderRefresh`) a před každým podpisem; jinak v mobilu nic
 * nečeká (ADR 0043).
 */
export function useDeviceRegistration(): void {
  const { signingKey } = useServices();

  useEffect(() => {
    void signingKey.register();

    return focusManager.subscribe((focused) => {
      if (focused) void signingKey.ensure();
    });
  }, [signingKey]);
}
