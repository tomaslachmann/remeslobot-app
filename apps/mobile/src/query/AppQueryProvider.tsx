import { focusManager, onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { useEffect, useState, type ReactNode } from 'react';
import { AppState } from 'react-native';
import { networkConnectivity, type Connectivity } from '@/connectivity/networkConnectivity';
import { createQueryClient } from './createQueryClient';

type Props = { children: ReactNode; connectivity?: Connectivity };

/**
 * Načítání dat ze serveru pro celou aplikaci. Dotaz sám nic neopakuje, chybu ukáže obrazovka
 * a ťuknutím jde zkusit znovu (ADR 0043). React Native nemá událost „okno má fokus“, roli
 * návratu do aplikace proto hraje `AppState`: po návratu se zobrazená data obnoví. Stav připojení
 * předává `onlineManager`, který je globální: po odpojení se proto vrátí do výchozího „online“.
 * Cache je jen v paměti, na disk se neukládá.
 */
export function AppQueryProvider({ children, connectivity = networkConnectivity }: Props) {
  const [client] = useState(createQueryClient);

  useEffect(() => {
    const subscription = AppState.addEventListener('change', (status) => focusManager.setFocused(status === 'active'));

    return () => subscription.remove();
  }, []);

  useEffect(() => {
    onlineManager.setEventListener((setOnline) => connectivity.subscribe(setOnline));

    return () => {
      onlineManager.setEventListener(() => undefined);
      onlineManager.setOnline(true);
    };
  }, [connectivity]);

  return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}
