import { StyleSheet, View } from 'react-native';
import { openPhoneSettings } from '@/access/phoneAccess';
import type { PhotoOrigin } from '@/photos/PhonePhotos';
import { Button } from '@/ui/controls/button/Button';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip, type StripAction } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { photoTexts } from './photoTexts';
import type { PhotoProblem } from './usePhotoAttachment';

const texts = photoTexts.sheet;

/** Co list řekne, když se fotka nepřidala; zamítnutý fotoaparát jde povolit jen v nastavení telefonu. */
const problems: Readonly<Record<PhotoProblem, { readonly message: string; readonly action?: StripAction }>> = {
  denied: { message: texts.denied, action: { label: texts.settings, onPress: openPhoneSettings } },
  failed: { message: texts.failed },
};

type Props = {
  readonly visible: boolean;
  readonly problem: PhotoProblem | null;
  readonly onChoose: (origin: PhotoOrigin) => void;
  readonly onClose: () => void;
};

/** List po ťuknutí na foťák v liště: vyfotit, nebo vybrat z galerie. */
export function PhotoSheet({ visible, problem, onChoose, onClose }: Props) {
  return (
    <BottomSheet visible={visible} title={texts.title} onClose={onClose}>
      <View style={styles.content}>
        {problem ? <InfoStrip kind="warning" {...problems[problem]} /> : null}
        <Button variant="primary" size="L" label={texts.camera} onPress={() => onChoose('camera')} />
        <Button variant="secondary" size="L" label={texts.library} onPress={() => onChoose('library')} />
      </View>
    </BottomSheet>
  );
}

const styles = StyleSheet.create({ content: { gap: spacing.m } });
