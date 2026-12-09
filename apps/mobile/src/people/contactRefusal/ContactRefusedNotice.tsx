import { shortName, type PersonNames } from '@/people/names/personNames';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { contactRefusalTexts } from './contactRefusalTexts';

/** Člověk, jak ho API popisuje u místnosti i u návrhu; `contact_refused` chodí jen jako `true` (#1038). */
type RefusablePerson = PersonNames & { readonly contact_refused?: boolean };

/**
 * Řádek upozornění na zákaz kontaktu (#1038): zákazník nechce zprávy od Báry, od řemeslníka mu zpráva
 * odejde. Jediné místo, kde se upozornění kreslí: hlavička místnosti, „Píšu sám“ a karta se zprávou
 * zákazníkovi. Nic neblokuje a nic se neptá. Bez zákazu (klíč chybí) ani bez člověka (skryté číslo)
 * se neukáže. Neohlašuje se: je to trvalý stav, čtečka ho přečte na místě, v pořadí jako oko.
 */
export function ContactRefusedNotice({ person }: { readonly person: RefusablePerson | null | undefined }) {
  if (person?.contact_refused !== true) return null;

  return <InfoStrip kind="caution" message={contactRefusalTexts.notice(shortName(person))} />;
}
