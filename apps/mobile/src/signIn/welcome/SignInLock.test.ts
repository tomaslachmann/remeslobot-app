import { describe, expect, it } from 'vitest';
import { SignInLock } from './SignInLock';

function deferred() {
  let resolve: (value: string) => void = () => undefined;
  let reject: (error: Error) => void = () => undefined;
  const promise = new Promise<string>((res, rej) => {
    resolve = res;
    reject = rej;
  });

  return { promise, resolve, reject };
}

describe('jedno přihlášení najednou', () => {
  it('během přihlášení přes Apple se Google nespustí', async () => {
    const lock = new SignInLock();
    const apple = deferred();
    let googleStarted = false;

    const appleRun = lock.run('apple', () => apple.promise);
    expect(lock.current()).toBe('apple');
    expect(await lock.run('google', async () => (googleStarted = true))).toBeNull();
    expect(googleStarted).toBe(false);

    apple.resolve('signedIn');
    expect(await appleRun).toBe('signedIn');
    expect(lock.current()).toBeNull();
  });

  it('po chybě (výpadek sítě) se zámek uvolní a další ťuknutí projde', async () => {
    const lock = new SignInLock();
    const apple = deferred();
    const appleRun = lock.run('apple', () => apple.promise);

    apple.reject(new Error('Network request failed'));
    await expect(appleRun).rejects.toThrow();
    expect(await lock.run('google', async () => 'signedIn')).toBe('signedIn');
  });

  it('obrazovka se dozví o začátku i konci přihlášení', async () => {
    const lock = new SignInLock();
    const seen: (string | null)[] = [];
    const unsubscribe = lock.subscribe(() => seen.push(lock.current()));

    await lock.run('apple', async () => 'signedIn');
    unsubscribe();
    await lock.run('google', async () => 'signedIn');

    expect(seen).toEqual(['apple', null]);
  });
});
