import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useEffect, useState, type ReactNode } from 'react';
import { AppState } from 'react-native';

/**
 * Načítání dat ze serveru pro celou aplikaci. Dotaz sám nic neopakuje, chybu ukáže obrazovka
 * a ťuknutím jde zkusit znovu (ADR 0043). React Native nemá událost „okno má fokus“, roli
 * návratu do aplikace proto hraje `AppState`: po návratu se zobrazená data obnoví.
 */
export function AppQueryProvider({ children }: { children: ReactNode }) {
  const [client] = useState(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }));

  useEffect(() => {
    const subscription = AppState.addEventListener('change', (status) => focusManager.setFocused(status === 'active'));

    return () => subscription.remove();
  }, []);

  return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}
