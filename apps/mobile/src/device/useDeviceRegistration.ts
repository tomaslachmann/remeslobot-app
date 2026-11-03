import { useEffect } from 'react';
import { useServices } from '../services/ServicesContext';
import { registerDevice } from './registerDevice';

/**
 * Po přihlášení (i po restartu) zaregistruje zařízení. Selhání nevadí: zkusí se při dalším
 * spuštění, v mobilu nic nečeká (ADR 0043).
 */
export function useDeviceRegistration(): void {
  const { api, device } = useServices();

  useEffect(() => {
    // TODO(#75): push token (a na Androidu kanál oznámení, který spouští systémový dotaz) až po
    // vysvětlení v seznámení; do té doby zařízení bez tokenu (rozhodnutí zakladatele k #32).
    void registerDevice(api, device, null).catch(() => false);
  }, [api, device]);
}
