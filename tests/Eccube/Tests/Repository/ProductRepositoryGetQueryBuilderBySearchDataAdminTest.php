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

namespace Eccube\Tests\Repository;

use Doctrine\Common\Collections\ArrayCollection;
use Eccube\Entity\Category;
use Eccube\Entity\Master\ProductStatus;
use Eccube\Entity\Product;
use Eccube\Entity\ProductStock;
use Eccube\Repository\CategoryRepository;
use Eccube\Repository\Master\ProductStatusRepository;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ProductRepository#getQueryBuilderBySearchDataAdmin test cases.
 *
 * @author Kentaro Ohkouchi
 */
final class ProductRepositoryGetQueryBuilderBySearchDataAdminTest extends AbstractProductRepositoryTestCase
{
    protected ?array $Results = null;

    protected ?array $searchData = null;

    protected ?ProductStatusRepository $productStatusRepository = null;

    protected ?CategoryRepository $categoryRepository = null;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->productStatusRepository = $this->entityManager->getRepository(ProductStatus::class);
        $this->categoryRepository = $this->entityManager->getRepository(Category::class);
    }

    public function scenario()
    {
        $this->Results = $this->productRepository->getQueryBuilderBySearchDataForAdmin($this->searchData)
            ->getQuery()
            ->getResult();
    }

    public function testId()
    {
        $Product = $this->productRepository->findOneBy(['name' => '商品-2']);
        $this->assertInstanceOf(Product::class, $Product);
        $id = $Product->getId();

        $this->searchData = [
            'id' => $id,
        ];
        $this->scenario();

        $this->expected = 1;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testCode()
    {
        $Products = $this->productRepository->findAll();
        $Products[0]->setName('りんご');
        foreach ($Products[0]->getProductClasses() as $ProductClass) {
            $ProductClass->setCode('dessert-1');
        }
        $Products[1]->setName('アイス');
        foreach ($Products[1]->getProductClasses() as $ProductClass) {
            $ProductClass->setCode('dessert-2');
        }
        $Products[2]->setName('お鍋');
        foreach ($Products[2]->getProductClasses() as $ProductClass) {
            $ProductClass->setCode('onabe-1');
        }
        $this->entityManager->flush();

        $this->searchData = [
            'id' => 'dessert-',
        ];
        $this->scenario();

        $this->expected = 2;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testName()
    {
        $Products = $this->productRepository->findAll();
        $Products[0]->setName('りんご');
        $Products[1]->setName('アイス');
        $Products[1]->setSearchWord('抹茶');
        $Products[2]->setName('お鍋');
        $Products[2]->setSearchWord('立方体');
        $this->entityManager->flush();

        $this->searchData = [
            'id' => 'お',
        ];
        $this->scenario();

        $this->expected = 1;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testStatus()
    {
        $Product = $this->productRepository->findOneBy(['name' => '商品-1']);
        $ProductStatus = $this->productStatusRepository->find(ProductStatus::DISPLAY_HIDE);
        $this->assertInstanceOf(Product::class, $Product);
        $this->assertInstanceOf(ProductStatus::class, $ProductStatus);
        $Product->setStatus($ProductStatus);
        $this->entityManager->flush();

        $Status = new ArrayCollection([$ProductStatus]);
        $this->searchData = [
            'status' => $Status,
        ];
        $this->scenario();

        $this->expected = 1;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testLinkStatus()
    {
        $Product = $this->productRepository->findOneBy(['name' => '商品-1']);
        $ProductStatus = $this->productStatusRepository->find(ProductStatus::DISPLAY_HIDE);
        $this->assertInstanceOf(Product::class, $Product);
        $this->assertInstanceOf(ProductStatus::class, $ProductStatus);
        $Product->setStatus($ProductStatus);
        $this->entityManager->flush();

        $this->searchData = [
            'link_status' => ProductStatus::DISPLAY_HIDE,
        ];
        $this->scenario();

        $this->expected = 1;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testStockStatus()
    {
        $faker = $this->getFaker();
        // 全商品の在庫を 1 以上にしておく
        $Products = $this->productRepository->findAll();
        foreach ($Products as $Product) {
            foreach ($Product->getProductClasses() as $ProductClass) {
                $ProductClass
                    ->setStockUnlimited(false)
                    ->setStock((string) $faker->numberBetween(1, 999));
            }
        }
        $this->entityManager->flush();

        // 1商品だけ 0 に設定する
        $Product = $this->productRepository->findOneBy(['name' => '商品-1']);
        foreach ($Product->getProductClasses() as $ProductClass) {
            $ProductClass
                ->setStockUnlimited(false)
                ->setStock('0');
        }
        $this->entityManager->flush();

        $this->searchData = [
            'stock' => [ProductStock::OUT_OF_STOCK],
        ];
        $this->scenario();

        $this->expected = 1;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testStockStatusWithUnlimited()
    {
        $this->getFaker();
        // 全商品の在庫をなしにする
        $Products = $this->productRepository->findAll();
        foreach ($Products as $Product) {
            foreach ($Product->getProductClasses() as $ProductClass) {
                $ProductClass
                    ->setStockUnlimited(false)
                    ->setStock('0');
            }
        }
        $this->entityManager->flush();

        // 1商品だけ無制限に設定する
        $Product = $this->productRepository->findOneBy(['name' => '商品-1']);
        foreach ($Product->getProductClasses() as $ProductClass) {
            $ProductClass
                ->setStockUnlimited(true)
                ->setStock('0');
        }
        $this->entityManager->flush();

        $this->searchData = [
            'stock' => [ProductStock::IN_STOCK],
        ];
        $this->scenario();

        $this->expected = 1;
        $this->actual = count($this->Results);
        $this->verify();
    }

    #[DataProvider(methodName: 'dataFormDateProvider')]
    public function testDate(string $formName, string $time, int $expected)
    {
        $this->searchData = [
            $formName => new \DateTime($time),
        ];

        $this->scenario();

        $this->expected = $expected;
        $this->actual = count($this->Results);
        $this->verify();
    }

    /**
     * Data provider date form test.
     *
     * time:
     * - today: 今日の00:00:00
     * - tomorrow: 明日の00:00:00
     * - yesterday: 昨日の00:00:00
     */
    public static function dataFormDateProvider(): \Iterator
    {
        yield ['create_date_start', 'today', 3];
        yield ['create_date_start', 'tomorrow', 0];
        yield ['update_date_start', 'today', 3];
        yield ['update_date_start', 'tomorrow', 0];
        yield ['create_date_end', 'today', 3];
        yield ['create_date_end', 'yesterday', 0];
        yield ['update_date_end', 'today', 3];
        yield ['update_date_end', 'yesterday', 0];
    }

    #[DataProvider(methodName: 'dataFormDateTimeProvider')]
    public function testDateTime(string $formName, string $time, int $expected)
    {
        $this->searchData = [
            $formName => new \DateTime($time),
        ];

        $this->scenario();

        $this->expected = $expected;
        $this->actual = count($this->Results);
        $this->verify();
    }

    /**
     * Data provider datetime form test.
     */
    public static function dataFormDateTimeProvider(): \Iterator
    {
        yield ['create_datetime_start', '- 1 hour', 3];
        yield ['create_datetime_start', '+ 1 hour', 0];
        yield ['update_datetime_start', '- 1 hour', 3];
        yield ['update_datetime_start', '+ 1 hour', 0];
        yield ['create_datetime_end', '+ 1 hour', 3];
        yield ['create_datetime_end', '- 1 hour', 0];
        yield ['update_datetime_end', '+ 1 hour', 3];
        yield ['update_datetime_end', '- 1 hour', 0];
    }

    public function testCategory()
    {
        $Categories = $this->categoryRepository->findAll();
        $this->searchData = [
            'category_id' => $Categories[0],
        ];
        $this->scenario();

        $this->expected = 3;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testCategoryWithOut()
    {
        $Category = new Category();
        $Category
            ->setName('test')
            ->setSortNo(1)
            ->setHierarchy(1)
            ->setCreateDate(new \DateTime())
            ->setUpdateDate(new \DateTime());
        $this->entityManager->persist($Category);
        $this->entityManager->flush();

        $this->searchData = [
            'category_id' => $Category,
        ];
        $this->scenario();

        $this->expected = 0;
        $this->actual = count($this->Results);
        $this->verify();
    }

    public function testProductImage()
    {
        $this->searchData = [];

        $this->scenario();

        $Products = $this->Results;

        foreach ($Products as $Product) {
            $this->expected = [0, 1, 2];
            $this->actual = [];

            $ProductImages = $Product->getProductImage();
            foreach ($ProductImages as $ProductImage) {
                $this->actual[] = $ProductImage->getSortNo();
            }

            $this->verify();
        }
    }

    public function testTagSearch()
    {
        // データの事前準備
        // * 商品1 に タグ 1 を設定
        // * 商品2 に タグ 1, 2 を設定
        $Products = $this->productRepository->findAll();
        $Products[0]->setName('りんご');
        $this->setProductTags($Products[0], [1]);
        $this->setProductTags($Products[1], [1, 2]);
        $this->setProductTags($Products[2], []);
        $this->entityManager->flush();

        // タグ 1 で検索
        $this->searchData = [
            'tag_id' => 1,
        ];
        $this->scenario();
        $this->assertCount(2, $this->Results);

        // タグ 2 で検索
        $this->searchData = [
            'tag_id' => 2,
        ];
        $this->scenario();
        $this->assertCount(1, $this->Results);

        // タグ 3 で検索
        $this->searchData = [
            'tag_id' => 3,
        ];
        $this->scenario();
        $this->assertCount(0, $this->Results);

        // 文字列とのAND検索 → 結果あり
        $this->searchData = [
            'id' => 'りんご',
            'tag_id' => 1,
        ];
        $this->scenario();
        $this->assertCount(1, $this->Results);

        // 文字列とのAND検索 → 結果0件
        $this->searchData = [
            'id' => 'りんご',
            'tag_id' => 2,
        ];
        $this->scenario();
        $this->assertCount(0, $this->Results);
    }

    /**
     * LIKE のワイルドカード (_ と %) を含むキーワードは, その文字そのものとして検索する.
     */
    public function testIdWithLikeWildcard(): void
    {
        $Products = $this->productRepository->findAll();
        $Products[0]->setName('foo_bar');
        $Products[1]->setName('fooXbar');
        $Products[2]->getProductClasses()->first()->setCode('100%-cotton');
        $this->entityManager->flush();

        $this->searchData = ['id' => 'foo_bar'];
        $this->scenario();
        $this->assertSame([$Products[0]], $this->Results);
        $this->assertSame(1, $this->countForAdmin());

        $this->searchData = ['id' => '0%-'];
        $this->scenario();
        $this->assertSame([$Products[2]], $this->Results);
        $this->assertSame(1, $this->countForAdmin());
    }

    /**
     * 非表示の規格の商品コードは一覧の検索にかからないため, 件数にも含めない.
     */
    public function testCountExcludesInvisibleProductClassCode(): void
    {
        $Products = $this->productRepository->findAll();
        $ProductClass = $Products[0]->getProductClasses()->first();
        $ProductClass->setCode('hidden-code');
        $ProductClass->setVisible(false);
        $this->entityManager->flush();

        $this->searchData = ['id' => 'hidden-code'];
        $this->scenario();
        $this->assertSame([], $this->Results);
        $this->assertSame(0, $this->countForAdmin());
    }

    private function countForAdmin(): int
    {
        return $this->productRepository->countBySearchDataForAdmin($this->searchData);
    }
}
