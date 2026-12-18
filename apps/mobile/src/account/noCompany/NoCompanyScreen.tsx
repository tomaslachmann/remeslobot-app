import type { ReactNode } from 'react';
import { Screen } from '@/ui/screen/Screen';
import { accountTexts as texts } from '../accountTexts';
import { SignOutAction } from '../signOut/SignOutAction';

/**
 * Přihlášený uživatel, který nepatří k žádné firmě (#315, převzato z #572): srozumitelný text
 * a odhlášení, nic jiného. Bez firmy nemá rozhovor ani šuplík s kým mluvit. `signOut` dosadí
 * Storybook, ať ukázka nikoho neodhlásí.
 */
export function NoCompanyScreen({ signOut = <SignOutAction variant="primary" /> }: { signOut?: ReactNode }) {
  return <Screen title={texts.noCompanyTitle} subtitle={texts.noCompanyLead} actions={signOut} />;
}
