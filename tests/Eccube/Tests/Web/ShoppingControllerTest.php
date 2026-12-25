<?php

declare(strict_types=1);

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Eccube\Tests\Web;

use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ObjectRepository;
use Eccube\Entity\BaseInfo;
use Eccube\Entity\Customer;
use Eccube\Entity\CustomerAddress;
use Eccube\Entity\Delivery;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Master\SaleType;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Entity\PaymentOption;
use Eccube\Entity\ProductClass;
use Eccube\Entity\Shipping;
use Eccube\Entity\TradeLaw;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Repository\PaymentRepository;
use Eccube\Repository\TradeLawRepository;
use Eccube\Tests\Fixture\Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ShoppingControllerTest extends AbstractShoppingControllerTestCase
{
    use MailerAssertionsTrait;

    private ?BaseInfoRepository $baseInfoRepository = null;

    private ?PaymentRepository $paymentRepository = null;

    private EntityRepository|ObjectRepository|TradeLawRepository|null $tradeLawRepository = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseInfoRepository = $this->entityManager->getRepository(BaseInfo::class);
        $this->paymentRepository = $this->entityManager->getRepository(Payment::class);
        $this->tradeLawRepository = $this->entityManager->getRepository(TradeLaw::class);
    }

    public function testRoutingShoppingLogin()
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/shopping/login');
        $this->expected = 'ログイン';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();
    }

    public function testComplete()
    {
        $Customer = $this->createCustomer();
        $Order = $this->createOrder($Customer);

        $session = $this->createSession($this->client);
        $session->set('eccube.front.shopping.order.id', $Order->getId());
        $session->save();

        $this->client->request(Request::METHOD_GET, $this->generateUrl('shopping_complete'));

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertNull($session->get('eccube.front.shopping.order.id'));
    }

    /**
     * 危険なXSS htmlインジェクションが削除されたことを確認するテスト
     *
     * 下記のものをチェックします。
     *     ・ ID属性の追加
     *     ・ <script> スクリプトインジェクション
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/5372
     */
    public function testCompleteWithXssInjectionAttack(): void
    {
        // Create a new news item for the homepage with a XSS attack (via <script> AND id attribute injection)
        $Customer = $this->createCustomer();
        $Order = $this->createOrder($Customer);
        $Order->setCompleteMessage("
                <div id='dangerous-id' class='safe_to_use_class'>
                    <p>注文完了テストメッセージ＃１</p>
                    <script>alert('XSS Attack')</script>
                    <a href='https://www.google.com'>safe html</a>
                </div>
        ");

        $this->entityManager->flush($Order);

        // 1つの新着情報を保存した後にホームページにアクセスする。
        // Request Homepage after saving a single news item
        $session = $this->createSession($this->client);
        $session->set('eccube.front.shopping.order.id', $Order->getId());
        $session->save();
        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('shopping_complete'));

        // <div>タグから危険なid属性が削除されていることを確認する。
        // Find that dangerous id attributes are removed from <div> tags.
        $testNewsArea_notFoundTest = $crawler->filter('#test-news-id');
        $this->assertCount(0, $testNewsArea_notFoundTest);

        // 安全なclass属性が出力されているかどうかを確認する。
        // Find if classes (which are safe) have been outputted
        $testNewsArea = $crawler->filter('.safe_to_use_class');
        $this->assertCount(1, $testNewsArea);

        // 安全なHTMLが存在するかどうかを確認する
        // Find if the safe HTML exists
        $this->assertStringContainsString('<p>注文完了テストメッセージ＃１</p>', $testNewsArea->outerHtml());
        $this->assertStringContainsString('<a href="https://www.google.com">safe html</a>', $testNewsArea->outerHtml());

        // 安全でないスクリプトが存在しないかどうかを確認する
        // Find if the unsafe script does not exist
        $this->assertStringNotContainsString("<script>alert('XSS Attack')</script>", $testNewsArea->outerHtml());
    }

    public function testShoppingError()
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('shopping_error'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    /**
     * カート→購入確認画面→完了画面
     */
    public function testCompleteWithLogin()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 手続き画面
        $crawler = $this->scenarioConfirm($Customer);
        $this->expected = 'ご注文手続き';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // 確認画面
        $crawler = $this->scenarioComplete($Customer, $this->generateUrl('shopping_confirm'));
        $this->expected = 'ご注文内容のご確認';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // 完了画面
        $this->scenarioCheckout($Customer);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_complete')));

        $BaseInfo = $this->baseInfoRepository->get();
        $this->assertEmailCount(1);
        /** @var Email $Message */
        $Message = $this->getMailerMessage(0);

        $this->expected = '['.$BaseInfo->getShopName().'] ご注文ありがとうございます';
        $this->actual = $Message->getSubject();
        $this->verify();

        // 生成された受注のチェック
        $Order = $this->entityManager->getRepository(Order::class)->findOneBy(
            [
                'Customer' => $Customer,
            ]
        );

        $OrderNew = $this->entityManager->getRepository(OrderStatus::class)->find(OrderStatus::NEW);
        $this->expected = $OrderNew;
        $this->assertInstanceOf(Order::class, $Order);
        $this->actual = $Order->getOrderStatus();
        $this->verify();

        $this->expected = $Customer->getName01();
        $this->actual = $Order->getName01();
        $this->verify();
    }

    /**
     * 購入確認画面→お届け先設定(未入力)
     */
    public function testDeliveryWithNotInput()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $this->scenarioConfirm($Customer);

        // お届け先指定画面
        $token = $this->getCsrfToken('_shopping_order');
        $this->scenarioRedirectTo($Customer, [
            'shopping_order_mode' => 'delivery',
            '_token' => $token,
        ]);

        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    /**
     * 購入確認画面→お届け先設定
     */
    public function testDeliveryWithPost()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $this->scenarioConfirm($Customer);

        // お届け先指定画面
        $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => 1,
                        'DeliveryTime' => 1,
                    ],
                ],
                'Payment' => 1,
                'use_point' => 0,
                'message' => $this->getFaker()->realText(),
                '_token' => 'dummy',
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping')));
    }

    /**
     * 購入確認画面→お届け先設定(入力エラー)
     */
    public function testDeliveryWithError()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $this->scenarioConfirm($Customer);

        // お届け先指定
        $token = $this->getCsrfToken('_shopping_order');
        $crawler = $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => 5, // delivery=5 は無効な値
                        'DeliveryTime' => 1,
                    ],
                ],
                'Payment' => 1,
                'use_point' => 0,
                'message' => $this->getFaker()->realText(),
                '_token' => $token,
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->expected = '選択した値は無効です。';
        $this->actual = $crawler->filter('p.ec-errorMessage')->text();
        $this->verify();
    }

    /**
     * 購入確認画面→支払い方法選択
     */
    public function testPaymentWithPost()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $this->scenarioConfirm($Customer);

        // 支払い方法選択
        $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => 1,
                        'DeliveryTime' => 1,
                    ],
                ],
                'Payment' => 1,
                'use_point' => 0,
                'message' => $this->getFaker()->realText(),
                '_token' => 'dummy',
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping')));
    }

    /**
     * 購入確認画面→支払い方法失敗する、レイアウトヘッダーとフッター確認
     */
    public function testOrtderConfirmLayout(): never
    {
        // 旧購入フロー(shopping_payment ルート / shopping フォーム / P.errormsg)前提のため保留.
        // 現行は shopping_redirect_to + _shopping_order フォームで、エラー表示も p.ec-errorMessage.
        $this->markTestIncomplete('現行の購入フロー・エラー表示に追従するまでスキップ');
        $faker = $this->getFaker();
        $Customer = $this->logIn();
        $client = $this->client;

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $crawler = $this->scenarioConfirm($Customer);

        // 支払い方法選択
        $crawler = $client->request(
            Request::METHOD_POST,
            $this->generateUrl('shopping_redirect_to'),
            [
                'shopping' => [
                    'shippings' => [
                        0 => [
                            'delivery' => 1,
                            'deliveryTime' => 1,
                        ],
                    ],
                    'payment' => 0,
                    'message' => $faker->text(),
                    '_token' => 'dummy',
                ],
            ]
        );
        // レイアウトヘッダーの部分確認
        $this->expected = 'header';
        $this->actual = $crawler->filter('header')->attr('id');
        $this->verify();

        // レイアウトフッターの部分確認
        $this->expected = 'footer';
        $this->actual = $crawler->filter('footer')->attr('id');
        $this->verify();

        // 確認画面で支払方法エラー表示する確認
        $this->expected = '有効な値ではありません。';
        $this->actual = $crawler->filter('P.errormsg')->text();
        $this->verify();
    }

    /**
     * 購入確認画面→支払い方法選択(エラー)
     */
    public function testPaymentWithError()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $this->scenarioConfirm($Customer);

        // 支払い方法選択
        $shoppingToken = $this->getCsrfToken('_shopping_order');
        $this->loginTo($Customer);
        $crawler = $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => 1,
                        'DeliveryTime' => 1,
                    ],
                ],
                'Payment' => 100, // payment=100 は無効な値
                'message' => $this->getFaker()->realText(),
                '_token' => $shoppingToken,
            ],
            ['shopping_order_mode' => 'payment'],
        ]);

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->expected = 'お支払い方法を選択してください。';
        $this->actual = $crawler->filter('p.ec-errorMessage')->text();
        $this->verify();
    }

    /**
     * 購入確認画面
     */
    public function testPaymentEmpty()
    {
        $this->getFaker();
        $Customer = $this->logIn();
        $client = $this->client;

        // カート画面
        $this->scenarioCartIn($Customer);

        // 支払い方法のMINとMAXルール変更
        $PaymentColl = $this->paymentRepository->findAll();
        foreach ($PaymentColl as $Payment) {
            $Payment->setRuleMin('0');
            $Payment->setRuleMax('0');
        }
        $this->entityManager->flush();
        // 確認画面
        $crawler = $this->scenarioConfirm($Customer);

        $this->assertTrue($client->getResponse()->isSuccessful());

        // 利用条件を満たす支払い方法が無いため, 支払い方法のラジオボタンは描画されない.
        $this->assertSame(0, $crawler->filter('.ec-orderPayment input[type="radio"]')->count());

        // 確認画面の GET 時点ではフォームが送信されていないためエラーは表示されない.
        $this->assertSame(0, $crawler->filter('.ec-errorMessage')->count());

        // 注文内容を確定しようとすると Payment の NotBlank でエラーになる.
        // 選択肢が空の場合のメッセージは front.shopping.payment_method_not_fount.
        // @see \Eccube\Form\Type\Shopping\OrderType::addPaymentForm()
        $crawler = $this->scenarioComplete($Customer, $this->generateUrl('shopping_confirm'));

        $this->assertTrue($client->getResponse()->isSuccessful());
        $this->expected = trans('front.shopping.payment_method_not_fount');
        $this->actual = $crawler->filter('.ec-orderPayment .ec-errorMessage')->text();
        $this->verify();
    }

    /**
     * 購入確認画面→お届け先の設定
     */
    public function testShippingChangeWithPost()
    {
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 確認画面
        $crawler = $this->scenarioConfirm($Customer);

        // お届け先指定画面
        $shippingId = $crawler->filter('div.ec-orderDelivery__change > button')->attr('data-id');
        $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => 1,
                        'DeliveryTime' => 1,
                    ],
                ],
                'Payment' => 1,
                'use_point' => 0,
                'message' => $this->getFaker()->realText(),
                'redirect_to' => $this->generateUrl('shopping_shipping', ['id' => $shippingId], UrlGeneratorInterface::ABSOLUTE_PATH),
                '_token' => 'dummy',
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_shipping', ['id' => $shippingId])));
    }

    /**
     * 注文手続き画面のお届け先選択画面で, 登録済みお届け先の編集画面を表示する.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressEditGet()
    {
        $Customer = $this->createCustomer('shopping-6259-edit-get@example.com');
        $CustomerAddress = $this->createCustomerAddress($Customer);

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        $crawler = $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('shopping_shipping_customer_address_edit', ['id' => $shippingId, 'ca_id' => $CustomerAddress->getId()])
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertStringContainsString('お届け先の変更', $crawler->html());
    }

    /**
     * 注文手続き画面のお届け先選択画面で, 登録済みお届け先を編集する.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressEdit()
    {
        $Customer = $this->createCustomer('shopping-6259-edit@example.com');
        $CustomerAddress = $this->createCustomerAddress($Customer);

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        $form = $this->createShippingFormData();
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('shopping_shipping_customer_address_edit', ['id' => $shippingId, 'ca_id' => $CustomerAddress->getId()]),
            ['shopping_shipping' => $form]
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_shipping', ['id' => $shippingId])));

        // クライアントのサブリクエストで更新された内容を確認するため, 最新状態を取得する.
        $id = $CustomerAddress->getId();
        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(CustomerAddress::class)->find($id);

        $this->assertInstanceOf(CustomerAddress::class, $updated);
        $this->expected = $form['name']['name01'];
        $this->actual = $updated->getName01();
        $this->verify();
    }

    /**
     * 適用中のお届け先住所を編集した場合は, 編集内容が Shipping にも反映される.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressEditAppliedToShipping()
    {
        $Customer = $this->createCustomer('shopping-6259-edit-applied@example.com');
        $CustomerAddress = $this->createCustomerAddress($Customer);

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        // 追加したお届け先を選択し, Shipping に適用する.
        $this->scenarioSelectCustomerAddress($shippingId, $CustomerAddress);

        $form = $this->createShippingFormData();
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('shopping_shipping_customer_address_edit', ['id' => $shippingId, 'ca_id' => $CustomerAddress->getId()]),
            ['shopping_shipping' => $form]
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_shipping', ['id' => $shippingId])));

        // クライアントのサブリクエストで更新された内容を確認するため, 最新状態を取得する.
        $this->entityManager->clear();
        $Shipping = $this->entityManager->getRepository(Shipping::class)->find($shippingId);

        // 適用中の住所を編集したため, 識別名に含まれない name02 も Shipping に反映される.
        $this->assertInstanceOf(Shipping::class, $Shipping);
        $this->expected = $form['name']['name02'];
        $this->actual = $Shipping->getName02();
        $this->verify();
    }

    /**
     * 適用中でないお届け先住所を編集した場合は, Shipping は変更されない.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressEditNotAppliedToShipping()
    {
        $Customer = $this->createCustomer('shopping-6259-edit-not-applied@example.com');
        $CustomerAddress = $this->createCustomerAddress($Customer);

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        // 選択せずに編集するため, Shipping には会員本人の住所が適用されている.
        $Shipping = $this->entityManager->getRepository(Shipping::class)->find($shippingId);
        $this->assertInstanceOf(Shipping::class, $Shipping);
        $before = $Shipping->getName02();

        $form = $this->createShippingFormData();
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('shopping_shipping_customer_address_edit', ['id' => $shippingId, 'ca_id' => $CustomerAddress->getId()]),
            ['shopping_shipping' => $form]
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_shipping', ['id' => $shippingId])));

        $this->entityManager->clear();
        $Shipping = $this->entityManager->getRepository(Shipping::class)->find($shippingId);

        $this->assertInstanceOf(Shipping::class, $Shipping);
        $this->expected = $before;
        $this->actual = $Shipping->getName02();
        $this->verify();
    }

    /**
     * 注文手続き画面のお届け先選択画面で, 登録済みお届け先を削除する.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressDelete()
    {
        $Customer = $this->createCustomer('shopping-6259-delete@example.com');
        $CustomerAddress = $this->createCustomerAddress($Customer);
        $id = $CustomerAddress->getId();

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        $this->client->request(
            Request::METHOD_DELETE,
            $this->generateUrl('shopping_shipping_customer_address_delete', ['id' => $shippingId, 'ca_id' => $id])
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_shipping', ['id' => $shippingId])));

        $deleted = $this->entityManager->getRepository(CustomerAddress::class)->find($id);
        $this->assertNotInstanceOf(CustomerAddress::class, $deleted);
    }

    /**
     * 他人のお届け先は編集できない(IDOR対策).
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressEditForbiddenOtherCustomer()
    {
        $Customer = $this->createCustomer('shopping-6259-idor-edit-a@example.com');
        $Other = $this->createCustomer('shopping-6259-idor-edit-b@example.com');
        $OtherAddress = $this->createCustomerAddress($Other);

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('shopping_shipping_customer_address_edit', ['id' => $shippingId, 'ca_id' => $OtherAddress->getId()])
        );

        $this->expected = 404;
        $this->actual = $this->client->getResponse()->getStatusCode();
        $this->verify();
    }

    /**
     * 他人のお届け先は削除できない(IDOR対策).
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressDeleteForbiddenOtherCustomer()
    {
        $Customer = $this->createCustomer('shopping-6259-idor-delete-a@example.com');
        $Other = $this->createCustomer('shopping-6259-idor-delete-b@example.com');
        $OtherAddress = $this->createCustomerAddress($Other);
        $id = $OtherAddress->getId();

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        $this->client->request(
            Request::METHOD_DELETE,
            $this->generateUrl('shopping_shipping_customer_address_delete', ['id' => $shippingId, 'ca_id' => $id])
        );

        $this->expected = 404;
        $this->actual = $this->client->getResponse()->getStatusCode();
        $this->verify();

        // 他人のお届け先が削除されていないこと.
        $notDeleted = $this->entityManager->getRepository(CustomerAddress::class)->find($id);
        $this->assertInstanceOf(CustomerAddress::class, $notDeleted);
    }

    /**
     * 存在しないお届け先の編集は404.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6259
     */
    public function testShippingCustomerAddressEditNotFound()
    {
        $Customer = $this->createCustomer('shopping-6259-edit-404@example.com');

        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);
        $shippingId = $this->getShippingId($Customer);

        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('shopping_shipping_customer_address_edit', ['id' => $shippingId, 'ca_id' => 999999999])
        );

        $this->expected = 404;
        $this->actual = $this->client->getResponse()->getStatusCode();
        $this->verify();
    }

    /**
     * 購入処理中の受注に紐づく Shipping の id を取得する.
     */
    private function getShippingId(Customer $Customer): int
    {
        /** @var Order $Order */
        $Order = $this->entityManager->getRepository(Order::class)->findOneBy(
            ['Customer' => $Customer],
            ['id' => 'DESC']
        );

        return $Order->getShippings()->first()->getId();
    }

    /**
     * お届け先選択画面で, 指定した会員のお届け先住所を選択して Shipping に適用する.
     */
    private function scenarioSelectCustomerAddress(int $shippingId, CustomerAddress $CustomerAddress): void
    {
        $crawler = $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('shopping_shipping', ['id' => $shippingId])
        );

        // 対象の住所の項目に描画されているラジオボタンの値を取得する.
        $addr02 = $CustomerAddress->getAddr02();
        $this->assertNotNull($addr02);
        $value = $crawler->filter('.ec-addressList__item')
            ->reduce(fn (Crawler $node) => str_contains($node->text(), $addr02))
            ->filter('input[type="radio"]')
            ->attr('value');
        $this->assertNotNull($value);

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('shopping_shipping', ['id' => $shippingId]),
            ['customer_address' => ['addresses' => $value, '_token' => 'dummy']]
        );
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping')));
    }

    /**
     * 購入確認画面→お届け先の設定→お届け先追加→購入完了
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/1305
     */
    public function testShippingShippingPost()
    {
        $Customer = $this->createCustomer();
        $client = $this->client;

        // カート画面
        $this->scenarioCartIn($Customer);

        // 手続き画面
        $crawler = $this->scenarioConfirm($Customer);

        // お届け先の変更ボタンから Shipping の id を取得する.
        $shippingId = $crawler->filter('div.ec-orderDelivery__change > button')->attr('data-id');

        // お届け先追加画面
        $client->request(
            Request::METHOD_GET,
            $this->generateUrl('shopping_shipping_edit', ['id' => $shippingId])
        );
        $this->assertTrue($client->getResponse()->isSuccessful());

        // お届け先を追加する. 電話番号は受注メールでの検証用に固定値を設定する.
        $phoneNumber = '222-222-222';
        $formData = $this->createShippingFormData();
        $formData['phone_number'] = $phoneNumber;
        $client->request(
            Request::METHOD_POST,
            $this->generateUrl('shopping_shipping_edit', ['id' => $shippingId]),
            ['shopping_shipping' => $formData]
        );
        $this->assertTrue($client->getResponse()->isRedirect($this->generateUrl('shopping')));

        // 確認画面
        $this->scenarioComplete($Customer, $this->generateUrl('shopping_confirm'));

        // 完了画面
        $this->scenarioCheckout($Customer);
        $this->assertTrue($client->getResponse()->isRedirect($this->generateUrl('shopping_complete')));

        // 変更した電話番号が受注メールのお届け先に反映されていること.
        // @see https://github.com/EC-CUBE/ec-cube/issues/1305
        $this->assertEmailCount(1);
        /** @var Email $Message */
        $Message = $this->getMailerMessage(0);
        // 電話番号はハイフンが除去されて保存される.
        // @see \Eccube\Form\EventListener\TruncateHyphenListener (PhoneNumberType の PRE_SUBMIT)
        $this->assertStringContainsString(
            str_replace('-', '', $phoneNumber),
            (string) $Message->getTextBody(),
            '変更した電話番号が一致するか'
        );
    }

    /**
     * @see https://github.com/EC-CUBE/ec-cube/issues/1280
     */
    public function testShippingEditTitle()
    {
        $Customer = $this->createCustomer();
        $client = $this->client;

        // カート画面
        $this->scenarioCartIn($Customer);

        // 手続き画面
        /** @var Crawler $crawler */
        $crawler = $this->scenarioConfirm($Customer);
        $this->expected = 'ご注文手続き';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // お届け先の変更ボタンから Shipping の id を取得する.
        $shippingId = $crawler->filter('div.ec-orderDelivery__change > button')->attr('data-id');

        // お届け先追加画面
        $crawler = $client->request(
            Request::METHOD_GET,
            $this->generateUrl('shopping_shipping_edit', ['id' => $shippingId])
        );
        $this->assertTrue($client->getResponse()->isSuccessful());

        // 会員としてログインしているため, 見出しは「お届け先の追加」になる.
        // @see https://github.com/EC-CUBE/ec-cube/issues/1280
        $this->expected = trans('front.shopping.shipping_edit_header_customer');
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();
    }

    /**
     * カート→購入確認画面→完了画面(配送業者を変更する)
     */
    public function testCompleteWithChangeDeliveryName(): void
    {
        $Customer = $this->createCustomer();
        $SaleTypeNormal = $this->entityManager->find(SaleType::class, SaleType::SALE_TYPE_NORMAL);
        $Delivery = static::getContainer()->get(Generator::class)->createDelivery();
        $Delivery->setSaleType($SaleTypeNormal);
        // Generator の sort_no は乱数(0〜99)のため固定し, 常に手続き画面の初期選択になるようにする.
        $Delivery->setSortNo(999);
        $this->entityManager->flush($Delivery);
        $Payments = $this->paymentRepository->findAll();
        $this->setUpPayments($Delivery, $Payments);
        $this->entityManager->flush();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 手続き画面
        $crawler = $this->scenarioConfirm($Customer);
        $this->expected = 'ご注文手続き';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => $Delivery->getId(),
                    'DeliveryTime' => null,
                ],
            ]
        );

        $this->expected = 'ご注文内容のご確認';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // 完了画面
        $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_checkout'),
            [],
            true
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_complete')));

        $BaseInfo = $this->baseInfoRepository->get();
        $this->assertEmailCount(1);
        /** @var Email $Message */
        $Message = $this->getMailerMessage(0);

        $this->expected = '['.$BaseInfo->getShopName().'] ご注文ありがとうございます';
        $this->actual = $Message->getSubject();
        $this->verify();

        // 生成された受注のチェック
        $Order = $this->entityManager->getRepository(Order::class)->findOneBy(
            [
                'Customer' => $Customer,
            ]
        );

        $OrderNew = $this->entityManager->getRepository(OrderStatus::class)->find(OrderStatus::NEW);
        $this->expected = $OrderNew;
        $this->assertInstanceOf(Order::class, $Order);
        $this->actual = $Order->getOrderStatus();
        $this->verify();

        $this->expected = $Customer->getName01();
        $this->actual = $Order->getName01();
        $this->verify();

        $Shipping = $Order->getShippings()->first();

        $this->expected = $Delivery->getName();
        $this->actual = $Shipping->getShippingDeliveryName();
        $this->verify();
    }

    /**
     * 手続き画面の初期選択とは別の配送業者に変更した場合, 受注の配送業者名も更新される
     */
    public function testCompleteWithChangeDeliveryFromDefault(): void
    {
        $Customer = $this->createCustomer();
        /** @var Delivery $DefaultDelivery */
        $DefaultDelivery = $this->entityManager->find(Delivery::class, 1);
        $DefaultDelivery->setSortNo(999);

        $Delivery = static::getContainer()->get(Generator::class)->createDelivery();
        $Delivery->setSaleType($DefaultDelivery->getSaleType());
        $Delivery->setName('変更後の配送業者');
        $Delivery->setSortNo(0);

        // 送料が変わると確認画面に進まず手続き画面に戻ることがあるため, 変更前後の送料をそろえる.
        $fees = [];
        foreach ($DefaultDelivery->getDeliveryFees() as $DeliveryFee) {
            $fees[$DeliveryFee->getPref()->getId()] = $DeliveryFee->getFee();
        }
        foreach ($Delivery->getDeliveryFees() as $DeliveryFee) {
            $DeliveryFee->setFee($fees[$DeliveryFee->getPref()->getId()]);
        }
        $this->entityManager->flush();
        $this->setUpPayments($Delivery, $this->paymentRepository->findAll());

        // カート画面
        $this->scenarioCartIn($Customer);

        // 手続き画面
        $crawler = $this->scenarioConfirm($Customer);
        $this->assertSame('ご注文手続き', $crawler->filter('.ec-pageHeader h1')->text());

        $Order = $this->entityManager->getRepository(Order::class)->findOneBy(['Customer' => $Customer]);
        $this->assertInstanceOf(Order::class, $Order);
        $this->assertSame($DefaultDelivery->getName(), $Order->getShippings()->first()->getShippingDeliveryName(), '変更前は初期選択の配送業者');

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => $Delivery->getId(),
                    'DeliveryTime' => null,
                ],
            ]
        );
        $this->assertSame('ご注文内容のご確認', $crawler->filter('.ec-pageHeader h1')->text());

        // 完了画面
        $this->scenarioComplete($Customer, $this->generateUrl('shopping_checkout'), [], true);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_complete')));

        // 保存された受注のチェック
        $Shipping = $this->entityManager->getRepository(Shipping::class)->findOneBy(['Order' => $Order->getId()]);
        $this->assertInstanceOf(Shipping::class, $Shipping);
        $this->entityManager->refresh($Shipping);
        $this->assertSame($Delivery->getId(), $Shipping->getDelivery()->getId());
        $this->assertSame('変更後の配送業者', $Shipping->getShippingDeliveryName());
    }

    /**
     * カート→購入確認画面→完了画面(テキストメールサニタイズ)
     */
    public function testCompleteWithSanitize()
    {
        $Customer = $this->createCustomer();
        $Customer->setName01('<Sanitize&>');
        $this->entityManager->flush();

        // カート画面
        $this->scenarioCartIn($Customer);

        // 手続き画面
        $crawler = $this->scenarioConfirm($Customer);
        $this->expected = 'ご注文手続き';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => 1,
                    'DeliveryTime' => null,
                ],
            ]
        );

        $this->expected = 'ご注文内容のご確認';
        $this->actual = $crawler->filter('.ec-pageHeader h1')->text();
        $this->verify();

        // 完了画面
        $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_checkout'),
            [],
            true
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_complete')));

        $BaseInfo = $this->baseInfoRepository->get();
        $this->assertEmailCount(1);
        /** @var Email $Message */
        $Message = $this->getMailerMessage(0);

        $this->expected = '['.$BaseInfo->getShopName().'] ご注文ありがとうございます';
        $this->actual = $Message->getSubject();
        $this->verify();

        $this->assertEmailTextBodyContains($Message, '＜Sanitize&＞', 'テキストメールがサニタイズされている');
        $this->assertEmailHtmlBodyContains($Message, '&lt;Sanitize&amp;&gt;', 'HTMLメールがサニタイズされている');
    }

    /**
     * 取引法を無効にすると、配信設定ページに取引法テスト文字が表示されないことを確認すること。
     * Check that with no trade law enabled, no trade law test will appear on the delivery settings page.
     */
    public function testDeliveryPageWithNoTradeLawsEnabled(): void
    {
        // Disable all trade laws
        $tradeLaws = $this->tradeLawRepository->findAll();
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setName(sprintf('Trade名称_%s', $id));
            $tradeLaw->setDescription(sprintf('Trade説明_%s', $id));
            $tradeLaw->setDisplayOrderScreen(false);
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        // Request delivery page
        $crawler = $this->scenarioConfirm($Customer);
        $this->assertStringNotContainsString('Trade名称', (string) $crawler->outerHtml());
        $this->assertStringNotContainsString('Trade説明', (string) $crawler->outerHtml());
    }

    /**
     * Check that with all trade laws enabled that trade law text will appear on the delivery settings page.
     * すべての取引法を有効にすると、取引法のテキストがご注文手続きページに表示されることを確認すること。
     */
    public function testDeliveryPageWithTradeLawsEnabled(): void
    {
        // Enable all trade laws
        $tradeLaws = $this->tradeLawRepository->findBy([], ['sortNo' => 'ASC']);
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setName(sprintf('Trade名称_%s', $id));
            $tradeLaw->setDescription(sprintf('Trade説明_%s', $id));
            $tradeLaw->setDisplayOrderScreen(true);
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        // Request delivery page
        $crawler = $this->scenarioConfirm($Customer);
        $headerId = 5;

        foreach ($tradeLaws as $tradeLaw) {
            $this->assertStringContainsString($tradeLaw->getDescription(), (string) $crawler->outerHtml());
            // Check sort order
            $this->assertEquals(
                $tradeLaw->getName(),
                $crawler->filter('.ec-rectHeading')->eq($headerId)->filter('h2')->first()->text()
            );
            $headerId++;
        }
    }

    /**
     * Check that with no trade law enabled, no trade law test will appear on the delivery settings page.
     */
    public function testConfirmationPageWithNoTradeLawsEnabled(): void
    {
        // Disable all trade laws
        $tradeLaws = $this->tradeLawRepository->findAll();
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setName(sprintf('Trade名称_%s', $id));
            $tradeLaw->setDescription(sprintf('Trade説明_%s', $id));
            $tradeLaw->setDisplayOrderScreen(false);
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        $crawler = $this->scenarioConfirm($Customer);

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => 1,
                    'DeliveryTime' => null,
                ],
            ]
        );

        $this->assertStringNotContainsString('Trade名称', (string) $crawler->outerHtml());
        $this->assertStringNotContainsString('Trade説明', (string) $crawler->outerHtml());
    }

    /**
     * Check that with all trade laws enabled, trade law test will appear on the delivery settings page.
     */
    public function testConfirmationPageWithTradeLawsEnabled(): void
    {
        // Disable all trade laws
        $tradeLaws = $this->tradeLawRepository->findBy([], ['sortNo' => 'ASC']);
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setName(sprintf('Trade名称_%s', $id));
            $tradeLaw->setDescription(sprintf('Trade説明_%s', $id));
            $tradeLaw->setDisplayOrderScreen(true);
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        $crawler = $this->scenarioConfirm($Customer);

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => 1,
                    'DeliveryTime' => null,
                ],
            ]
        );

        $headerId = 5;
        foreach ($tradeLaws as $tradeLaw) {
            $this->assertStringContainsString($tradeLaw->getDescription(), (string) $crawler->outerHtml());
            // Check sort order
            $this->assertEquals(
                $tradeLaw->getName(),
                $crawler->filter('.ec-rectHeading')->eq($headerId)->filter('h2')->first()->text()
            );
            $headerId++;
        }
    }

    /**
     *  Delivery Page
     * Test that no trade law data will be visible even if the display_order_screen is true
     * when name is empty or null
     */
    public function testDeliveryPageInvalidTradeLawDataEmptyName(): void
    {
        $tradeLaws = $this->tradeLawRepository->findBy([], ['sortNo' => 'ASC']);
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setDisplayOrderScreen(false);
            if ($id == 0) {
                $tradeLaw->setName('');
                $tradeLaw->setDescription('Trade：テスト説明');
                $tradeLaw->setDisplayOrderScreen(true);
            }
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        // Request delivery page
        $crawler = $this->scenarioConfirm($Customer);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('Trade：テスト説明', (string) $crawler->outerHtml());
    }

    /**
     * Delivery Page
     * Test that no trade law data will be visible even if the display_order_screen is true
     * when description is empty or null
     */
    public function testDeliveryPageInvalidTradeLawDataEmptyDescription(): void
    {
        $tradeLaws = $this->tradeLawRepository->findBy([], ['sortNo' => 'ASC']);
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setDisplayOrderScreen(false);
            if ($id == 0) {
                $tradeLaw->setName('Trade：テスト名称');
                $tradeLaw->setDescription('');
                $tradeLaw->setDisplayOrderScreen(true);
            }
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        // Request delivery page
        $crawler = $this->scenarioConfirm($Customer);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('Trade：テスト名称', (string) $crawler->outerHtml());
    }

    /**
     * Confirmation Page
     * Test that no trade law data will be visible even if the display_order_screen is true
     * when name is empty or null
     */
    public function testConfirmationPageInvalidTradeLawDataEmptyName(): void
    {
        // Disable all trade laws
        $tradeLaws = $this->tradeLawRepository->findBy([], ['sortNo' => 'ASC']);
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setDisplayOrderScreen(false);
            if ($id == 0) {
                $tradeLaw->setName('Trade：テスト名称');
                $tradeLaw->setDescription('');
                $tradeLaw->setDisplayOrderScreen(true);
            }
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        $crawler = $this->scenarioConfirm($Customer);

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => 1,
                    'DeliveryTime' => null,
                ],
            ]
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('Trade：テスト名称', (string) $crawler->outerHtml());
    }

    /**
     * Confirmation Page
     * Test that no trade law data will be visible even if the display_order_screen is true
     * when description is empty or null
     */
    public function testConfirmationPageInvalidTradeLawDataEmptyDescription(): void
    {
        // Disable all trade laws
        $tradeLaws = $this->tradeLawRepository->findBy([], ['sortNo' => 'ASC']);
        $id = 0;
        foreach ($tradeLaws as $tradeLaw) {
            $tradeLaw->setDisplayOrderScreen(false);
            if ($id == 0) {
                $tradeLaw->setName('');
                $tradeLaw->setDescription('Trade：テスト説明');
                $tradeLaw->setDisplayOrderScreen(true);
            }
            $id++;
        }
        $this->entityManager->flush();

        // Create case for delivery screen to appear
        $Customer = $this->createCustomer();

        // カート画面
        $this->scenarioCartIn($Customer);

        // ご注文手続きページ
        $crawler = $this->scenarioConfirm($Customer);

        // 確認画面
        $crawler = $this->scenarioComplete(
            $Customer,
            $this->generateUrl('shopping_confirm'),
            [
                [
                    'Delivery' => 1,
                    'DeliveryTime' => null,
                ],
            ]
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('Trade：テスト説明', (string) $crawler->outerHtml());
    }

    /**
     * Check can use point when has payment limit
     * https://github.com/EC-CUBE/ec-cube/issues/3916
     */
    public function testPaymentLimitAndPointCombination()
    {
        $Customer = $this->createCustomer();
        $Customer->setPoint('99999');
        $this->entityManager->flush($Customer);

        $price = 27777;
        $pointUse = 27777;
        /** @var ProductClass $ProductClass */
        $ProductClass = $this->entityManager->getRepository(ProductClass::class)->find(2);
        $ProductClass->setPrice02((string) $price);
        $this->entityManager->flush($ProductClass);

        $Delivery = static::getContainer()->get(Generator::class)->createDelivery();
        $Delivery->setSaleType($ProductClass->getSaleType());
        $this->entityManager->flush($Delivery);

        $COD1 = static::getContainer()->get(Generator::class)->createPayment($Delivery, 'COD1', 0, 0, 30000);
        $COD2 = static::getContainer()->get(Generator::class)->createPayment($Delivery, 'COD2', 0, 30001, 300000);

        // カート画面
        $this->scenarioCartIn($Customer, 2);

        // 確認画面
        $this->scenarioConfirm($Customer);

        // without use point with payment: COD2
        $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => $Delivery->getId(),
                        'DeliveryTime' => null,
                    ],
                ],
                'Payment' => $COD2->getId(),
                'use_point' => 0,
                'message' => $this->getFaker()->realText(),
                '_token' => 'dummy',
            ],
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping')));
        $crawler = $this->client->followRedirect();
        $html = $crawler->filter('body')->html();
        $this->assertStringNotContainsString($COD1->getMethod(), $html);
        $this->assertStringContainsString($COD2->getMethod(), $html);

        // use point with payment: COD1
        $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [
                    0 => [
                        'Delivery' => $Delivery->getId(),
                        'DeliveryTime' => null,
                    ],
                ],
                'Payment' => $COD2->getId(),
                'use_point' => $pointUse,
                'message' => $this->getFaker()->realText(),
                '_token' => 'dummy',
            ],
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping')));
        $crawler = $this->client->followRedirect();

        $html = $crawler->filter('body')->html();
        $this->assertStringContainsString($COD1->getMethod(), $html);
        $this->assertStringNotContainsString($COD2->getMethod(), $html);
    }

    /**
     * 利用条件(利用可能金額)に合致しないデフォルト支払方法の手数料が,
     * 注文手続き画面の初期表示で加算されないことを確認する.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6200
     */
    public function testDefaultPaymentChargeNotAppliedWhenConditionUnmet(): void
    {
        $Customer = $this->createCustomer();
        $Generator = static::getContainer()->get(Generator::class);

        // 商品価格を上げ, デフォルト支払方法の利用上限を超えるようにする.
        /** @var ProductClass $ProductClass */
        $ProductClass = $this->entityManager->getRepository(ProductClass::class)->find(2);
        $ProductClass->setPrice02('3000');
        $this->entityManager->flush($ProductClass);

        // フィクスチャ配送を除外し, このテスト専用の配送・支払方法だけを使う.
        /** @var Delivery $FixtureDelivery */
        $FixtureDelivery = $this->entityManager->find(Delivery::class, 1);
        $FixtureDelivery->setVisible(false);
        $this->entityManager->flush($FixtureDelivery);

        $Delivery = $Generator->createDelivery();
        $Delivery->setSaleType($ProductClass->getSaleType());
        $Delivery->setSortNo(999);
        $this->entityManager->flush($Delivery);

        // 先頭(デフォルト)候補: 手数料あり・利用上限 ¥1,000（#6200 再現条件）.
        $InvalidDefault = $Generator->createPayment($Delivery, 'INVALID6200', 500, 0, 1000);
        $InvalidDefault->setSortNo(10);
        // 再選択先: 手数料 ¥0・利用条件内.
        $ValidAlternative = $Generator->createPayment($Delivery, 'VALID6200', 0, 0, 999999999);
        $ValidAlternative->setSortNo(5);
        $this->entityManager->flush();

        // カート投入 → 注文手続き画面.
        $this->scenarioCartIn($Customer, 2);
        $crawler = $this->scenarioConfirm($Customer);
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        /** @var Order $Order */
        $Order = $this->entityManager->getRepository(Order::class)->findOneBy([
            'Customer' => $Customer,
            'OrderStatus' => OrderStatus::PROCESSING,
        ]);

        // 利用条件外のデフォルト支払方法が選択されず, 手数料(¥500)が加算されていないこと.
        $this->assertInstanceOf(Payment::class, $Order->getPayment());
        $this->assertSame($ValidAlternative->getId(), $Order->getPayment()->getId());
        $this->assertEquals(0, $Order->getCharge());

        $html = (string) $crawler->filter('body')->html();
        // 利用条件外の支払方法は選択肢に表示されないこと.
        $this->assertStringNotContainsString($InvalidDefault->getMethod(), $html);
        $this->assertStringContainsString($ValidAlternative->getMethod(), $html);
    }

    /**
     * @param Payment[] $Payments
     */
    private function setUpPayments(Delivery $Delivery, array $Payments)
    {
        foreach ($Payments as $Payment) {
            $PaymentOption = new PaymentOption();
            $PaymentOption
                ->setDeliveryId($Delivery->getId())
                ->setPaymentId($Payment->getId())
                ->setDelivery($Delivery)
                ->setPayment($Payment);
            $Payment->addPaymentOption($PaymentOption);
            $this->entityManager->persist($PaymentOption);
            $this->entityManager->flush($PaymentOption);
        }
    }

    /**
     * 配送方法に整数でない値・範囲外の値を送っても、入力エラーとして扱う.
     */
    #[DataProvider(methodName: 'provideInvalidDelivery')]
    public function testConfirmWithInvalidDelivery(string $delivery): void
    {
        $Customer = $this->createCustomer();
        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);

        $this->scenarioComplete($Customer, $this->generateUrl('shopping_confirm'), [
            ['Delivery' => $delivery, 'DeliveryTime' => ''],
        ]);

        $this->assertLessThan(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode());
    }

    #[DataProvider(methodName: 'provideInvalidDelivery')]
    public function testRedirectToWithInvalidDelivery(string $delivery): void
    {
        $Customer = $this->createCustomer();
        $this->scenarioCartIn($Customer);
        $this->scenarioConfirm($Customer);

        $this->scenarioRedirectTo($Customer, [
            '_shopping_order' => [
                'Shippings' => [['Delivery' => $delivery, 'DeliveryTime' => '']],
                'Payment' => 3,
                'redirect_to' => $this->generateUrl('shopping'),
                '_token' => 'dummy',
            ],
        ]);

        $this->assertLessThan(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function provideInvalidDelivery(): \Iterator
    {
        yield 'alpha' => ['abc'];
        yield 'out of range' => ['2147483648'];
    }
}
