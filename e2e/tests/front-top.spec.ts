import { test, expect, Page } from '@playwright/test';

// Desktop header search form (first form, not the mobile drawer duplicate)
const headerSearchForm = '.ec-layoutRole__header .ec-headerSearch';

// 時計を止めた状態で TOP を開く. 自動再生 (3 秒間隔) は page.clock.runFor() で進めた分だけ動く.
// 止まっていることの確認には, 一周して元のスライドへ戻らない 7 秒 (2 枚分) を使う
const openTopWithPausedClock = async (page: Page) => {
  await page.clock.install({ time: new Date('2026-01-01T00:00:00') });
  await page.clock.pauseAt(new Date('2026-01-01T00:00:01'));
  await page.goto('/');
  await page.waitForLoadState('load');

  const slider = page.locator('.main_visual');
  const slides = slider.locator('.item');
  const dots = slider.locator('.slick-dots li');
  await expect(slides.first()).toHaveClass(/is-active/);
  const slideCount = await slides.count();
  expect(slideCount).toBeGreaterThan(2);

  // 表示中のスライドは 1 枚だけで, ドットも同じ位置を示す
  const expectSlide = async (index: number) => {
    await expect(slides.nth(index)).toBeVisible();
    await expect(slider.locator('.item.is-active')).toHaveCount(1);
    await expect(dots.nth(index)).toHaveClass(/slick-active/);
  };
  await expectSlide(0);

  return { slider, dots, slideCount, expectSlide };
};

test.describe('Front Top Page (EF01)', () => {

  test('EF0101-UC01-T01 TOPページ 初期表示', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');

    const searchArea = page.locator(headerSearchForm).first();

    // カテゴリ選択ボックスが表示されている
    const categorySelect = searchArea.locator('select.category_id');
    await expect(categorySelect).toBeVisible();

    // 「全ての商品」がデフォルトで表示されている
    const defaultOption = categorySelect.locator('option').first();
    await expect(defaultOption).toHaveText('全ての商品');

    // カテゴリオプションが存在する
    const options = categorySelect.locator('option');
    const count = await options.count();
    expect(count).toBeGreaterThan(1);

    // キーワード検索入力欄が表示されている
    await expect(searchArea.locator('input.search-name')).toBeVisible();

    // 検索ボタンが表示されている
    await expect(searchArea.locator('button.ec-headerSearch__keywordBtn')).toBeVisible();

    // 新着情報セクションが表示されている
    await expect(page.locator('.ec-newsRole')).toBeVisible();
  });

  test('EF0101-UC01-T02 TOPページ 新着情報', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');

    // Check if news items exist
    const newsItems = page.locator('.ec-newsRole__newsItem');
    const newsCount = await newsItems.count();

    if (newsCount > 0) {
      // Click the first news heading to expand it
      const firstHeading = page.locator('.ec-newsRole__newsHeading').first();
      await firstHeading.click();
      await page.waitForTimeout(500);

      // Verify that the description expands and is visible
      const description = page.locator('.ec-newsRole__newsDescription').first();
      await expect(description).toBeVisible();

      // Verify description has content
      const descText = await description.textContent();
      expect(descText!.trim().length).toBeGreaterThan(0);
    }
    // If no news exists, skip gracefully (test still passes)
  });

  test('EF0101-UC01-T03 TOPページ メインビジュアルのスライダー', async ({ page }) => {
    // 自動再生 (3 秒間隔) で目的のスライドに進んでもテストが通らないよう, 時計を止めて操作する
    await page.clock.install({ time: new Date('2026-01-01T00:00:00') });
    await page.clock.pauseAt(new Date('2026-01-01T00:00:01'));
    await page.goto('/');
    await page.waitForLoadState('load');

    // 画像枚数分のドットが生成され、先頭のスライドが表示されている
    const slider = page.locator('.main_visual');
    const slides = slider.locator('.item');
    await expect(slides.first()).toHaveClass(/is-active/);
    const dots = slider.locator('.slick-dots li');
    const dotCount = await dots.count();
    expect(dotCount).toBeGreaterThan(1);
    expect(dotCount).toBe(await slides.count());
    await expect(dots.last().locator('button')).toHaveAttribute('aria-label', String(dotCount));

    // 末尾のドットをクリックすると, そのスライドへ切り替わる
    await dots.last().locator('button').click();
    await expect(slides.nth(dotCount - 1)).toHaveClass(/is-active/);
    await expect(dots.last()).toHaveClass(/slick-active/);
    await expect(slides.first()).not.toHaveClass(/is-active/);
  });

  test('EF0101-UC01-T04 TOPページ メインビジュアルをスワイプで切り替える', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    const { slider, slideCount, expectSlide } = await openTopWithPausedClock(page);
    const box = (await slider.boundingBox())!;
    const pointer = (type: string, ratio: number, init = {}) => slider.dispatchEvent(type, {
      pointerType: 'touch', isPrimary: true, clientX: box.x + box.width * ratio, clientY: box.y + box.height / 2, ...init,
    });
    const swipe = async (from: number, to: number) => {
      await pointer('pointerover', from);
      await pointer('pointerdown', from);
      await pointer('pointerup', to);
    };

    // 右へのスワイプで前, 左へのスワイプで次のスライドへ切り替わり, 端では反対側へ回り込む
    await swipe(0.2, 0.8);
    await expectSlide(slideCount - 1);
    await swipe(0.8, 0.2);
    await expectSlide(0);

    // 縦方向のスクロールはブラウザに任せ, 横方向だけをスワイプに使う
    await expect(slider).toHaveCSS('touch-action', 'pan-y');

    // 幅の 1/5 以下の移動, 縦スクロールなどで中断した操作, 2 本目の指では切り替わらない
    await swipe(0.5, 0.4);
    await expectSlide(0);
    for (const type of ['pointercancel', 'pointerleave']) {
      await pointer('pointerdown', 0.8);
      await pointer(type, 0.2);
      await pointer('pointerup', 0.2);
      await expectSlide(0);
    }
    await pointer('pointerdown', 0.2);
    await pointer('pointerdown', 0.8, { isPrimary: false });
    await pointer('pointerup', 0.8, { isPrimary: false });
    await pointer('pointerup', 0.2);
    await expectSlide(0);

    // 操作の間は画像のネイティブのドラッグを始めさせず, 動かした後の click ではスライド内のリンクを開かない.
    // 動かさずに離したとき (タップ) の click は止めない
    const isAllowed = (type: string) => slider.locator('.item.is-active img').evaluate((img, eventType) => (
      img.dispatchEvent(new MouseEvent(eventType, { bubbles: true, cancelable: true, detail: 1 }))
    ), type);
    await pointer('pointerdown', 0.5);
    expect(await isAllowed('dragstart')).toBe(false);
    await pointer('pointerup', 0.4);
    expect(await isAllowed('click')).toBe(false);
    await swipe(0.5, 0.5);
    expect(await isAllowed('click')).toBe(true);
    await expectSlide(0);

    // 自動再生の直前にスワイプしても, 次に進むのは切り替えから 3 秒後. タッチの後に止まったままにもならない
    await page.clock.runFor(2900);
    await swipe(0.8, 0.2);
    await expectSlide(1);
    await page.clock.runFor(2900);
    await expectSlide(1);
    await page.clock.runFor(200);
    await expectSlide(2);

    // 指を置いている間は進まず, 離すと再開する
    await pointer('pointerdown', 0.5);
    await page.clock.runFor(7000);
    await expectSlide(2);
    await pointer('pointerup', 0.5);
    await page.clock.runFor(3100);
    await expectSlide(3 % slideCount);
  });

  test('EF0101-UC01-T05 TOPページ メインビジュアルにマウスを載せている間は自動再生を止める', async ({ page }) => {
    const { slider, expectSlide } = await openTopWithPausedClock(page);

    await page.clock.runFor(3100);
    await expectSlide(1);

    await slider.locator('.item.is-active').hover();
    await page.clock.runFor(7000);
    await expectSlide(1);

    // 外れてから 3 秒後に次へ進む
    await page.locator(headerSearchForm).first().hover();
    await page.clock.runFor(2900);
    await expectSlide(1);
    await page.clock.runFor(200);
    await expectSlide(2);
  });

  test('EF0101-UC01-T06 TOPページ メインビジュアルのドットを操作した後の自動再生', async ({ page }) => {
    const { dots, slideCount, expectSlide } = await openTopWithPausedClock(page);

    // 自動再生の直前にクリックしても, フォーカスがある間は選んだスライドのまま進まない
    await page.clock.runFor(2900);
    const button = dots.nth(1).locator('button');
    await button.click();
    await expect(button).toBeFocused();
    await page.clock.runFor(7000);
    await expectSlide(1);

    // フォーカスが外れてから 3 秒後に次へ進む. マウスがドットの上に残っていても止まらない
    await button.blur();
    await page.clock.runFor(2900);
    await expectSlide(1);
    await page.clock.runFor(200);
    await expectSlide(2);

    // クリックでフォーカスが移らないブラウザ (Safari など) でも, クリックから 3 秒後に進む
    await page.clock.runFor(2800);
    await dots.nth(0).locator('button').dispatchEvent('click');
    await page.clock.runFor(2900);
    await expectSlide(0);
    await page.clock.runFor(200);
    await expectSlide(1 % slideCount);
  });

  test('EF0101-UC01-T07 TOPページ メインビジュアルはタブの再表示で二重に進まない', async ({ page }) => {
    const { slider, expectSlide } = await openTopWithPausedClock(page);
    const setHidden = (hidden: boolean) => page.evaluate((value) => {
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => value });
      document.dispatchEvent(new Event('visibilitychange'));
    }, hidden);

    await setHidden(true);
    await page.clock.runFor(7000);
    await expectSlide(0);
    await setHidden(false);
    await setHidden(false);
    await page.clock.runFor(3100);
    await expectSlide(1);

    // マウスを載せたままタブを切り替えて戻っても, 載せている間は止まったまま
    await slider.locator('.item.is-active').hover();
    await setHidden(true);
    await setHidden(false);
    await page.clock.runFor(7000);
    await expectSlide(1);
    await page.locator(headerSearchForm).first().hover();
    await page.clock.runFor(3100);
    await expectSlide(2);
  });

  test('送信がキャンセルされたフォームではオーバーレイを表示しない', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');
    const overlay = page.locator('.bg-load-overlay');
    const searchButton = page.locator(headerSearchForm).first().locator('button.ec-headerSearch__keywordBtn');

    // 本体より後に document へ登録された処理がキャンセルした場合も含めて判定する
    await page.evaluate(() => {
      document.addEventListener('submit', (e) => {
        e.preventDefault();
        document.body.dataset.submitCanceled = 'true';
      }, { once: true });
    });
    await searchButton.click();
    await expect(page.locator('body')).toHaveAttribute('data-submit-canceled', 'true');
    await expect(overlay).toHaveCount(0);

    // キャンセルされなければ表示する (submit イベントだけを発生させ, 画面は遷移させない)
    await page.evaluate(() => {
      document.querySelector('.ec-headerSearch form')!
        .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    });
    await expect(overlay).toHaveCount(1);
  });

  test('EF0101-UC02-T02 TOPページ SP のドロワーで下層カテゴリを開いてから遷移する', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/');
    await page.waitForLoadState('load');

    await page.locator('.ec-headerNavSP').click();
    const drawer = page.locator('.ec-drawerRole');
    await expect(drawer).toHaveClass(/is_active/);

    // 下層を持つカテゴリの 1 回目のクリックは遷移せずに下層を開く
    const parentItem = drawer.locator('.ec-itemNav__nav > li', { has: page.locator(':scope > a', { hasText: 'ジェラート' }) });
    const child = parentItem.locator(':scope > ul');
    await expect(child).toBeHidden();
    await parentItem.locator(':scope > a').click();
    await expect(child).toBeVisible();
    await expect(page).not.toHaveURL(/products\/list/);

    // 開いた状態でのクリックはカテゴリの一覧へ遷移する
    await parentItem.locator(':scope > a').click();
    await expect(page).toHaveURL(/products\/list\?category_id=1/);
  });

  test('EF0101-UC02-T01 TOPページ カテゴリ検索', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');

    // ヘッダーナビからカテゴリを選択（「新入荷」）
    const navItem = page.locator('.ec-itemNav__nav li a', { hasText: '新入荷' }).first();
    await navItem.click();
    await page.waitForLoadState('load');

    // 商品一覧ページに遷移する
    await expect(page).toHaveURL(/products\/list\?category_id=/);

    // パンくずにカテゴリ名が表示される
    await expect(page.locator('.ec-topicpath')).toContainText('新入荷');

    // 商品が表示される
    await expect(page.locator('.ec-shelfGrid')).toBeVisible();
  });

  test('EF0101-UC03-T01 TOPページ 全件検索', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');

    const searchArea = page.locator(headerSearchForm).first();

    // キーワード未入力で検索ボタンを押下する
    await searchArea.locator('button.ec-headerSearch__keywordBtn').click();
    await page.waitForLoadState('load');

    // 商品一覧に遷移する
    await expect(page).toHaveURL(/products\/list/);

    // 「全て」がトピックパスに表示される
    await expect(page.locator('.ec-topicpath')).toContainText('全て');

    // 商品が表示される
    const products = page.locator('ul.ec-shelfGrid li.ec-shelfGrid__item');
    await expect(products.first()).toBeVisible();
    const productCount = await products.count();
    expect(productCount).toBeGreaterThanOrEqual(1);
  });

  test('EF0101-UC03-T02 TOPページ カテゴリ絞込検索', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');

    const searchArea = page.locator(headerSearchForm).first();

    // カテゴリを選択する
    await searchArea.locator('select.category_id').selectOption({ label: '新入荷' });

    // 検索ボタンを押下する
    await searchArea.locator('button.ec-headerSearch__keywordBtn').click();
    await page.waitForLoadState('load');

    // パンくずに選択カテゴリが表示される
    await expect(page.locator('.ec-topicpath')).toContainText('新入荷');

    // 該当カテゴリの商品が表示される
    await expect(page.locator('.ec-shelfGrid')).toBeVisible();
  });

  test('EF0101-UC03-T02 TOPページ キーワード絞込検索', async ({ page }) => {
    await page.goto('/');
    await page.waitForLoadState('load');

    const searchArea = page.locator(headerSearchForm).first();

    // キーワードを入力する
    await searchArea.locator('input.search-name').fill('ジェラート');

    // 検索ボタンを押下する
    await searchArea.locator('button.ec-headerSearch__keywordBtn').click();
    await page.waitForLoadState('load');

    // パンくずにキーワードが表示される
    await expect(page.locator('.ec-topicpath')).toContainText('ジェラート');

    // 該当商品が表示される
    await expect(page.locator('.ec-shelfGrid')).toContainText('彩のジェラートCUBE');
  });
});
