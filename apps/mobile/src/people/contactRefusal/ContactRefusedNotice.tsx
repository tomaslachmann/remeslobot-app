import { View, type StyleProp, type ViewStyle } from 'react-native';
import { shortName, type PersonNames } from '@/people/names/personNames';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { contactRefusalTexts } from './contactRefusalTexts';

/** Člověk, jak ho API popisuje u místnosti i u návrhu; `contact_refused` chodí jen jako `true` (#1038). */
type RefusablePerson = PersonNames & { readonly contact_refused?: boolean };

type Props = {
  readonly person: RefusablePerson | null | undefined;
  /** Zpráva od řemeslníka odejde (výchozí): celá věta. Jinak jen stav, protože psát nejde. */
  readonly sendable?: boolean;
  /** Obal kolem proužku (odsazení); bez zákazu se nekreslí ani ten. */
  readonly style?: StyleProp<ViewStyle>;
};

/**
 * Řádek upozornění na zákaz kontaktu (#1038): zákazník nechce zprávy od parťáka (jméno z API, #457), od řemeslníka mu zpráva
 * odejde. Jediné místo, kde se upozornění kreslí a kde se rozhoduje, jestli ho ukázat: jeden proužek pod
 * hlavičkou místnosti a karta se zprávou, kterou řemeslník po schválení pošle svým jménem. Nic neblokuje
 * a nic se neptá. Bez zákazu (klíč chybí) ani bez člověka (skryté číslo) vrátí `null`. Neohlašuje se: je
 * to trvalý stav, čtečka ho přečte na místě, v pořadí jako oko.
 */
export function ContactRefusedNotice({ person, sendable = true, style }: Props) {
  const assistant = useAssistant();
  if (person?.contact_refused !== true) return null;
  const name = shortName(person);

  return (
    <View style={style}>
      <InfoStrip kind="caution" message={sendable ? contactRefusalTexts.notice(name, assistant) : contactRefusalTexts.refused(name, assistant)} />
    </View>
  );
}
