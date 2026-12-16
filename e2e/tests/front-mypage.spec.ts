import { test, expect, Page } from '@playwright/test';
import { ADMIN_PASSWORD, ADMIN_ROUTE, ADMIN_USER, CUSTOMER_PASSWORD, VALID_PASSWORD } from '../config/default.config';

/** お届け先が上限数に達している専用会員 (e2e/setup-fixtures.php が作成する)。 */
const addressMaxTestEmail = 'addr-max-test@test.test';

/**
 * Helper: Login as the test customer via /mypage/login.
 */
async function loginAsTestCustomer(page: Page) {
  await page.goto('/mypage/login');
  await page.waitForLoadState('load');
  await page.locator('input[name="login_email"]').fill('playwright@test.test');
  await page.locator('input[name="login_pass"]').fill(CUSTOMER_PASSWORD);
  await page.getByRole('button', { name: 'ログイン' }).click();
  await page.waitForLoadState('load');
}

/**
 * Helper: Create a new active customer via admin and return their email/password.
 * Uses admin to create the customer directly, avoiding the front-end registration flow
 * which may require email confirmation.
 */
async function createCustomerViaAdmin(page: Page): Promise<{ email: string; password: string }> {
  const adminRoute = ADMIN_ROUTE;
  const email = `test_withdraw_${Date.now()}@example.com`;
  const password = VALID_PASSWORD;

  const adminPage = await page.context().newPage();
  await adminPage.goto(`/${adminRoute}/`);
  await adminPage.waitForLoadState('load');
  await adminPage.locator('#login_id').fill(ADMIN_USER);
  await adminPage.locator('#password').fill(ADMIN_PASSWORD);
  await adminPage.getByRole('button', { name: 'ログイン' }).click();
  await adminPage.waitForLoadState('load');

  // Go to new customer registration page
  await adminPage.goto(`/${adminRoute}/customer/new`);
  await adminPage.waitForLoadState('load');

  // Fill the form
  await adminPage.locator('#admin_customer_name_name01').fill('退会');
  await adminPage.locator('#admin_customer_name_name02').fill('テスト');
  await adminPage.locator('#admin_customer_kana_kana01').fill('タイカイ');
  await adminPage.locator('#admin_customer_kana_kana02').fill('テスト');
  await adminPage.locator('#admin_customer_postal_code').fill('530-0001');
  await adminPage.locator('#admin_customer_address_pref').selectOption({ value: '27' });
  await adminPage.locator('#admin_customer_address_addr01').fill('大阪市北区');
  await adminPage.locator('#admin_customer_address_addr02').fill('梅田2-4-9');
  await adminPage.locator('#admin_customer_phone_number').fill('111111111');
  await adminPage.locator('#admin_customer_email').fill(email);
  await adminPage.locator('#admin_customer_plain_password_first').fill(password);
  await adminPage.locator('#admin_customer_plain_password_second').fill(password);
  await adminPage.locator('#admin_customer_status').selectOption({ value: '2' }); // 本会員
  await adminPage.locator('#admin_customer_point').fill('0');

  // Submit
  await adminPage.locator('.c-conversionArea button[type="submit"]').first().click();
  await adminPage.waitForLoadState('load');
  await adminPage.close();

  return { email, password };
}

/**
 * Helper: Login with a specific email and password.
 */
async function loginAs(page: Page, email: string, password: string) {
  await page.goto('/mypage/login');
  await page.waitForLoadState('load');
  await page.locator('input[name="login_email"]').fill(email);
  await page.locator('input[name="login_pass"]').fill(password);
  await page.getByRole('button', { name: 'ログイン' }).click();
  await page.waitForLoadState('load');
}

/**
 * Helper: Add product to cart via AJAX and complete purchase.
 * Returns after completing the purchase.
 */
async function createOrder(page: Page) {
  await page.goto('/products/detail/2');
  await page.waitForLoadState('load');

  await page.locator('.add-cart').click();
  await expect(page.locator('.ec-modal')).toBeVisible({ timeout: 10_000 });

  // Go to cart
  await page.locator('.ec-modal-box a', { hasText: 'カートへ進む' }).click();
  await page.waitForLoadState('load');

  // Go to checkout
  await page.getByRole('link', { name: 'レジに進む' }).click();
  await page.waitForLoadState('load');

  // Confirm
  await page.locator('.ec-blockBtn--action', { hasText: '確認する' }).click();
  await page.waitForLoadState('load');

  // Order
  await page.locator('.ec-blockBtn--action', { hasText: '注文する' }).click();
  await page.waitForLoadState('load');
  await expect(page).toHaveURL(/\/shopping\/complete/);
}

/**
 * Helper: Clean up cart by deleting all items.
 */
async function clearCart(page: Page) {
  await page.goto('/cart');
  await page.waitForLoadState('load');
  page.on('dialog', dialog => dialog.accept());
  const deleteLinks = page.locator('.ec-cartRow__delColumn a');
  while (await deleteLinks.count() > 0) {
    await deleteLinks.first().click();
    await page.waitForLoadState('load');
  }
}

/**
 * Helper: Add a delivery address and return to the address list page.
 */
async function addDeliveryAddress(page: Page, addr01: string) {
  await page.goto('/mypage/delivery');
  await page.waitForLoadState('load');

  // Click add button
  await page.locator('div.ec-addressRole div.ec-addressRole__actions a').click();
  await page.waitForLoadState('load');

  // Fill form
  await page.locator('#customer_address_name_name01').fill('姓05');
  await page.locator('#customer_address_name_name02').fill('名05');
  await page.locator('#customer_address_kana_kana01').fill('セイ');
  await page.locator('#customer_address_kana_kana02').fill('メイ');
  await page.locator('#customer_address_postal_code').fill('530-0001');
  await page.locator('#customer_address_address_pref').selectOption({ value: '27' });
  await page.waitForTimeout(1000);
  await page.locator('#customer_address_address_addr01').fill(addr01);
  await page.locator('#customer_address_address_addr02').fill('梅田2-4-9 ブリーゼタワー13F');
  await page.locator('#customer_address_phone_number').fill('111-111-111');

  // Submit
  await page.locator('div.ec-RegisterRole__actions button').click();
  await page.waitForLoadState('load');

  // Verify back on address list page
  await expect(page.locator('div.ec-pageHeader h1')).toContainText('お届け先一覧');
}

/**
 * Helper: Return the order number of the most recently created order for the
 * logged-in customer by reading the first "詳細を見る" link on the order history.
 * The order detail link is /mypage/history/{order_no}.
 */
async function getLatestOrderNo(page: Page): Promise<string> {
  await page.goto('/mypage/');
  await page.waitForLoadState('load');
  const href = await page.locator('p.ec-historyListHeader__action a').first().getAttribute('href');
  const matched = href?.match(/\/mypage\/history\/(.+)$/);
  expect(matched, `order detail link should contain an order_no: ${href}`).not.toBeNull();
  return matched![1];
}

/**
 * Helper: Set the tracking number (お問い合わせ番号) of the given order's first
 * shipping via the admin order/shipping edit screen. Opens a separate admin page,
 * logs in, searches for the order by its order number (so the test never depends
 * on global ordering), and saves the tracking number.
 */
async function setTrackingNumberViaAdmin(page: Page, orderNo: string, trackingNumber: string) {
  const adminRoute = ADMIN_ROUTE;

  const adminPage = await page.context().newPage();
  await adminPage.goto(`/${adminRoute}/`);
  await adminPage.waitForLoadState('load');
  await adminPage.locator('#login_id').fill(ADMIN_USER);
  await adminPage.locator('#password').fill(ADMIN_PASSWORD);
  await adminPage.getByRole('button', { name: 'ログイン' }).click();
  await adminPage.waitForLoadState('load');

  // Search the order by its order number and open that specific order
  await adminPage.goto(`/${adminRoute}/order`);
  await adminPage.waitForLoadState('load');
  await adminPage.locator('#admin_search_order_multi').fill(orderNo);
  await adminPage.locator('#search_form #search_submit').click();
  await adminPage.waitForLoadState('load');

  // Target the row whose order number cell matches orderNo, then its order link
  // (so we never follow the wrong row even if the search returns multiple).
  const orderRow = adminPage.locator('table tbody tr', { hasText: orderNo });
  const orderLink = orderRow.locator('a[href*="/order/"]').first();
  await expect(orderLink).toBeVisible();
  const orderEditHref = await orderLink.getAttribute('href');
  await adminPage.goto(orderEditHref!);
  await adminPage.waitForLoadState('load');

  // Navigate to the shipping edit page
  const shippingEditLink = adminPage.locator('a[href*="/shipping/"][href*="/edit"]');
  await expect(shippingEditLink).toBeVisible();
  const shippingEditHref = await shippingEditLink.getAttribute('href');
  await adminPage.goto(shippingEditHref!);
  await adminPage.waitForLoadState('load');
  await expect(adminPage.locator('.c-pageTitle')).toContainText('出荷登録');

  // Fill the tracking number and save
  await adminPage.locator('#form_shippings_0_tracking_number').fill(trackingNumber);
  await adminPage.locator('button.ladda-button[type="submit"]').click();
  await adminPage.waitForLoadState('load');
  await expect(adminPage.locator('.alert-success')).toContainText('保存しました', { timeout: 30_000 });
  await expect(adminPage.locator('#form_shippings_0_tracking_number')).toHaveValue(trackingNumber);

  await adminPage.close();
}

test.describe('Front Mypage (EF05)', () => {

  test('EF0501-UC01-T01 Mypage 初期表示', async ({ page }) => {
    await loginAsTestCustomer(page);

    await page.goto('/mypage/');
    await page.waitForLoadState('load');

    // Verify all mypage navigation items are displayed
    const navList = page.locator('ul.ec-navlistRole__navlist');
    await expect(navList.locator('li:nth-child(1) a')).toContainText('ご注文履歴');
    await expect(navList.locator('li:nth-child(2) a')).toContainText('お気に入り一覧');
    await expect(navList.locator('li:nth-child(3) a')).toContainText('会員情報編集');
    await expect(navList.locator('li:nth-child(4) a')).toContainText('お届け先一覧');
    await expect(navList.locator('li:nth-child(5) a')).toContainText('退会手続き');
  });

  test('EF0502-UC01-T01 Mypage ご注文履歴', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Create an order so order history is not empty
    await createOrder(page);

    // Go to mypage order history
    await page.goto('/mypage/');
    await page.waitForLoadState('load');

    // Verify order history page
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('ご注文履歴');

    // Verify order number is displayed
    const mainContent = page.locator('main.ec-layoutRole__main');
    await expect(mainContent).toContainText('ご注文番号');

    // Verify "詳細を見る" button is displayed
    await expect(page.locator('p.ec-historyListHeader__action a').first()).toContainText('詳細を見る');
  });

  test('EF0503-UC01-T01 Mypage ご注文履歴詳細', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Create an order if not already created
    await createOrder(page);

    // Go to mypage and click first order detail
    await page.goto('/mypage/');
    await page.waitForLoadState('load');
    await page.locator('p.ec-historyListHeader__action a').first().click();
    await page.waitForLoadState('load');

    // Verify history detail page
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('ご注文履歴詳細');

    // Verify sections exist
    await expect(page.locator('div.ec-orderOrder')).toContainText('ご注文状況');
    await expect(page.locator('div.ec-orderDelivery div.ec-rectHeading h2')).toContainText('配送情報');
    await expect(page.locator('div.ec-orderDelivery__title').first()).toContainText('お届け先');
    await expect(page.locator('div.ec-orderPayment div.ec-rectHeading h2')).toContainText('お支払い情報');
    await expect(page.locator('div.ec-orderConfirm div.ec-rectHeading h2')).toContainText('お問い合わせ');
    await expect(page.locator('div.ec-orderMails div.ec-rectHeading h2')).toContainText('メール配信履歴一覧');

    // Verify total box
    const totalBox = page.locator('div.ec-orderRole__summary div.ec-totalBox');
    await expect(totalBox).toContainText('小計');
    await expect(totalBox).toContainText('手数料');
    await expect(totalBox).toContainText('送料');
    await expect(totalBox).toContainText('合計');
  });

  test('EF0503-UC01-T05 Mypage ご注文履歴詳細 メール本文の開閉', async ({ page }) => {
    await loginAsTestCustomer(page);
    await createOrder(page);

    // 注文完了メールが配信履歴に残る
    const orderNo = await getLatestOrderNo(page);
    await page.goto(`/mypage/history/${orderNo}`);
    await page.waitForLoadState('load');

    const mail = page.locator('.ec-orderMail').first();
    const body = mail.locator('.ec-orderMail__body');
    await expect(body).toBeHidden();

    // 件名で本文が開き, 「閉じる」で閉じ, 件名でもう一度開く
    await mail.locator('.ec-orderMail__link a').click();
    await expect(body).toBeVisible();
    await mail.locator('.ec-orderMail__close a').click();
    await expect(body).toBeHidden();
    await mail.locator('.ec-orderMail__link a').click();
    await expect(body).toBeVisible();
  });

  test('EF0503-UC01-T03 Mypage ご注文履歴詳細 お問い合わせ番号表示', async ({ page }) => {
    const trackingNumber = '1234567890123';

    await loginAsTestCustomer(page);

    // Create an order, capture its order number, then set its tracking number via admin
    await createOrder(page);
    const orderNo = await getLatestOrderNo(page);
    await setTrackingNumberViaAdmin(page, orderNo, trackingNumber);

    // Open that specific order's detail page directly (no dependency on list ordering)
    await page.goto(`/mypage/history/${orderNo}`);
    await page.waitForLoadState('load');
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('ご注文履歴詳細');

    // The tracking number label and value are shown in the delivery section
    const delivery = page.locator('div.ec-orderDelivery');
    await expect(delivery).toContainText('お問い合わせ番号');
    await expect(delivery).toContainText(trackingNumber);

    // The tracking number is displayed right after the delivery time item
    const labels = delivery.locator('div.ec-definitions--soft dt');
    const deliveryTimeIndex = (await labels.allTextContents()).findIndex(t => t.includes('お届け時間'));
    expect(deliveryTimeIndex).toBeGreaterThanOrEqual(0);
    await expect(labels.nth(deliveryTimeIndex + 1)).toContainText('お問い合わせ番号');
  });

  test('EF0503-UC01-T04 Mypage ご注文履歴詳細 お問い合わせ番号未設定は非表示', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Create an order without a tracking number, then open that specific order
    await createOrder(page);
    const orderNo = await getLatestOrderNo(page);
    await page.goto(`/mypage/history/${orderNo}`);
    await page.waitForLoadState('load');
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('ご注文履歴詳細');

    // The tracking number item is not rendered (structural check on the label dt)
    const delivery = page.locator('div.ec-orderDelivery');
    await expect(delivery.locator('dt', { hasText: 'お問い合わせ番号' })).toHaveCount(0);
  });

  test('EF0503-UC01-T02 Mypage お気に入り一覧', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Go to favorites page - initially empty
    await page.goto('/mypage/favorite');
    await page.waitForLoadState('load');
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('お気に入り一覧');
    await expect(page.locator('div.ec-favoriteRole')).toContainText('お気に入りは登録されていません');

    // Add product to favorites
    await page.goto('/products/detail/2');
    await page.waitForLoadState('load');
    await page.locator('button#favorite').click();
    await page.waitForLoadState('load');

    // Go to favorites and verify
    await page.goto('/mypage/favorite');
    await page.waitForLoadState('load');
    await expect(page.locator('ul.ec-favoriteRole__itemList li:nth-child(1) p.ec-favoriteRole__itemTitle')).toContainText('チェリーアイスサンド');

    // Delete the favorite
    page.on('dialog', dialog => dialog.accept());
    await page.locator('ul.ec-favoriteRole__itemList li:nth-child(1) a.ec-closeBtn--circle').click();
    await page.waitForLoadState('load');

    // Verify removed
    await expect(page.locator('div.ec-favoriteRole')).toContainText('お気に入りは登録されていません');
  });

  test('EF0504-UC01-T01 Mypage 会員情報編集', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Go to member info edit page
    await page.goto('/mypage/change');
    await page.waitForLoadState('load');

    await expect(page.locator('div.ec-pageHeader h1')).toContainText('会員情報編集');

    // Verify existing info is displayed
    const currentName01 = await page.locator('#entry_name_name01').inputValue();
    expect(currentName01.length).toBeGreaterThan(0);

    // Save original values for restoration
    const origName01 = currentName01;
    const origName02 = await page.locator('#entry_name_name02').inputValue();

    // Fill the form with new values (keep same email to not break other tests)
    await page.locator('#entry_name_name01').fill('姓05');
    await page.locator('#entry_name_name02').fill('名05');
    await page.locator('#entry_kana_kana01').fill('セイ');
    await page.locator('#entry_kana_kana02').fill('メイ');
    await page.locator('#entry_postal_code').fill('5300001');
    await page.locator('#entry_address_pref').selectOption({ value: '27' });
    await page.waitForTimeout(1000);
    await page.locator('#entry_address_addr01').fill('大阪市北区');
    await page.locator('#entry_address_addr02').fill('梅田2-4-9 ブリーゼタワー13F');
    await page.locator('#entry_phone_number').fill('111111111');
    await page.locator('#entry_email_first').fill('playwright@test.test');
    await page.locator('#entry_email_second').fill('playwright@test.test');
    // Leave password fields empty to keep the current password

    // Submit
    await page.locator('div.ec-editRole form button.ec-blockBtn--cancel', { hasText: '登録する' }).click();
    await page.waitForLoadState('load');

    // Verify completion page
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('会員情報編集(完了)');

    // Click "トップページへ" button
    await page.locator('div.ec-registerCompleteRole a.ec-blockBtn--cancel').click();
    await page.waitForLoadState('load');

    // Verify top page
    await expect(page.locator('.ec-newsRole')).toBeVisible();
  });

  test('EF0506-UC01-T01 Mypage お届け先編集表示', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Go to delivery address list
    await page.goto('/mypage/delivery');
    await page.waitForLoadState('load');

    await expect(page.locator('div.ec-pageHeader h1')).toContainText('お届け先一覧');
  });

  test('EF0506-UC01-T02 Mypage お届け先編集作成変更', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Create a new delivery address
    await addDeliveryAddress(page, '大阪市北区');

    // Verify the address appears in the list
    await expect(page.locator('div.ec-addressList div:nth-child(1) div.ec-addressList__address')).toContainText('大阪市北区');

    // Edit the address
    await page.locator('div.ec-addressList div:nth-child(1) div.ec-addressList__action a').click();
    await page.waitForLoadState('load');

    // Change city
    await page.locator('#customer_address_address_addr01').fill('大阪市南区');

    // Submit
    await page.locator('div.ec-RegisterRole__actions button').click();
    await page.waitForLoadState('load');

    // Verify updated
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('お届け先一覧');
    await expect(page.locator('div.ec-addressList div:nth-child(1) div.ec-addressList__address')).toContainText('大阪市南区');

    // Cleanup: delete the address
    page.on('dialog', dialog => dialog.accept());
    await page.locator('div.ec-addressList div:nth-child(1) a.ec-addressList__remove').click();
    await page.waitForLoadState('load');
  });

  test('EF0506-UC03-T01 Mypage お届け先編集削除', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Create a delivery address to delete
    await addDeliveryAddress(page, '大阪市西区');

    // Verify the address appears
    await expect(page.locator('div.ec-addressList div:nth-child(1) div.ec-addressList__address')).toContainText('大阪市西区');

    // Delete the address
    page.on('dialog', dialog => dialog.accept());
    await page.locator('div.ec-addressList div:nth-child(1) a.ec-addressList__remove').click();
    await page.waitForLoadState('load');

    // Verify deleted - "お届け先は登録されていません。" should appear
    await expect(page.locator('#page_mypage_delivery')).toContainText('お届け先は登録されていません');
  });

  test('EF0506-UC03-T02 Mypage お届け先上限確認', async ({ page }) => {
    // お届け先が上限数に達している専用会員でログインする。
    // 共有会員 playwright@test.test に上限数まで足すと、直前の EF0506-UC03-T01 が
    // 「お届け先は登録されていません」を前提にしているため壊れる。
    // 会員とお届け先は e2e/setup-fixtures.php が eccube_deliv_addr_max 件ぶん用意する。
    await loginAs(page, addressMaxTestEmail, CUSTOMER_PASSWORD);

    await page.goto('/mypage/delivery');
    await page.waitForLoadState('load');

    // 上限に達しているので「お届け先を追加する」リンクは出ず、エラーメッセージに置き換わる。
    // 上限値 (eccube_deliv_addr_max) はテスト側に固定値で持たない。
    const actions = page.locator('.ec-addressRole__actions');
    await expect(actions.locator('span.ec-errorMessage'))
      .toContainText(/お届け先登録の上限の\d+件に達しています/);
    await expect(actions.locator('a[href$="/mypage/delivery/new"]')).toHaveCount(0);

    // 上限に達した状態で追加画面へ直接アクセスしても入力させない
    // (Eccube\Controller\Mypage\DeliveryController::edit が NotFoundHttpException を投げる)
    const response = await page.goto('/mypage/delivery/new');
    expect(response?.status()).toBe(404);
  });

  test('EF0507-UC03-T01 Mypage 退会手続き 未実施', async ({ page }) => {
    await loginAsTestCustomer(page);

    // Go to withdrawal page
    await page.goto('/mypage/withdraw');
    await page.waitForLoadState('load');

    // Click "退会手続きへ" button
    await page.locator('div.ec-withdrawRole form button').click();
    await page.waitForLoadState('load');

    // Verify confirm page is displayed
    await expect(page.locator('div.ec-withdrawConfirmRole')).toBeVisible();

    // Click "いいえ、退会しません" (cancel)
    await page.locator('div.ec-withdrawConfirmRole form a.ec-withdrawConfirmRole__cancel').click();
    await page.waitForLoadState('load');

    // Verify back on mypage
    const navList = page.locator('ul.ec-navlistRole__navlist');
    await expect(navList.locator('li:nth-child(1) a')).toContainText('ご注文履歴');
    await expect(navList.locator('li:nth-child(5) a')).toContainText('退会手続き');
  });

  test('EF0507-UC03-T02 Mypage 退会手続き', async ({ page }) => {
    // Create a new customer specifically for withdrawal via admin
    const { email, password } = await createCustomerViaAdmin(page);

    // Login as the new customer
    await loginAs(page, email, password);

    // Go to withdrawal page
    await page.goto('/mypage/withdraw');
    await page.waitForLoadState('load');

    // Click "退会手続きへ" button
    await page.locator('div.ec-withdrawRole form button').click();
    await page.waitForLoadState('load');

    // Click "はい、退会します" (confirm withdrawal)
    await page.locator('div.ec-withdrawConfirmRole form button').click();
    await page.waitForLoadState('load');

    // Verify withdrawal complete
    await expect(page.locator('div.ec-pageHeader h1')).toContainText('退会手続き');
    await expect(page.locator('div.ec-withdrawCompleteRole div.ec-reportHeading')).toContainText('退会が完了いたしました');

    // Click "トップページへ"
    await page.locator('div.ec-withdrawCompleteRole a.ec-blockBtn--cancel').click();
    await page.waitForLoadState('load');

    // Verify top page
    await expect(page.locator('.ec-newsRole')).toBeVisible();
  });
});
