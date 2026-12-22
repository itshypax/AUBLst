import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { canReloadUnattended, isNewerBuild, watchForNewBuild } from './new-build';

const page = (entry: string) => `<div id="app"></div><script type="module" src="${entry}"></script>`;
const OWN = './assets/main-old.js';

describe('isNewerBuild', () => {
  it('erkennt eine andere Startdatei', () => {
    expect(isNewerBuild(page('./assets/main-new.js'), OWN)).toBe(true);
    expect(isNewerBuild(page(OWN), OWN)).toBe(false);
  });

  it('hält die Wartungsseite nicht für einen neuen Build', () => {
    expect(isNewerBuild('<h1>Update läuft</h1>', OWN)).toBe(false);
  });
});

describe('watchForNewBuild', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    document.head.innerHTML = `<script type="module" src="${OWN}"></script>`;
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.head.innerHTML = '';
  });

  it('meldet einen neuen Build genau einmal und übersteht einen Ausfall davor', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(new Response(page(OWN)))
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockResolvedValueOnce(new Response(page('./assets/main-new.js'), { status: 503 }))
      .mockImplementation(async () => new Response(page('./assets/main-new.js')));
    vi.stubGlobal('fetch', fetchMock);
    const onNewBuild = vi.fn();
    watchForNewBuild(onNewBuild);

    await vi.advanceTimersByTimeAsync(3 * 60_000);
    expect(onNewBuild).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(3 * 60_000);
    expect(onNewBuild).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledTimes(4);
  });
});

describe('canReloadUnattended', () => {
  afterEach(() => {
    Reflect.deleteProperty(navigator, 'userAgentData');
    Reflect.deleteProperty(document, 'fullscreenElement');
  });

  it('lädt nur in Chromium und außerhalb des Vollbilds von selbst neu', () => {
    expect(canReloadUnattended()).toBe(false);
    Object.defineProperty(navigator, 'userAgentData', { value: {}, configurable: true });
    expect(canReloadUnattended()).toBe(true);
    Object.defineProperty(document, 'fullscreenElement', { value: document.body, configurable: true });
    expect(canReloadUnattended()).toBe(false);
  });
});
