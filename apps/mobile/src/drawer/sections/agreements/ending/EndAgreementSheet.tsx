import { useQueryClient } from '@tanstack/react-query';
import { StyleSheet, Text, View } from 'react-native';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { Button } from '@/ui/controls/button/Button';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { useDrawerKey, useDrawerRead } from '../../../source/useDrawerRead';
import { ReadStatus } from '../../../status/DrawerStatus';
import { agreementsTexts } from '../agreementsTexts';

const texts = agreementsTexts.ending;

type Props = {
  readonly companyId: string;
  /** Verze dohody, kterou řemeslník odškrtl (`rule_version_id`). */
  readonly versionId: string;
  readonly onClose: () => void;
};

/**
 * Vypnutí dohody ze Šuplíku (#2538): Bára se zeptá stejnou větou jako na kartě zrušení v rozhovoru (dává ji server) a teprve
 * „Zrušit dohodu“ ji ukončí. Bez otázky potvrdit nejde. Po úspěchu i po odmítnutí se šuplík načte znovu; bez signálu se
 * nic neuloží a opakování nese stejný klíč (ADR 0043).
 */
export function EndAgreementSheet({ companyId, versionId, onClose }: Props) {
  const { api } = useServices();
  const client = useQueryClient();
  const drawerKey = useDrawerKey(companyId, []);
  const path = { company: companyId, version: versionId };
  const { data, loading, failure, retry } = useDrawerRead(companyId, ['agreements', versionId, 'ending'], () => answer(api.GET('/companies/{company}/drawer/agreements/{version}/ending', { params: { path } })));
  const refresh = () => client.invalidateQueries({ queryKey: drawerKey });
  const { mutate, isPending, error } = useIdempotentMutation(async (key, _: null) => {
    try {
      // Úspěch nemá tělo (204), `answer` ale čeká data.
      return await answer(api.POST('/companies/{company}/drawer/agreements/{version}/end', { params: { path, header: key.headers() } }).then(({ response, error: refused }) => (response.ok ? { data: true, response } : { error: refused, response })));
    } catch (rejected) {
      if (!isTemporaryFailure(rejected)) void refresh();
      throw rejected;
    }
  });
  const close = () => {
    if (!isPending) onClose();
  };
  const end = () =>
    mutate(null, {
      onSuccess: () => {
        onClose();
        void refresh();
      },
    });

  return (
    <BottomSheet visible title={texts.confirm} onClose={close}>
      <View style={styles.body}>
        <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} loadingLabel={agreementsTexts.loading} />
        {data === null ? null : <Text style={styles.question}>{data.question}</Text>}
        {isRejection(error) ? <InfoStrip kind="warning" message={error.message} /> : null}
        <View style={styles.actions}>
          <Button label={texts.confirm} busy={isPending} disabled={data === null} onPress={end} />
          <Button label={texts.keep} variant="secondary" disabled={isPending} onPress={close} />
        </View>
      </View>
    </BottomSheet>
  );
}

const styles = StyleSheet.create({
  body: { gap: spacing.m },
  question: { ...typography.callout, color: colors.text.ink },
  actions: { gap: spacing.s },
});
