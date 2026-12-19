import { ToggleRow } from '@/ui/controls/toggleRow/ToggleRow';
import { CheckboxBox } from './CheckboxBox';

type Props = { label: string; checked: boolean; disabled?: boolean; onToggle: () => void };

/** Zaškrtávátko 26 se souhlasem přes celou šířku řádku (návrh „Zaškrtávátko · přepínač“). */
export function Checkbox({ label, checked, disabled = false, onToggle }: Props) {
  return <ToggleRow role="checkbox" label={label} checked={checked} disabled={disabled} onToggle={onToggle} leading={<CheckboxBox checked={checked} />} />;
}
