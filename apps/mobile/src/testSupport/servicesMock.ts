import type { ReactNode } from 'react';
import type { Services } from '../services/createServices';

let provided: Services | null = null;

/** Zapomene podstrčené služby; volá ho `resetNativeSystem` před každým testem. */
export function resetProvidedServices() {
  provided = null;
}

/** Služby, které obrazovka v testu dostane z `useServices` (typicky `fakeServices(…).services`). */
export function provideServices(services: Services) {
  provided = services;
}

/**
 * `services/ServicesContext` pro `vi.mock`: `ServicesProvider` služby jinak vždy staví sám
 * (`createServices` s nativními moduly), test je proto podstrčí přes `provideServices`.
 */
export const servicesContextMock = {
  ServicesProvider: ({ children }: { children: ReactNode }) => children,
  useServices: (): Services => {
    if (provided === null) throw new Error('Test obrazovky nezavolal provideServices.');

    return provided;
  },
};
