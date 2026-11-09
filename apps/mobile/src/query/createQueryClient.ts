import { QueryClient } from '@tanstack/react-query';

/**
 * `offlineFirst`: dotaz se bez signálu nepozastaví. Výchozí režim by první načtení nechal viset
 * na „načítám“ místo chyby s tlačítkem Zkusit znovu. Selhání nechá poslední data v cache a po
 * připojení se dotaz načte znovu sám.
 *
 * `always`: zápis se bez signálu nikdy nezařadí do čekání. Výchozí režim by ho pozastavil a po
 * připojení sám odeslal, což je offline fronta, kterou ADR 0043 zakazuje.
 */
export const createQueryClient = () =>
  new QueryClient({
    defaultOptions: {
      queries: { retry: false, networkMode: 'offlineFirst' },
      mutations: { networkMode: 'always' },
    },
  });
