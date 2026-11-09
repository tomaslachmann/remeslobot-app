import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { Button } from '@/ui/controls/button/Button';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { motion } from '@/ui/theme';
import { ThinkingStage } from './ThinkingStage';
import { ThinkingTrace } from './ThinkingTrace';
import { thoughtWords, type ThoughtWord } from './thoughtWords';

const FIRST = 'Mrknu do kalendáře, jestli má Novák něco zapsané.';
const SECOND = 'V deníku je má 29. 10., takže to sedí. Splatnost dám 14 dní jako vždycky.';
const LONG = `Chce fakturu pro Svobodu. Nabídku N-014 už přijal, takže z ní vezmu pokládku a vinyl.\n\n${SECOND}`;

const meta = {
  title: 'Rozhovor/Přemýšlení',
  component: ThinkingTrace,
  args: { label: 'Přemýšlela 6 s', showHint: 'Ukáže, nad čím přemýšlela.', thought: LONG, arriving: false },
} satisfies Meta<typeof ThinkingTrace>;

export default meta;

type Story = StoryObj<typeof meta>;

const label = 'Bára přemýšlí';

/** Dvě myšlenky za sebou, jak je přehraje rozhovor. */
function played(): readonly ThoughtWord[] {
  const start = Date.now() + motion.thinking.firstWordAfter;
  const first = thoughtWords(FIRST, start, 0, true);
  const last = first.at(-1);

  return [...first, ...thoughtWords(SECOND, (last?.at ?? start) + motion.thinking.word.afterSentence, (last?.line ?? 0) + 1, true)];
}

function Replay() {
  const [run, setRun] = useState(0);

  return (
    <StorySection title="Slovo po slovu" layout="column">
      <ThinkingStage key={run} label={label} thought={`${FIRST}\n\n${SECOND}`} words={played()} />
      <Button label="Přehrát znovu" variant="secondary" size="S" onPress={() => setRun(run + 1)} />
    </StorySection>
  );
}

/** Návrh 35a a 35d: koule, popisek a jeden řádek, nová myšlenka vyjede zespodu. */
export const Live: Story = {
  name: 'Přemýšlí',
  render: () => (
    <StoryPage>
      <Replay />
      <StorySection title="Jen koule, tah zatím nic nenapsal" layout="column">
        <ThinkingStage label={label} thought="" words={[]} />
      </StorySection>
    </StoryPage>
  ),
};

/** Návrh 35b a 35c: ťuknutím se celé přemýšlení ukáže. */
export const Trace: Story = {
  name: 'Sbalené a rozbalené',
  render: (args) => (
    <StoryPage>
      <StorySection title="Sbalené" layout="column">
        <ThinkingTrace {...args} />
      </StorySection>
      <StorySection title="Právě doběhlo (vyjede plynule)" layout="column">
        <ThinkingTrace {...args} arriving />
      </StorySection>
    </StoryPage>
  ),
};
