import { StyleSheet, Text } from 'react-native';
import { openExternal } from '@/links/external/openExternal';
import { ContactRefusedNotice } from '@/people/contactRefusal/ContactRefusedNotice';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, typography } from '@/ui/theme';
import { billingRows, contactRows, type ContactRow } from './personContactRows';
import { personContactTexts } from './personContactTexts';
import type { Person } from './usePerson';

const texts = personContactTexts;

/** Řádek kontaktu: ťuknutí zavolá nebo otevře poštu, u čísla je vedle tlačítko SMS; neověřený kontakt to říká slovem vpravo. */
function ContactListRow({ row }: { row: ContactRow }) {
  const { route, value, kind, hint, verified } = row;
  const alternative = route?.alternative;

  return (
    <ListRow
      title={value}
      {...(kind === undefined ? {} : { subtitle: kind })}
      {...(verified ? {} : { trailing: { kind: 'value', text: texts.unverified } as const })}
      {...(route === undefined ? {} : { onPress: () => void openExternal(route.href(value)) })}
      {...(hint === undefined ? {} : { hint })}
      {...(alternative === undefined ? {} : { action: { label: texts.sms, onPress: () => void openExternal(alternative.href(value)) } })}
    />
  );
}

/**
 * Kontakty člověka (#1565): ověřené, pak neověřené s označením; ťuknutí na telefon zavolá (SMS je tlačítko vedle),
 * na e-mail otevře poštu. Pod nimi řádek zákazu kontaktu (#1038). Člověk bez kontaktu a bez zákazu oddíl nemá.
 * Aplikace nic nezapisuje, opravy jdou větou.
 */
export function PersonContacts({ person }: { person: Person }) {
  const rows = contactRows(person);

  if (rows.length === 0 && !person.contact_refused) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.contacts}
      </Text>
      {rows.length === 0 ? null : (
        <RowGroup>
          {rows.map((row) => (
            <ContactListRow key={row.key} row={row} />
          ))}
        </RowGroup>
      )}
      <ContactRefusedNotice person={person} />
    </>
  );
}

/** Fakturační údaje člověka (#1565): název, IČO, DIČ a adresa, jen co má; bez nich oddíl chybí. */
export function PersonBilling({ billing }: { billing: Person['billing'] }) {
  const rows = billing === null ? [] : billingRows(billing);

  if (rows.length === 0) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.billing}
      </Text>
      <RowGroup>
        {rows.map(({ label, value }) => (
          <ListRow key={label} title={value} subtitle={label} />
        ))}
      </RowGroup>
    </>
  );
}

const styles = StyleSheet.create({
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
