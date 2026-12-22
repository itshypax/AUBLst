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
  expect(await hintergrund()).not.toBe(hell);
  await page.reload();
  expect(await hintergrund()).not.toBe(hell);
});
