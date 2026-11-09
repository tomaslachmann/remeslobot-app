import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { untilOnline } from './onlineSignal';

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
  vi.useRealTimers();
  onlineManager.setOnline(true);
});

it('online hned řekne ano a nic po sobě nenechá', async () => {
  await expect(untilOnline(1_000)).resolves.toBe(true);
  expect(vi.getTimerCount()).toBe(0);
});

it('bez signálu počká na připojení', async () => {
  onlineManager.setOnline(false);
  const settled = vi.fn();
  void untilOnline(1_000).then(settled);

  await vi.advanceTimersByTimeAsync(999);
  expect(settled).not.toHaveBeenCalled();

  onlineManager.setOnline(true);
  await vi.advanceTimersByTimeAsync(0);

  expect(settled).toHaveBeenCalledWith(true);
  expect(vi.getTimerCount()).toBe(0);
});

it('signál, který nepřijde včas, řekne ne a odběr zruší', async () => {
  onlineManager.setOnline(false);
  const settled = vi.fn();
  void untilOnline(1_000).then(settled);

  await vi.advanceTimersByTimeAsync(1_000);

  expect(settled).toHaveBeenCalledWith(false);
  expect(onlineManager.hasListeners()).toBe(false);
});
