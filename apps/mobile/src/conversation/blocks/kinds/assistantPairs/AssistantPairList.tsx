import { useContext, useEffect, useState } from 'react';
import { DividedRows } from '@/ui/rows/dividedRows/DividedRows';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import type { BlockSlots } from '@/conversation/blocks/blockModule';
import { SamplePlayerContext } from './samplePlayer';

type Pair = BlockSlots<'assistant_pairs'>['pairs'][number];

type Props = { readonly pairs: readonly Pair[]; readonly sendText: (text: string) => void };

/**
 * Čtyři dvojice jméno a hlas (#1650). Ťuknutí na řádek pošle volbu a blok se zavře (řádky jsou neaktivní,
 * ukázka se zastaví); tlačítko ukázky je u dvojice, která ji má, a jen když je přehrávač. Druhé ťuknutí na
 * ukázku ji zastaví, ukázka jiné dvojice přebije běžící. Bez ukázky nebo bez přehrávače se vybírá dál.
 */
export function AssistantPairList({ pairs, sendText }: Props) {
  const player = useContext(SamplePlayerContext);
  const [playing, setPlaying] = useState<string | null>(null);
  const [chosen, setChosen] = useState(false);
  useEffect(() => () => player?.stop(), [player]);

  const play = (pair: Pair, url: string) => {
    player?.stop();
    if (playing === pair.key) return setPlaying(null);
    setPlaying(pair.key);
    try {
      player?.play(url, () => setPlaying((now) => (now === pair.key ? null : now)));
    } catch {
      setPlaying(null);
    }
  };
  const choose = (pair: Pair) => {
    player?.stop();
    setPlaying(null);
    setChosen(true);
    sendText(blockTexts.assistantPairs.choose(pair.name, pair.voice));
  };

  return (
    <DividedRows look="widget">
      {pairs.map((pair) => {
        const url = player ? pair.sample_url : null;
        const isPlaying = playing === pair.key;

        return (
          <ListRow
            key={pair.key}
            title={pair.name}
            subtitle={`${pair.voice} · ${pair.description}`}
            disabled={chosen}
            hint={blockTexts.assistantPairs.chooseHint}
            onPress={() => choose(pair)}
            action={
              url && !chosen
                ? {
                    label: isPlaying ? blockTexts.assistantPairs.stop : blockTexts.assistantPairs.play,
                    accessibilityLabel: (isPlaying ? blockTexts.assistantPairs.stopLabel : blockTexts.assistantPairs.playLabel)(pair.name),
                    onPress: () => play(pair, url),
                  }
                : undefined
            }
          />
        );
      })}
    </DividedRows>
  );
}
