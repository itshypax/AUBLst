import { mount } from 'svelte';
import './styles/app.css';
import App from './App.svelte';

// After a deploy a tab that stayed open still asks for the old build's lazy chunks,
// which are gone (404). One reload fetches the new build; the minute guard keeps a
// chunk that is really missing from reloading the page in a loop.
window.addEventListener('vite:preloadError', (event) => {
  const key = 'aublst-stale-chunk-reload';
  if (Date.now() - Number(sessionStorage.getItem(key) ?? 0) < 60_000) return;
  sessionStorage.setItem(key, String(Date.now()));
  event.preventDefault();
  window.location.reload();
});

const app = mount(App, { target: document.getElementById('app')! });

if ('serviceWorker' in navigator) {
  if (import.meta.env.PROD) {
    window.addEventListener('load', () => {
      void navigator.serviceWorker.register('./sw.js');
    });
  } else {
    // A previously installed production worker can otherwise keep an old editor
    // bundle alive on localhost, even though Vite itself is already up to date.
    window.addEventListener('load', () => {
      void (async () => {
        const wasControlled = navigator.serviceWorker.controller !== null;
        const registrations = await navigator.serviceWorker.getRegistrations();
        await Promise.all(registrations.map((registration) => registration.unregister()));

        if ('caches' in window) {
          const cacheNames = await caches.keys();
          await Promise.all(cacheNames.map((cacheName) => caches.delete(cacheName)));
        }

        const resetKey = 'emdispatch-dev-worker-reset';
        if (wasControlled && sessionStorage.getItem(resetKey) !== 'done') {
          sessionStorage.setItem(resetKey, 'done');
          window.location.reload();
          return;
        }
        sessionStorage.removeItem(resetKey);
      })();
    });
  }
}

export default app;
