import { useIsFocused } from 'expo-router';
import { useState, type ComponentProps } from 'react';
import { ActivityIndicator, Image, StyleSheet, Text, View } from 'react-native';
import { useOpenDocumentPdf } from '@/documents/pdf/useOpenDocumentPdf';
import { useServices } from '@/services/ServicesContext';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { Icon } from '@/ui/icon/Icon';
import { colors, minimumTouchTarget, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { fileRequest, receiptPhotoFile, receiptPhotoTexts as texts, receiptSource } from './receiptPhoto';

type Props = Pick<ComponentProps<typeof ListRow>, 'title' | 'subtitle' | 'trailing'> & { companyId: string; fileId: string };

/**
 * Řádek nákladu s fotkou účtenky (#1548): miniatura vlevo, ťuknutí na řádek otevře celou fotku v systémovém
 * náhledu (stejném jako PDF dokladů). Čtečka miniaturu přeskočí, o fotce i o nezdaru se dozví z řádku.
 */
export function ReceiptRow({ companyId, fileId, title, subtitle, trailing }: Props) {
  const { session } = useServices();
  const focused = useIsFocused();
  const { open, busy, notice } = useOpenDocumentPdf(companyId, fileId, fileRequest, receiptPhotoFile, focused);
  const [thumbnail, setThumbnail] = useState<'loading' | 'ready' | 'failed'>('loading');
  const [attempt, setAttempt] = useState(0);
  useAnnouncement(notice?.text);

  const press = () => {
    // Nenačtenou miniaturu zkusí ťuknutí znovu spolu s otevřením.
    if (thumbnail === 'failed') {
      setThumbnail('loading');
      setAttempt((previous) => previous + 1);
    }
    void open();
  };
  const words = [subtitle, thumbnail === 'failed' && notice === null ? texts.failed : undefined].filter((word) => word !== undefined);

  return (
    <View>
      <ListRow
        leading={
          <View style={styles.thumbnail}>
            {thumbnail === 'failed' ? (
              <Icon name="receipt" size={spacing.xl} tint={colors.text.gray} />
            ) : (
              <Image
                key={attempt}
                source={receiptSource(companyId, fileId, session.token())}
                style={styles.image}
                resizeMode="cover"
                resizeMethod="resize"
                onLoad={() => setThumbnail('ready')}
                onError={() => setThumbnail('failed')}
              />
            )}
            {thumbnail === 'loading' || busy ? <ActivityIndicator style={styles.spinner} color={colors.text.gray} /> : null}
          </View>
        }
        title={title}
        spoken={texts.spoken(title)}
        {...(words.length === 0 ? {} : { subtitle: words.join(', ') })}
        {...(trailing === undefined ? {} : { trailing })}
        hint={texts.openHint}
        disabled={busy}
        onPress={press}
      />
      {notice ? <Text style={styles.notice}>{notice.text}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  thumbnail: { width: minimumTouchTarget, height: minimumTouchTarget, borderRadius: radii.smallTile, overflow: 'hidden', alignItems: 'center', justifyContent: 'center', backgroundColor: colors.fill.surfaceSoft },
  image: { width: '100%', height: '100%' },
  spinner: { position: 'absolute' },
  notice: { ...typography.footnote, ...textColorStyle(colors.text.gray), paddingHorizontal: spacing.l, paddingBottom: spacing.m },
});
