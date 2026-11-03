import { createContext, useContext, useState, type ReactNode } from 'react';
import { useServices } from '../services/ServicesContext';
import { DocumentViews } from './documents/DocumentViews';
import { RegistrationTextsLoader } from './RegistrationTextsLoader';

/**
 * Stav registrace sdílený obrazovkou souhlasů a obrazovkou dokumentu, kterou souhlasy otevřou:
 * načtené texty (dokument se ukáže z téže odpovědi, ze které jsou souhlasy) a otevřené dokumenty.
 */
type RegistrationFlow = { texts: RegistrationTextsLoader; views: DocumentViews };

const RegistrationFlowContext = createContext<RegistrationFlow | null>(null);

/** Drží stav registrace, dokud je uživatel v nepřihlášené části aplikace. */
export function RegistrationFlowProvider({ children }: { children: ReactNode }) {
  const { registrationTexts } = useServices();
  const [flow] = useState<RegistrationFlow>(() => ({ texts: new RegistrationTextsLoader(registrationTexts), views: new DocumentViews() }));

  return <RegistrationFlowContext.Provider value={flow}>{children}</RegistrationFlowContext.Provider>;
}

export function useRegistrationFlow(): RegistrationFlow {
  const flow = useContext(RegistrationFlowContext);
  if (flow === null) throw new Error('useRegistrationFlow mimo RegistrationFlowProvider.');

  return flow;
}
