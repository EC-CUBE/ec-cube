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

namespace Eccube\Tests\Web\Admin\Order;

use Eccube\Entity\AuthorityRole;
use Eccube\Entity\Master\OrderItemType;
use Eccube\Entity\Order;
use Eccube\Entity\ProductClass;
use Eccube\Entity\Shipping;
use Eccube\Repository\ShippingRepository;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

final class ShippingControllerTest extends AbstractEditControllerTestCase
{
    use MailerAssertionsTrait;

    protected ?ShippingRepository $shippingRepository = null;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->shippingRepository = $this->entityManager->getRepository(Shipping::class);
    }

    public function testIndex()
    {
        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_shipping_edit', ['id' => '99999'])
        );
        $this->assertTrue($this->client->getResponse()->isNotFound());
    }

    public function testShippingMessageNoticeWhenPost()
    {
        $Customer = $this->createCustomer();
        $Order = $this->createOrder($Customer);

        $crawler = $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()])
        );
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $form = $crawler->selectButton('登録')->form();

        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        $info = $crawler->filter('#page_admin_shipping_edit > div.c-container > div.c-contentsArea > div.alert.alert-primary')->text();
        $success = $crawler->filter('#page_admin_shipping_edit > div.c-container > div.c-contentsArea > div.alert.alert-success')->text();
        $this->assertStringContainsString('保存しました', $success);
        $this->assertStringContainsString('出荷に関わる情報が変更されました。送料の変更が必要な場合は、受注管理より手動で変更してください。', $info);
    }

    public function testEditAddTrackingNumber()
    {
        $trackingNumber = '11111111111111111111';

        $Order = $this->createOrder($this->createCustomer());
        /** @var Shipping $Shipping */
        $Shipping = $Order->getShippings()->first();
        $shippingId = $Shipping->getId();

        $this->assertNull($Shipping->getTrackingNumber());

        $crawler = $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()])
        );
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $form = $crawler->selectButton('登録')->form();
        $form['form[shippings][0][tracking_number]']->setValue($trackingNumber);

        $this->client->submit($form);
        $crawler = $this->client->followRedirect();

        $success = $crawler->filter('#page_admin_shipping_edit > div.c-container > div.c-contentsArea > div.alert.alert-success')->text();
        $this->assertStringContainsString('保存しました', $success);

        $expectedShipping = $this->entityManager->find(Shipping::class, $shippingId);
        $this->assertInstanceOf(Shipping::class, $expectedShipping);
        $this->assertSame($trackingNumber, $expectedShipping->getTrackingNumber());
    }

    /**
     * 出荷編集画面(複数配送対応の ShippingController)で出荷日を手動編集できることを確認するテスト.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6528
     */
    public function testEditShippingDate()
    {
        $Order = $this->createOrder($this->createCustomer());
        /** @var Shipping $Shipping */
        $Shipping = $Order->getShippings()->first();
        $shippingId = $Shipping->getId();

        $shippingFormData = $this->createShippingFormDataForEdit($Shipping);
        $shippingFormData['shipping_date'] = '2021-05-06T07:08:09';

        $formData['shippings'] = [$shippingFormData];
        $formData['_token'] = 'dummy';
        $formData['add_shipping'] = '';

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()]),
            [
                'form' => $formData,
                'mode' => 'register',
            ]
        );
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()])));

        $expectedShipping = $this->entityManager->find(Shipping::class, $shippingId);
        $this->assertInstanceOf(Shipping::class, $expectedShipping);
        // タイムゾーン表現に依存せず, 指し示す時刻(instant)が一致することを確認する.
        $this->assertSame(
            (new \DateTime('2021-05-06T07:08:09'))->getTimestamp(),
            $expectedShipping->getShippingDate()->getTimestamp()
        );
    }

    /**
     * 出荷先の追加と削除のテスト
     */
    public function testAddAndDeleteShipping()
    {
        $Customer = $this->createCustomer();
        $Order = $this->createOrder($Customer);
        $OrderId = $Order->getId();
        /** @var Shipping $Shipping */
        $Shipping = $Order->getShippings()->first();

        // 編集前は出荷先が１個
        $this->assertCount(1, $Order->getShippings());

        // 出荷登録画面表示
        $crawler = $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()])
        );
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        // 出荷先を追加ボタンを押下
        $form = $crawler->selectButton('登録')->form();
        $form['form[add_shipping]']->setValue('1');

        $this->client->submit($form);
        $crawler = $this->client->getCrawler();

        // 出荷登録フォームが２個に増えていることを確認
        $card1 = $crawler->filter('#form1 > div.c-contentsArea__cols > div > div > div:nth-child(1) > div.card-header > div > div.col-8 > div > span')->text();
        $this->assertStringContainsString('出荷情報(1)', $card1);
        $card2 = $crawler->filter('#form1 > div.c-contentsArea__cols > div > div > div:nth-child(2) > div.card-header > div > div.col-8 > div > span')->text();
        $this->assertStringContainsString('出荷情報(2)', $card2);

        // ２個の出荷登録フォームを作成
        $shippingFormData = $this->createShippingFormDataForEdit($Shipping);
        $newShippingFormData = $this->createShippingFormData($this->createProduct());
        $formData['shippings'] = [$shippingFormData, $newShippingFormData];
        $formData['_token'] = 'dummy';
        $formData['add_shipping'] = '';

        // 登録
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()]),
            [
                'form' => $formData,
                'mode' => 'register',
            ]
        );

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()])));

        // 出荷先が２個で登録されていることを確認
        $expectedOrder = $this->entityManager->find(Order::class, $OrderId);
        $this->assertInstanceOf(Order::class, $expectedOrder);
        $this->assertCount(2, $expectedOrder->getShippings());

        // 1個の出荷登録フォームを作成
        $formData['shippings'] = [$shippingFormData];
        $formData['_token'] = 'dummy';
        $formData['add_shipping'] = '';

        // 登録
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()]),
            [
                'form' => $formData,
                'mode' => 'register',
            ]
        );
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()])));

        // 出荷先が1個で登録されていることを確認
        $expectedOrder = $this->entityManager->find(Order::class, $OrderId);
        $this->assertInstanceOf(Order::class, $expectedOrder);
        $this->assertCount(1, $expectedOrder->getShippings());
    }

    /**
     * 出荷済みの出荷に対して出荷完了メール送信リクエストを送信する
     */
    public function testSendNotifyMail()
    {
        $Order = $this->createOrder($this->createCustomer());
        /** @var Shipping $Shipping */
        $Shipping = $Order->getShippings()->first();

        $shippingDate = new \DateTime();
        $Shipping->setShippingDate($shippingDate);
        $this->entityManager->persist($Shipping);
        $this->entityManager->flush();

        $this->client->request(
            Request::METHOD_PUT,
            $this->generateUrl('admin_shipping_notify_mail', ['id' => $Shipping->getId()])
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $this->assertEmailCount(1);
        /** @var Email $Message */
        $Message = $this->getMailerMessage(0);

        $this->assertEmailTextBodyContains($Message, 'お客さまがご注文された以下の商品を発送いたしました');
        $this->assertEmailHtmlBodyContains($Message, 'お客さまがご注文された以下の商品を発送いたしました');

        $this->assertEquals($Order->getEmail(), $Message->getTo()[0]->getAddress());
    }

    public function testSendNotifyMailWithSanitize()
    {
        $Customer = $this->createCustomer();
        $Customer->setName01('<Sanitize&>');

        $Order = $this->createOrder($Customer);
        /** @var Shipping $Shipping */
        $Shipping = $Order->getShippings()->first();

        $shippingDate = new \DateTime();
        $Shipping->setShippingDate($shippingDate);
        $this->entityManager->persist($Shipping);
        $this->entityManager->flush();

        $this->client->request(
            Request::METHOD_PUT,
            $this->generateUrl('admin_shipping_notify_mail', ['id' => $Shipping->getId()])
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $this->assertEmailCount(1);
        /** @var Email $Message */
        $Message = $this->getMailerMessage(0);

        $this->assertEmailTextBodyContains($Message, 'お客さまがご注文された以下の商品を発送いたしました');
        $this->assertEmailHtmlBodyContains($Message, 'お客さまがご注文された以下の商品を発送いたしました');

        $this->assertEquals($Order->getEmail(), $Message->getTo()[0]->getAddress());

        $this->assertEmailTextBodyContains($Message, '＜Sanitize&＞', 'テキストメールがサニタイズされている');
        $this->assertEmailHtmlBodyContains($Message, '&lt;Sanitize&amp;&gt;', 'HTMLメールがサニタイズされている');
    }

    public function testNotSendNotifyMail()
    {
        $Order = $this->createOrder($this->createCustomer());
        /** @var Shipping $Shipping */
        $Shipping = $Order->getShippings()->first();

        $this->client->request(
            Request::METHOD_PUT,
            $this->generateUrl('admin_shipping_notify_mail', ['id' => $Shipping->getId()])
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $this->assertEmailCount(1);
    }

    /**
     * 発送管理で追加した商品明細の税額が計算されている
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/4193
     */
    #[Group(name: 'decimal')]
    public function testCalculateTax()
    {
        $Product = $this->createProduct('test', 2);
        /** @var ProductClass $ProductClass1 */
        $ProductClass1 = $Product->getProductClasses()[0];
        $ProductClass1->setPrice02('1000');
        /** @var ProductClass $ProductClass2 */
        $ProductClass2 = $Product->getProductClasses()[1];
        $ProductClass2->setPrice02('2000');

        $this->entityManager->persist($Product);
        $this->entityManager->persist($ProductClass1);
        $this->entityManager->persist($ProductClass2);
        $this->entityManager->flush();

        $Customer = $this->createCustomer();
        $Order = $this->createOrderWithProductClasses($Customer, [$ProductClass1]);
        $Shipping = $Order->getShippings()->first();
        $this->entityManager->persist($Order);

        $shippingFormData = $this->createShippingFormDataForEdit($Shipping);
        $shippingFormData['OrderItems'][] = [
            'ProductClass' => $ProductClass2->getId(),
            'price' => $ProductClass2->getPrice02(),
            'quantity' => '1',
            'product_name' => $Product->getName(),
            'order_item_type' => OrderItemType::PRODUCT,
        ];

        $formData['shippings'] = [$shippingFormData];
        $formData['_token'] = 'dummy';
        $formData['add_shipping'] = '';

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_shipping_edit', ['id' => $Order->getId()]),
            [
                'form' => $formData,
                'mode' => 'register',
            ]
        );

        // 税額が計算されている
        /** @var Order $Order */
        $Order = $this->entityManager->find(Order::class, $Order->getId());
        $this->assertSame('100.00', $Order->getProductOrderItems()[0]->getTax());
        $this->assertSame('200.00', $Order->getProductOrderItems()[1]->getTax());
    }

    /**
     * 権限管理で受注管理（/order）を拒否したメンバーは、出荷の編集・更新も 403 になること。
     *
     * 出荷のルートが /shipping 配下にあった頃は、/order を拒否しても前方一致に掛からず、
     * 出荷の編集画面を開いて保存できていた。
     */
    public function testShippingRoutesAreDeniedWhenOrderUrlIsDenied(): void
    {
        $Order = $this->createOrder($this->createCustomer());
        $Shipping = $Order->getShippings()->first();

        $Member = $this->createMember();
        $AuthorityRole = new AuthorityRole();
        $AuthorityRole
            ->setDenyUrl('/order')
            ->setAuthority($Member->getAuthority())
            ->setCreator($Member)
            ->setCreateDate(new \DateTime())
            ->setUpdateDate(new \DateTime());
        $this->entityManager->persist($AuthorityRole);
        $this->entityManager->flush();

        $this->loginTo($Member);

        $requests = [
            [Request::METHOD_GET, 'admin_shipping_edit', $Order->getId()],
            [Request::METHOD_POST, 'admin_shipping_edit', $Order->getId()],
            [Request::METHOD_GET, 'admin_shipping_preview_notify_mail', $Shipping->getId()],
            [Request::METHOD_PUT, 'admin_shipping_notify_mail', $Shipping->getId()],
            [Request::METHOD_PUT, 'admin_shipping_update_order_status', $Shipping->getId()],
            [Request::METHOD_PUT, 'admin_shipping_update_tracking_number', $Shipping->getId()],
        ];
        foreach ($requests as [$method, $route, $id]) {
            $this->client->request($method, $this->generateUrl($route, ['id' => $id]));
            $this->assertSame(
                Response::HTTP_FORBIDDEN,
                $this->client->getResponse()->getStatusCode(),
                $method.' '.$route.' は /order の拒否設定で 403 になるべき'
            );
        }
    }
}
