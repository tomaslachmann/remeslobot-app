import { Text, type TextStyle } from 'react-native';
import { typography } from '@/ui/theme';
import type { Emphasis, TextRun } from './sentenceMarkup';

/** Věta Báry je sama tučná (`typography.sentence`), zvýraznění proto o stupeň víc: extra tučně. */
const looks: Readonly<Record<Emphasis, TextStyle | undefined>> = {
  plain: undefined,
  strong: { fontWeight: typography.display.fontWeight },
};

/** Kousky textu podle váhy; patří dovnitř `Text`, který určí písmo a barvu. */
export function Runs({ runs }: { runs: readonly TextRun[] }) {
  return runs.map((run, index) => (
    <Text key={index} style={looks[run.emphasis]}>
      {run.text}
    </Text>
  ));
}
