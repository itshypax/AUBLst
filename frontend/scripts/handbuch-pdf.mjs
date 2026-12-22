// Druckt dist/handbuch/ als PDF daneben. Läuft nach dem Build: npm run handbuch:pdf
import { statSync } from 'node:fs';
import { chromium } from '@playwright/test';
import { preview } from 'vite';

const ZIEL = 'dist/handbuch/Handbuch-Auenburg-Plus.pdf';

// Chromium schreibt Seitenbaum und Sprungziele unkomprimiert in die Datei.
function seitenzahlen(pdf) {
  const text = pdf.toString('latin1');
  const objekt = (nr) => text.match(new RegExp(`\\n${nr} 0 obj\\n([\\s\\S]*?)endobj`))[1];
  const blaetter = (nr) => {
    const kinder = objekt(nr).match(/\/Kids \[([^\]]*)\]/);
    return kinder ? [...kinder[1].matchAll(/(\d+) 0 R/g)].flatMap((k) => blaetter(k[1])) : [nr];
  };
  const seiten = blaetter(text.match(/\/Type \/Catalog[\s\S]*?\/Pages (\d+) 0 R/)[1]);
  const ziele = objekt(text.match(/\/Dests (\d+) 0 R/)[1]);
  return Object.fromEntries([...ziele.matchAll(/\/(\S+) \[(\d+) 0 R/g)].map(([, name, nr]) => [name, seiten.indexOf(nr) + 1]));
}

const server = await preview({ preview: { port: 4179, host: '127.0.0.1' }, logLevel: 'error' });
const browser = await chromium.launch().catch(() => chromium.launch({ channel: 'msedge' }));
try {
  const page = await browser.newPage({ colorScheme: 'light' });
  await page.emulateMedia({ media: 'print' });
  await page.goto(`${server.resolvedUrls.local[0]}handbuch/`, { waitUntil: 'networkidle' });

  // WebP landet unkomprimiert im PDF (rund 19 MB), JPEG wird übernommen.
  await page.evaluate(async () => {
    const grund = (el) => {
      const farbe = getComputedStyle(el).backgroundColor;
      return farbe !== 'rgba(0, 0, 0, 0)' ? farbe : el.parentElement ? grund(el.parentElement) : '#fff';
    };
    for (const img of document.querySelectorAll('img[src$=".webp"]')) {
      const { width, height } = img.getBoundingClientRect();
      if (!width) continue;
      img.loading = 'eager';
      await img.decode();
      const mass = Math.min(1, (Math.min(width / img.naturalWidth, height / img.naturalHeight) * 220) / 96);
      const flaeche = Object.assign(document.createElement('canvas'), { width: img.naturalWidth * mass, height: img.naturalHeight * mass });
      const stift = flaeche.getContext('2d');
      stift.fillStyle = grund(img);
      stift.fillRect(0, 0, flaeche.width, flaeche.height);
      stift.drawImage(img, 0, 0, flaeche.width, flaeche.height);
      img.src = flaeche.toDataURL('image/jpeg', 0.88);
      await img.decode();
    }
  });

  const drucke = (path) => page.pdf({ path, preferCSSPageSize: true, printBackground: true, outline: true, tagged: true });
  const zahlen = seitenzahlen(await drucke());
  const offen = await page.evaluate((zahlen) => {
    const links = [...document.querySelectorAll('#druckinhalt a')];
    for (const a of links) a.querySelector('i').textContent = zahlen[a.hash.slice(1)] || '';
    return links.filter((a) => !a.querySelector('i').textContent).map((a) => a.hash);
  }, zahlen);
  if (offen.length) throw new Error(`Ohne Seitenzahl im Inhalt: ${offen.join(', ')}`);
  await drucke(ZIEL);
  console.log(`${ZIEL}: ${Math.round(statSync(ZIEL).size / 1024)} KB`);
} finally {
  await browser.close();
  await server.close();
}
