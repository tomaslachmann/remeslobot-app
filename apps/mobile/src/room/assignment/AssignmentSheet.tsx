import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { TextField } from '@/ui/controls/field/TextField';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { DividedRows } from '@/ui/rows/dividedRows/DividedRows';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { assignmentTexts as texts } from './assignmentTexts';
import { assignableName } from './assignmentSource';
import { NEW_PERSON, type AssignmentState } from './useRoomAssignment';

type Props = { assignment: AssignmentState };

/**
 * Spodní list „Komu místnost patří“ (#477; návrh ho nemá, ze sdílených komponent): lidé firmy
 * řádky seznamu, ťuknutí přiřadí; pod nimi pole se jménem nového člověka a „Založit a přiřadit“.
 * Proč přiřazení neprošlo, říká proužek nahoře, ať ho čtečka i oko najdou hned.
 */
export function AssignmentSheet({ assignment }: Props) {
  const { open, busy, failure, name, canCreate, close, changeName, create } = assignment;

  return (
    <BottomSheet visible={open} title={texts.title} onClose={close}>
      <View style={styles.body}>
        {failure ? <InfoStrip kind="warning" message={failure} /> : null}
        <Text accessibilityRole="header" style={styles.section}>
          {texts.people}
        </Text>
        <People assignment={assignment} />
        <Text accessibilityRole="header" style={styles.section}>
          {texts.newPerson}
        </Text>
        <TextField label={texts.nameLabel} placeholder={texts.nameLabel} value={name} onChangeText={changeName} editable={busy === null} autoCapitalize="words" returnKeyType="done" onSubmitEditing={create} />
        <Button label={texts.create} icon="users" busy={busy === NEW_PERSON} disabled={!canCreate} onPress={create} />
      </View>
    </BottomSheet>
  );
}

/** Lidé firmy po stránkách: načítání, prázdno, chyba čtení se „Zkusit znovu“ a „Další lidé“. */
function People({ assignment }: Props) {
  const { people, hasMore, loadingPeople, peopleFailure, busy, choose, more, retryPeople } = assignment;

  return (
    <View style={styles.people}>
      {people === null ? null : people.length === 0 ? (
        <Text style={styles.note}>{texts.noPeople}</Text>
      ) : (
        <DividedRows look="widget">
          {people.map((person) => (
            // Během přiřazení jsou řádky neaktivní: ťuknutí na jiný nic tiše neudělá.
            <View key={person.id} accessibilityState={{ disabled: busy !== null }} pointerEvents={busy === null ? 'auto' : 'none'}>
              <ListRow
                title={assignableName(person)}
                {...(person.name !== null && person.identifier !== null ? { subtitle: person.identifier } : {})}
                {...(busy === person.id ? { trailing: { kind: 'value', text: texts.assigning } } : {})}
                hint={texts.assignHint}
                onPress={() => choose(person)}
              />
            </View>
          ))}
        </DividedRows>
      )}
      {loadingPeople ? <ActivityIndicator accessibilityLabel={texts.loadingPeople} color={colors.text.ink} /> : null}
      {peopleFailure ? (
        <>
          <InfoStrip kind="warning" message={peopleFailure} />
          <Button label={texts.retry} variant="secondary" size="S" onPress={retryPeople} />
        </>
      ) : hasMore && !loadingPeople ? (
        <Button label={texts.morePeople} variant="secondary" size="S" onPress={more} />
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  body: { gap: spacing.m },
  people: { gap: spacing.s, alignItems: 'stretch' },
  section: { ...typography.sectionTitle, ...textColorStyle(colors.text.ink) },
  note: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
});
