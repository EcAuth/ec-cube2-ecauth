import { test, expect, Page } from '@playwright/test';
import path from 'node:path';

/**
 * 導入ガイド（https://ec-auth.io/guide/）に載せる、管理画面のスクリーンショットを撮る。
 * ふだんの E2E では動かさない。CI では admin-passkey-flow.spec.ts が終わったあとに
 * GUIDE_SHOTS=1 で動かし、guide-screenshots/ を artifact に上げる。画像は ecauth-website の
 * static/images/guide/ に置く。
 *
 *   GUIDE_SHOTS=1 npx playwright test tests/guide-screenshots.spec.ts
 *
 * 画像に実際の接続情報を写さない。Client ID の欄は見本の値で上書きし、EcAuth Base URL と
 * RP ID の欄は空にしてから撮る。管理画面の URL（ADMIN_DIR）が入らないよう、ページ全体ではなく
 * 要素だけを撮る。
 */
const ADMIN_LOGIN_ID = process.env.ECCUBE_ADMIN_LOGIN_ID || 'admin';
const ADMIN_PASSWORD = process.env.ECCUBE_ADMIN_PASSWORD || 'password';
const PLUGIN_ID = process.env.ECCUBE_PLUGIN_ID || '10000';
const ADMIN_BASE = process.env.ECCUBE_ADMIN_BASE || '/admin/';
const ADMIN_BASE_RE = ADMIN_BASE.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

const OUT = path.join(__dirname, '..', 'guide-screenshots');
const SAMPLE_CLIENT_ID = 'ec-example-jp-0123456789abcdef0123456789abcdef';
const SAMPLE_FRONT_CLIENT_ID = 'ec-example-jp-front-fedcba9876543210fedcba9876543210';

const login = async (page: Page): Promise<void> => {
  await page.goto(ADMIN_BASE);
  await page.fill('input[name="login_id"]', ADMIN_LOGIN_ID);
  await page.fill('input[name="password"]', ADMIN_PASSWORD);
  await Promise.all([
    page.waitForURL(new RegExp(`${ADMIN_BASE_RE}home\\.php`), { timeout: 15000 }),
    page.click('a:has-text("LOGIN")'),
  ]);
};

test.describe.serial('導入ガイドのスクリーンショット', () => {
  test.skip(!process.env.GUIDE_SHOTS, 'GUIDE_SHOTS=1 のときだけ撮る');
  test.use({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 });

  test('ログイン画面', async ({ page }) => {
    await page.goto(ADMIN_BASE);
    await expect(page.getByText('パスキーでログイン')).toBeVisible();
    await page.screenshot({ path: path.join(OUT, 'eccube2-admin-login.png') });
  });

  test('プラグイン設定', async ({ page }) => {
    await login(page);
    await page.goto(`${ADMIN_BASE}load_plugin_config.php?plugin_id=${PLUGIN_ID}`);

    // 実際の接続情報を写さない
    await page.fill('input[name="client_id"]', SAMPLE_CLIENT_ID);
    await page.fill('input[name="front_client_id"]', SAMPLE_FRONT_CLIENT_ID);
    await page.fill('input[name="ecauth_base_url"]', '');
    await page.fill('input[name="rp_id"]', '');
    await page.locator('input[name="rp_id"]').blur();

    await page.locator('#form1').screenshot({ path: path.join(OUT, 'eccube2-config.png') });
    const nextStep = page.locator('.ecauth-config .card').filter({ has: page.locator('h3', { hasText: '次のステップ' }) });
    if ((await nextStep.count()) > 0) {
      await nextStep.screenshot({ path: path.join(OUT, 'eccube2-config-next-step.png') });
    }
  });

  test('パスキー管理', async ({ page }) => {
    await login(page);
    await page.goto(`${ADMIN_BASE}ecauth/passkey.php`);
    await expect(page.locator('#ecauth-passkey-add')).toBeVisible();
    await page.locator('#ownersstore').screenshot({ path: path.join(OUT, 'eccube2-passkey-list.png') });
  });
});
