import { useEffect } from 'react';
import { useServices } from '../services/ServicesContext';
import { currentPushToken, onPushTokenChange } from './pushToken';
import { registerDevice } from './registerDevice';

/**
 * Po přihlášení (i po restartu) zaregistruje zařízení s aktuálním push tokenem a hlídá jeho
 * výměnu. Selhání nevadí: zkusí se při dalším spuštění, v mobilu nic nečeká (ADR 0043).
 */
export function useDeviceRegistration(): void {
  const { api, device } = useServices();

  useEffect(() => {
    const register = (token: string | null) => registerDevice(api, device, token).catch(() => false);
    void currentPushToken().then(register);

    return onPushTokenChange(register);
  }, [api, device]);
}
