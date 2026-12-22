// Der Name der Startdatei trägt einen Hash ihres Inhalts. Steht der eigene nicht mehr
// in der ausgelieferten Seite, läuft auf dem Server ein neuerer Build.
const CHECK_INTERVAL_MS = 60_000;

export function isNewerBuild(page: string, ownEntry: string): boolean {
  // Wartungs- und Fehlerseiten haben kein #app und zählen nicht als neuer Build.
  return page.includes('id="app"') && !page.includes(ownEntry);
}

export function watchForNewBuild(onNewBuild: () => void): () => void {
  const entry = document.querySelector('script[type="module"][src]')?.getAttribute('src');
  if (!entry) return () => undefined;
  const timer = window.setInterval(() => void check(), CHECK_INTERVAL_MS);

  async function check(): Promise<void> {
    try {
      const response = await fetch('./index.html', { cache: 'no-store' });
      if (!response.ok || !isNewerBuild(await response.text(), entry!)) return;
      window.clearInterval(timer);
      onNewBuild();
    } catch {
      // Server gerade nicht erreichbar, der nächste Durchgang fragt wieder.
    }
  }

  return () => window.clearInterval(timer);
}

// Nach dem Neuladen spielen nur Chromium-Browser ohne neuen Klick wieder Ton ab, und den
// Vollbildmodus verliert die Seite überall. Ein Monitor ohne Bedienung bliebe sonst stumm.
export function canReloadUnattended(): boolean {
  return 'userAgentData' in navigator && !document.fullscreenElement;
}

export function reloadUnattended(): void {
  if (canReloadUnattended()) location.reload();
}
