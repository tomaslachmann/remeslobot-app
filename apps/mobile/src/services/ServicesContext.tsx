import { createContext, useContext, useState, type ReactNode } from 'react';
import { createServices, type Services } from './createServices';

const ServicesContext = createContext<Services | null>(null);

export function ServicesProvider({ children }: { children: ReactNode }) {
  const [services] = useState(createServices);

  return <ServicesContext.Provider value={services}>{children}</ServicesContext.Provider>;
}

export function useServices(): Services {
  const services = useContext(ServicesContext);
  if (services === null) throw new Error('useServices mimo ServicesProvider.');

  return services;
}
