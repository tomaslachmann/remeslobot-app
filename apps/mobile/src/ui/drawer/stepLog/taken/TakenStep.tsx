import { Button } from '@/ui/controls/button/Button';
import type { IconName } from '@/ui/icon/icons';
import { colors } from '@/ui/theme';
import { StepLogFrame } from '@/ui/drawer/stepLog/frame/StepLogFrame';

export type TakenStepProps = {
  /** Čas kroku („15:07“). */
  time: string;
  /** Ikona druhu kroku vpravo (e-mail, hovor, doklad). */
  icon: IconName;
  /** Co Bára udělala („Odeslala nabídku Horákové“). */
  step: string;
  /** Odkud krok je („schválil jsi ty“). */
  origin: string;
  /** Odkaz zpět do rozhovoru, kde se krok stal. */
  onOpen: () => void;
  /**
   * Vrátit krok. Jen u toho, co ještě nedošlo k zákazníkovi; o tom rozhoduje volající, řádek
   * jen ukáže „Vrátit“, když tu funkci dostane.
   */
  onUndo?: () => void;
};

/**
 * Krok, který Bára udělala. „Vrátit“ je samostatné tlačítko vedle odkazu, aby se k němu
 * čtečka dostala; čtečka k němu přečte i krok, kterého se týká („Vrátit: Zápis nákladu · …“).
 */
export function TakenStep({ time, icon, step, origin, onOpen, onUndo }: TakenStepProps) {
  const undo = onUndo ? <Button label="Vrátit" accessibilityLabel={`Vrátit: ${step}`} variant="link" size="S" onPress={onUndo} /> : null;

  return <StepLogFrame time={time} step={step} origin={origin} icon={icon} tint={colors.text.ink} onOpen={onOpen} after={undo} />;
}
