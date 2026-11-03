import { useEffect, useState } from 'react';
import type { ProviderMethod } from './ProviderMethod';
import { providerMethods } from './providerMethods';

/** Poskytovatelé, které tenhle telefon a konfigurace umí (Apple jen na iOS, Google s ID klientů). */
export function useAvailableProviders(): readonly ProviderMethod[] {
  const [available, setAvailable] = useState<readonly ProviderMethod[]>([]);

  useEffect(() => {
    let active = true;
    void Promise.all(providerMethods.map((method) => method.isAvailable().catch(() => false))).then((flags) => {
      if (active) setAvailable(providerMethods.filter((_, index) => flags[index]));
    });

    return () => {
      active = false;
    };
  }, []);

  return available;
}
