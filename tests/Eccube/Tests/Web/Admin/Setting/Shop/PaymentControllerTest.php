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

namespace Eccube\Tests\Web\Admin\Setting\Shop;

use Eccube\Entity\Payment;
use Eccube\Repository\PaymentRepository;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PaymentControllerTest extends AbstractAdminWebTestCase
{
    protected ?PaymentRepository $paymentRepository = null;

    protected ?string $imageDir = null;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->paymentRepository = $this->entityManager->getRepository(Payment::class);
        $this->imageDir = sys_get_temp_dir().'/'.sha1((string) mt_rand());
        $fs = new Filesystem();
        $fs->mkdir($this->imageDir);
    }

    /**
     * {@inheritdoc}
     */
    protected function tearDown(): void
    {
        $fs = new Filesystem();
        $fs->remove($this->imageDir);
        parent::tearDown();
    }

    public function testRouting()
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_setting_shop_payment'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    public function testRoutingNew()
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_setting_shop_payment_new'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    /**
     * @param $isSuccess
     * @param $expected
     */
    #[DataProvider(methodName: 'dataSubmitProvider')]
    public function testNew($isSuccess, $expected)
    {
        $formData = $this->createFormData();
        if (!$isSuccess) {
            $formData['method'] = '';
        }

        $this->client->request(Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_new'),
            [
                'payment_register' => $formData,
            ]
        );

        $this->expected = $expected;
        $this->actual = $this->client->getResponse()->isRedirection();
        $this->verify();
    }

    public function testRoutingEdit()
    {
        $Payment = $this->paymentRepository->find(1);
        $this->assertInstanceOf(Payment::class, $Payment);
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_setting_shop_payment_edit', ['id' => $Payment->getId()]));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    /**
     * @param $isSuccess
     * @param $expected
     */
    #[DataProvider(methodName: 'dataSubmitProvider')]
    public function testEdit($isSuccess, $expected)
    {
        $formData = $this->createFormData();
        if (!$isSuccess) {
            $formData['method'] = '';
        }

        $Payment = $this->paymentRepository->find(1);

        $this->client->request(Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_edit', ['id' => $Payment->getId()]),
            [
                'payment_register' => $formData,
            ]
        );
        $this->expected = $expected;
        $this->actual = $this->client->getResponse()->isRedirection();
        $this->verify();
    }

    public function testDeleteSuccess()
    {
        $Member = $this->createMember();
        $Payment = new Payment();
        $Payment->setMethod('testDeleteSuccess')
            ->setCharge('0')
            ->setRuleMin('0')
            ->setRuleMax('9999')
            ->setCreator($Member)
            ->setVisible(true);

        $this->entityManager->persist($Payment);
        $this->entityManager->flush();

        $pid = $Payment->getId();
        $this->client->request(Request::METHOD_DELETE,
            $this->generateUrl('admin_setting_shop_payment_delete', ['id' => $pid])
        );

        $this->assertTrue($this->client->getResponse()->isRedirection());

        $Payment = $this->paymentRepository->find($pid);
        $this->assertNotInstanceOf(Payment::class, $Payment);
    }

    public function testDeleteFailNotFound()
    {
        $pid = 9999;
        $this->client->request(
            Request::METHOD_DELETE,
            $this->generateUrl('admin_setting_shop_payment_delete', ['id' => $pid])
        );
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * 存在しない支払方法の編集画面は 404 になる.
     */
    public function testEditFailNotFound(): void
    {
        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_setting_shop_payment_edit', ['id' => 9999])
        );
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * 存在しない支払方法の編集画面へ登録しても, 新しい支払方法は作成されない.
     */
    public function testEditPostFailNotFound(): void
    {
        $before = $this->paymentRepository->count([]);

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_edit', ['id' => 9999]),
            ['payment_register' => $this->createFormData()]
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame($before, $this->paymentRepository->count([]));
    }

    /**
     * アップロード画像が save_image にコピーされているか確認する.
     */
    public function testEditWithImage()
    {
        $path = __DIR__.'/../../../../../../../html/upload';

        $fs = new Filesystem();
        // アップロード画像が存在する場合は削除しておく
        $fs->remove($path.'/temp_image/new_image.png');
        $fs->remove($path.'/save_image/new_image.png');

        $fs->copy(
            $path.'/save_image/sand-1.png',
            $path.'/temp_image/new_image.png'
        );

        $formData = $this->createFormData();
        $formData['payment_image'] = 'new_image.png';
        $Payment = $this->paymentRepository->find(1);
        $this->assertInstanceOf(Payment::class, $Payment);

        $this->client->request(Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_edit', ['id' => $Payment->getId()]),
            [
                'payment_register' => $formData,
            ]
        );

        $this->expected = true;
        $this->actual = $this->client->getResponse()->isRedirection();
        $this->verify();

        $this->assertFileExists($path.'/save_image/new_image.png', 'temp_image の画像が save_imageにコピーされている');
        $fs->remove($path.'/temp_image/new_image.png');
        $fs->remove($path.'/save_image/new_image.png');
    }

    /**
     * アップロード画像に相対パスが指定された場合は save_image にコピーされない.
     */
    public function testEditWithImageFailure()
    {
        $path = __DIR__.'/../../../../../../../html/upload';

        $fs = new Filesystem();
        // アップロード画像が存在する場合は削除しておく
        $fs->remove($path.'/temp_image/new_image.png');
        $fs->remove($path.'/save_image/new_image.png');

        $fs->copy(
            $path.'/save_image/sand-1.png',
            $path.'/temp_image/new_image.png'
        );

        $formData = $this->createFormData();
        $formData['payment_image'] = '../temp_image/new_image.png';
        $Payment = $this->paymentRepository->find(1);
        $this->assertInstanceOf(Payment::class, $Payment);

        $this->client->request(Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_edit', ['id' => $Payment->getId()]),
            [
                'payment_register' => $formData,
            ]
        );

        $this->expected = true;
        $this->actual = $this->client->getResponse()->isRedirection();
        $this->verify();

        $this->assertFileDoesNotExist($path.'/save_image/new_image.png', 'temp_image の画像が save_imageにコピーされない');
        $fs->remove($path.'/temp_image/new_image.png');
        $fs->remove($path.'/save_image/new_image.png');
    }

    public function testMoveSortNo()
    {
        /** @var Payment[] $Payments */
        $Payments = $this->paymentRepository->findBy([], ['sort_no' => 'DESC']);

        $this->expected = [];
        foreach ($Payments as $Payment) {
            $this->expected[$Payment->getId()] = $Payment->getSortNo();
        }
        $firstKey = array_key_first($this->expected);
        $lastKey = array_key_last($this->expected);

        $tmp = $this->expected[$firstKey];
        $this->expected[$firstKey] = $this->expected[$lastKey];
        $this->expected[$lastKey] = $tmp;

        $this->client->request(Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_sort_no_move'),
            $this->expected,
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest']
        );

        $Payments = $this->paymentRepository->findBy([], ['sort_no' => 'DESC']);
        $this->actual = [];
        foreach ($Payments as $Payment) {
            $this->entityManager->refresh($Payment); // Refresh しないとリクエストの値(string)が入ってしまう
            $this->actual[$Payment->getId()] = $Payment->getSortNo();
        }
        sort($this->expected);
        sort($this->actual);

        $this->verify();
    }

    public function createFormData()
    {
        $charge = 10000;
        if (mt_rand(0, 1)) {
            $charge = number_format($charge);
        }

        $rule_max = 10000;
        if (mt_rand(0, 1)) {
            $rule_max = number_format($rule_max);
        }

        return [
            '_token' => 'dummy',
            'method' => 'Test',
            'charge' => $charge,
            'rule_min' => '100',
            'rule_max' => $rule_max,
            'payment_image' => 'abc.png',
            'payment_image_file' => 'abc.png',
            'visible' => true,
            'fixed' => true,
        ];
    }

    public static function dataSubmitProvider(): \Iterator
    {
        yield [false, false];
        yield [true, true];
    }

    //    TO DO : implement

    /**
     * ID・表示順が整数でない場合は 400 にする.
     *
     * @param array<mixed> $sortNos
     */
    #[DataProvider(methodName: 'provideInvalidSortNos')]
    public function testMoveSortNoWithInvalidValue(array $sortNos): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_sort_no_move'),
            $sortNos,
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest']
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return \Iterator<string, array{array<mixed>}>
     */
    public static function provideInvalidSortNos(): \Iterator
    {
        yield 'alpha id' => [['abc' => '1']];
        yield 'out of range id' => [['2147483648' => '1']];
        yield 'alpha sort_no' => [['1' => 'abc']];
        yield 'array sort_no' => [['1' => ['1']]];
    }

    /**
     * 存在しない ID は無視する.
     */
    public function testMoveSortNoWithNotFoundId(): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_sort_no_move'),
            ['2147483647' => '1'],
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest']
        );

        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    /**
     * ディレクトリを指す値を送っても、一時画像のディレクトリを移動しない.
     */
    #[DataProvider(methodName: 'provideDirectoryPaymentImage')]
    public function testEditWithDirectoryPaymentImage(string $paymentImage): void
    {
        $formData = $this->createFormData();
        $formData['payment_image'] = $paymentImage;
        $Payment = $this->paymentRepository->find(1);
        $this->assertInstanceOf(Payment::class, $Payment);

        $this->client->request(Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_edit', ['id' => $Payment->getId()]),
            ['payment_register' => $formData]
        );

        $this->assertTrue($this->client->getResponse()->isRedirection());
        $this->assertDirectoryExists(__DIR__.'/../../../../../../../html/upload/temp_image');
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function provideDirectoryPaymentImage(): \Iterator
    {
        yield 'root' => ['/'];
        yield 'current' => ['.'];
    }

    /**
     * sort_no は smallint のため、範囲外の表示順は 400 にする.
     */
    public function testMoveSortNoWithOutOfRangeSortNo(): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_setting_shop_payment_sort_no_move'),
            ['1' => '32768'],
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest']
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * null バイトや .. を含む画像名は 404 にする.
     */
    #[DataProvider(methodName: 'provideInvalidImageSource')]
    public function testImageLoadWithInvalidSource(string $source): void
    {
        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_payment_image_load', ['source' => $source]),
            [],
            [],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest']
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function provideInvalidImageSource(): \Iterator
    {
        yield 'null byte' => ["sand-1.png\0.png"];
        yield 'parent directory' => ['../save_image/sand-1.png'];
    }
}
