import { vi } from 'vitest';
import { renderNative, rerenderNative } from './renderNative';
import { AskBar } from '../ui/bar/AskBar';

type BarProps = Parameters<typeof AskBar>[0];

/** Callbacky lišty jako špehové a výchozí vstup: rozhovor v klidu bez textu. */
export function barProps(overrides: Partial<BarProps> = {}): BarProps {
  return {
    kind: 'conversation',
    text: '',
    onChangeText: vi.fn(),
    onSend: vi.fn(),
    onMicrophonePress: vi.fn(),
    onCancelRecording: vi.fn(),
    onLockRecording: vi.fn(),
    ...overrides,
  };
}

export const renderBar = (props: BarProps) => renderNative(<AskBar {...props} />);

export const rerenderBar = (props: BarProps) => rerenderNative(<AskBar {...props} />);
