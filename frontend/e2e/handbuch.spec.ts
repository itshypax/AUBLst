import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.goto('/handbuch/index.html');
});

for (const [eingabe, treffer] of [
  ['4-VLF-1', '4-VLF-1'],
  ['4vlf1', '4-VLF-1'],
  ['hfl', '1-HLF-1'],
  ['Atmeschutz', '1-HLF-1'],
  ['Höhenretung', 'Höhenrettung im Hafen'],
  ['hoehenrettung', 'Höhenrettung im Hafen'],
  ['Alarmmonitro', 'Alarmmonitor'],
]) {
  test(`Handbuch-Suche findet ${treffer} mit "${eingabe}"`, async ({ page }) => {
    await page.locator('#suche').fill(eingabe);
    await expect(page.locator('#treffer b').filter({ hasText: new RegExp(`^${treffer}$`) })).toBeVisible();
  });
}

test('Handbuch-Suche verwechselt kurze Rufnamen nicht', async ({ page }) => {
  await page.locator('#suche').fill('xyz');
  await expect(page.locator('#treffer')).toHaveText('Nichts gefunden.');
  await page.locator('#suche').fill('rth');
  await expect(page.locator('#treffer')).not.toContainText('RTW');
});

test('Handbuch-Suche zeigt Treffer im Titel zuerst', async ({ page }) => {
  await page.locator('#suche').fill('rwt');
  await expect(page.locator('#treffer b').first()).toHaveText('1-RTW-1');
  await page.locator('#suche').fill('wache 4');
  await page.locator('#treffer button').first().click();
  await expect(page).toHaveURL(/#wache-4$/);
  await expect(page.locator('#wache-4 h1')).toBeInViewport();
});

test('Handbuch-Überschriften haben eindeutige, funktionierende Links', async ({ page }) => {
  const ids = await page.locator('[id]').evaluateAll((alle) => alle.map((e) => e.id));
  expect(ids.filter((id, i) => ids.indexOf(id) !== i)).toEqual([]);
  const ziele = await page.locator('a[href^="#"]').evaluateAll((alle) => alle.map((a) => (a as HTMLAnchorElement).hash.slice(1)));
  expect(ziele.filter((id) => !ids.includes(id))).toEqual([]);

  await page.goto('about:blank');
  await page.goto('/handbuch/index.html#4-VLF-1');
  await expect(page.locator('[id="4-VLF-1"]')).toBeInViewport();
});

test('Handbuch merkt sich die dunkle Ansicht', async ({ page }) => {
  const hintergrund = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  const hell = await hintergrund();
  await page.locator('#farbe').click();
  await expect.poll(hintergrund).not.toBe(hell);
  await page.reload();
  await expect.poll(hintergrund).not.toBe(hell);
});

test('Handbuch zählt Kräfte, Material und Springer eines Einsatzes', async ({ page }) => {
  await page.goto('/handbuch/index.html#einsatz-zusammenstellen');
  const waehle = async (wache: string, ...fahrzeuge: string[]) => {
    await page.locator('#einsatzwache').getByRole('button', { name: wache }).click();
    for (const f of fahrzeuge) await page.locator(`#einsatzwahl [data-r="${f}"]`).click();
  };
  const ergebnis = page.locator('#einsatz');
  await waehle('Wache 4 Neustadt', '4-HLF-1', '4-VLF-1');
  await expect(ergebnis.locator('h3')).toHaveText('2 Einheiten, 8 bis 10 Einsatzkräfte');
  await expect(ergebnis).toContainText('2750 l Wasser');
  await expect(ergebnis).toContainText('8 Atemschutzgeräte');
  await waehle('Wache 4 Neustadt', '4-GW-RH-1');
  await expect(ergebnis.locator('h3')).toHaveText('3 Einheiten, 10 Einsatzkräfte');
  await waehle('Wache 1 Innenstadt', '1-GW-AS-1', '1-GW-SAN-1');
  await expect(ergebnis.locator('.hinweis')).toContainText('Wache 1 hat nur 2 Springer');
  await ergebnis.getByRole('button', { name: 'Alle entfernen' }).click();
  await expect(ergebnis).toHaveText('Noch kein Fahrzeug ausgewählt.');
});

test('Handbuch zeigt Bilder groß an', async ({ page }) => {
  await page.goto('/handbuch/index.html#4-VLF-1');
  const gross = page.locator('#gross');
  await page.locator('.fz [data-gross="4-VLF-1"]').click();
  await expect(gross).toBeVisible();
  await expect(gross.locator('h2')).toHaveText('4-VLF-1');
  await expect(gross).toContainText('Tierrettungsbox');
  await page.keyboard.press('ArrowRight');
  await expect(gross.locator('h2')).toHaveText('4-GW-RH-1');
  await gross.getByRole('button', { name: 'Schließen' }).click();
  await expect(gross).toBeHidden();
  const fehlend = await page.evaluate(() => [...document.querySelectorAll<HTMLElement>('[data-gross]')].map((b) => b.dataset.gross ?? '').filter((id) => !document.getElementById(id)));
  expect(fehlend).toEqual([]);
});

test('Handbuch markiert das Kapitel in der Navigation', async ({ page }) => {
  await page.goto('/handbuch/index.html');
  const aktiv = page.locator('#klappe [aria-current]');
  await expect(aktiv).toHaveText('Vorwort');
  if (!(await aktiv.isVisible())) await page.locator('#klappe summary').click();
  await page.locator('#klappe').getByRole('link', { name: 'Notarztwache 42' }).click();
  await expect(aktiv).toHaveText('Notarztwache 42');
  await expect(page.locator('#wache-42 h1')).toBeInViewport();
});

test('Handbuch zeigt Wachen und Werkzeuge als eigene Seiten', async ({ page }) => {
  await page.locator('#standorte').scrollIntoViewIfNeeded();
  const wache = page.locator('#wache a');
  await wache.scrollIntoViewIfNeeded();
  await page.waitForFunction(() => history.state?.y === scrollY && scrollY > 0);
  const vorher = await page.evaluate(() => scrollY);
  await wache.click();
  await expect(page.locator('main > section:visible')).toHaveCount(1);
  await expect(page.locator('#wache-4 h1')).toBeInViewport();
  await expect(page).toHaveTitle('Feuerwache 4 Neustadt | Handbuch Auenburg+');
  await page.goBack();
  await expect(page.locator('#vorwort')).toBeVisible();
  await expect(page.locator('#wache-4')).toBeHidden();
  await expect.poll(() => page.evaluate(() => scrollY)).toBe(vorher);
});

test('Springer-Rechner lässt die Besatzung des VLF wählen', async ({ page }) => {
  await page.goto('/handbuch/index.html#springer-rechner');
  await page.getByRole('group', { name: 'Besatzung' }).getByRole('button', { name: '2' }).click();
  await page.locator('#planer [data-r="4-VLF-1"]').click();
  await expect(page.locator('#plaetze')).toHaveText('2 von 4 Springern frei');
});
