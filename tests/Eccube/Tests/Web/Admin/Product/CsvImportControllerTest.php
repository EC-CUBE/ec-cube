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

namespace Eccube\Tests\Web\Admin\Product;

use Eccube\Entity\BaseInfo;
use Eccube\Entity\Category;
use Eccube\Entity\Product;
use Eccube\Entity\ProductCategory;
use Eccube\Entity\ProductClass;
use Eccube\Entity\ProductImage;
use Eccube\Repository\CategoryRepository;
use Eccube\Repository\ProductRepository;
use Eccube\Tests\Fixture\Generator;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use Eccube\Util\StringUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CsvImportControllerTest extends AbstractAdminWebTestCase
{
    protected ?ProductRepository $productRepo = null;
    protected ?CategoryRepository $categoryRepo = null;
    protected $filepath;

    private $categoriesIdList = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->productRepo = $this->entityManager->getRepository(Product::class);
        $this->categoryRepo = $this->entityManager->getRepository(Category::class);
        // インポート処理で削除されてしまうのでコピーしておく.
        // コピー先を __DIR__ にするとリポジトリ内にテスト成果物が残るため, 一時ディレクトリを使う.
        $this->filepath = sys_get_temp_dir().'/products.csv';
        copy(__DIR__.'/../../../../../Fixtures/products.csv', $this->filepath);
        $fs = new Filesystem();
        $fs->mkdir($this->eccubeConfig['eccube_csv_temp_realdir']);
        $fs->remove($this->getCsvTempFiles());
    }

    protected function tearDown(): void
    {
        if (file_exists($this->filepath)) {
            unlink($this->filepath);
        }
        $fs = new Filesystem();
        $fs->remove($this->getCsvTempFiles());
        parent::tearDown();
    }

    /**
     * CSVを生成するための配列を返す.
     *
     * @param bool $has_header ヘッダ行を含める場合 true
     *
     * @return array CSVを生成するための配列
     *
     * @see CsvImportController::getProductCsvHeader()
     */
    public function createCsvAsArray(bool $has_header = true): array
    {
        $faker = $this->getFaker();

        $price01 = $faker->randomNumber(5);
        if (mt_rand(0, 1)) {
            $price01 = number_format($price01);
        }

        $price02 = $faker->randomNumber(5);
        if (mt_rand(0, 1)) {
            $price02 = number_format($price02);
        }

        $csv = [
            '商品ID' => null,
            '公開ステータス(ID)' => 1,
            '商品名' => '商品名'.$faker->word().'商品名',
            'ショップ用メモ欄' => 'ショップ用メモ欄'.$faker->paragraph.'ショップ用メモ欄',
            '商品説明(一覧)' => '商品説明(一覧)'.$faker->paragraph.'商品説明(一覧)',
            '商品説明(詳細)' => '商品説明(詳細)'.$faker->realText().'商品説明(詳細)',
            '検索ワード' => '検索ワード'.$faker->word().'検索ワード',
            'フリーエリア' => 'フリーエリア'.$faker->paragraph.'フリーエリア',
            '商品削除フラグ' => 0,
            '商品画像' => $faker->word().'.jpg,'.$faker->word().'.jpg',
            '商品カテゴリ(ID)' => '5,6',
            'タグ(ID)' => '1,2',
            '販売種別(ID)' => 1,
            '規格分類1(ID)' => 3,
            '規格分類2(ID)' => 6,
            '発送日目安(ID)' => 1,
            '商品コード' => $faker->word(),
            '在庫数' => 100,
            '在庫数無制限フラグ' => 0,
            '販売制限数' => null,
            '通常価格' => $price01,
            '販売価格' => $price02,
            '送料' => 0,
            '税率' => 0,
        ];
        $result = [];
        if ($has_header) {
            $result[] = array_keys($csv);
        }
        $result[] = array_values($csv);

        return $result;
    }

    /**
     * 引数の配列から CSV を生成し, リソースを返す.
     */
    public function createCsvFromArray(array $csv, mixed $filename = 'products.csv')
    {
        $dir = sys_get_temp_dir();
        $filepath = $dir.'/'.$filename;
        $fp = fopen($filepath, 'w');
        if ($fp !== false) {
            foreach ($csv as $row) {
                fputcsv($fp, $row, ',', '"', '\\');
            }
        } else {
            throw new \Exception('create error!');
        }
        fclose($fp);

        return $filepath;
    }

    public function testCsvProduct()
    {
        // 3商品生成
        $csv = $this->createCsvAsArray();
        $csv = array_merge($csv, $this->createCsvAsArray(false));

        // 規格1のみの商品
        $csvClass1Only = $this->createCsvAsArray(false);
        $csvClass1Only[0][14] = null; // 規格分類2(ID)
        $csvClass1Only[0][16] = 'class1-only'; // 商品コード
        $csv = array_merge($csv, $csvClass1Only);

        $this->filepath = $this->createCsvFromArray($csv);

        $crawler = $this->scenario();

        $Products = $this->productRepo->findAll();

        $this->expected = 5;    // 3商品 + 既存2商品
        $this->actual = count($Products);
        $this->verify();

        // ProductCategoryTest
        // カテゴリーIDs
        foreach ($csv as $csvRow) {
            $csvCat[md5((string) $csvRow[2])] = $csvRow[10];
        }
        foreach ($Products as $Product) {
            $nameHash = md5((string) $Product->getName());
            if (!isset($csvCat[$nameHash])) {
                continue;
            }
            // expected categories is
            $expectedIds = $this->getExpectedCategoriesIdList($csvCat[$nameHash]);
            $actualIds = [];
            /** @var Product $Product */
            foreach ($Product->getProductCategories() as $ProductCategory) {
                /* @var ProductCategory $ProductCategory */
                $actualIds[$ProductCategory->getCategoryId()] = $ProductCategory->getCategoryId();
                $this->expected = $expectedIds[$ProductCategory->getCategoryId()];
                $this->actual = $ProductCategory->getCategoryId();
                $this->verify();
            }
            foreach ($expectedIds as $catId) {
                $this->expected = $catId;
                $this->actual = $actualIds[$catId];
                $this->verify();
            }
        }

        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );

        // 規格1のみ商品の確認
        // dtb_product_class.del_flg = 1 の確認をしたいので PDO で取得
        $sql = "SELECT * FROM dtb_product_class WHERE product_code = 'class1-only' ORDER BY visible ASC";
        $result = $this->entityManager->getConnection()->executeQuery($sql)->fetchAllAssociative();

        $this->expected = 2;
        $this->actual = count($result);
        $this->verify('取得できるのは2行');

        $this->expected = null;
        $this->actual = $result[0]['class_category_id1'];
        $this->verify('class_category_id1 は null');

        $this->expected = null;
        $this->actual = $result[0]['class_category_id2'];
        $this->verify('class_category_id2 は null');

        // del_flg = 0 の行の確認
        $this->expected = true;
        $this->actual = (bool) $result[1]['visible']; // SQLite3, MySQL だと 1 になるためキャストする
        $this->verify('result[1] は visible = 1');

        $this->expected = 3;
        $this->actual = $result[1]['class_category_id1'];
        $this->verify('class_category_id1 は 3');

        $this->expected = null;
        $this->actual = $result[1]['class_category_id2'];
        $this->verify('class_category_id2 は null');
    }

    public function testCsvImportWithExistsProducts()
    {
        $crawler = $this->scenario();

        $Products = $this->productRepo->findAll();

        $this->expected = 12;
        $this->actual = count($Products);
        $this->verify();

        $newCount = 0;
        /** @var Product $Product */
        foreach ($Products as $Product) {
            $ProductClasses = $Product->getProductClasses();
            foreach ($ProductClasses as $ProductClass) {
                if (preg_match('/fork-0[0-9]-new/', $ProductClass->getCode() ?? '')) {
                    $newCount++;
                }
            }

            // categories
            $dateTimeNow = new \DateTime('-20 minutes');
            // check only new records
            if ($Product->getUpdateDate() > $dateTimeNow) {
                $expectedCategoryIds = [];
                $actualCategoryIds = [];
                foreach ($Product->getProductCategories() as $ProductCategory) {
                    $expectedCategoryIds[$ProductCategory->getCategoryId()] = $ProductCategory->getCategoryId();
                    $actualCategoryIds[$ProductCategory->getCategoryId()] = $ProductCategory->getCategoryId();
                    foreach ($this->getParentsCategoriesId($ProductCategory->getCategoryId()) as $catId) {
                        $expectedCategoryIds[$catId] = $catId;
                    }
                }
                foreach ($expectedCategoryIds as $catId) {
                    $this->expected = $catId;
                    $this->actual = $actualCategoryIds[$catId];
                    $this->verify();
                }
            }
        }

        $this->expected = 3;
        $this->actual = $newCount;
        $this->verify('fork-0[0-9]-new に商品コードを変更したのは '.$this->expected.'商品規格');

        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );
    }

    /**
     * 既存の規格なし商品に商品規格を追加する.
     */
    public function testCsvImportWithExistsProductsAddProductClass()
    {
        // 商品生成
        $csv = $this->createCsvAsArray();
        $csv[1][0] = 2;                        // 商品ID = 2 に規格を追加する
        $csv[1][16] = 'add-class';             // 商品コード

        $this->filepath = $this->createCsvFromArray($csv);

        $crawler = $this->scenario();

        $Products = $this->productRepo->findAll();

        $this->expected = 2;    // 既存2商品
        $this->actual = count($Products);
        $this->verify();

        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );

        // 規格1のみ商品の確認
        // dtb_product_class.del_flg = 1 の確認をしたいので PDO で取得
        $sql = 'SELECT * FROM dtb_product_class WHERE product_id = 2 ORDER BY visible ASC';
        $result = $this->entityManager->getConnection()->executeQuery($sql)->fetchAllAssociative();

        $this->expected = 2;
        $this->actual = count($result);
        $this->verify('取得できるのは2行');

        $this->expected = false;
        $this->actual = (bool) $result[0]['visible'];
        $this->verify('result[0] は visible = false');

        $this->expected = null;
        $this->actual = $result[0]['class_category_id1'];
        $this->verify('class_category_id1 は null');

        $this->expected = null;
        $this->actual = $result[0]['class_category_id2'];
        $this->verify('class_category_id2 は null');

        // del_flg = 0 の行の確認
        $this->expected = true;
        $this->actual = (bool) $result[1]['visible']; // SQLite3, MySQL だと 1 になるためキャストする
        $this->verify('result[1] は visible = true');

        $this->expected = 3;
        $this->actual = $result[1]['class_category_id1'];
        $this->verify('class_category_id1 は 3');

        $this->expected = 6;
        $this->actual = $result[1]['class_category_id2'];
        $this->verify('class_category_id2 は 6');

        // ProductCategoryTest
        // カテゴリーIDs
        foreach ($csv as $csvRow) {
            $csvCat[md5((string) $csvRow[2])] = $csvRow[10];
        }
        /** @var Product $Product */
        foreach ($Products as $Product) {
            $nameHash = md5($Product->getName());
            if (!isset($csvCat[$nameHash])) {
                continue;
            }
            // expected categories is
            $expectedIds = $this->getExpectedCategoriesIdList($csvCat[$nameHash]);
            $actualIds = [];
            /** @var ProductCategory $ProductCategory */
            foreach ($Product->getProductCategories() as $ProductCategory) {
                $actualIds[$ProductCategory->getCategoryId()] = $ProductCategory->getCategoryId();
                $this->expected = $expectedIds[$ProductCategory->getCategoryId()];
                $this->actual = $ProductCategory->getCategoryId();
                $this->verify();
            }
            foreach ($expectedIds as $catId) {
                $this->expected = $catId;
                $this->actual = $actualIds[$catId];
                $this->verify();
            }
        }
    }

    public function testCsvTemplateWithProduct(): void
    {
        $this->assertCsvTemplate('product', 'product.csv', [
            '商品ID',
            '公開ステータス(ID)',
            '商品名',
            'ショップ用メモ欄',
            '商品説明(一覧)',
            '商品説明(詳細)',
            '検索ワード',
            'フリーエリア',
            '受注管理用メモ',
            '商品削除フラグ',
            '商品画像',
            '商品カテゴリ(ID)',
            'タグ(ID)',
            '販売種別(ID)',
            '規格分類1(ID)',
            '規格分類2(ID)',
            '発送日目安(ID)',
            '商品コード',
            '在庫数',
            '在庫数無制限フラグ',
            '販売制限数',
            '通常価格',
            '販売価格',
            '送料',
            '税率',
            '商品規格表示フラグ',
        ]);
    }

    /**
     * 省略可能なカラムが省略されている際に更新されないことを確認する
     */
    public function testCsvImportWithExistsProductsExceptOptionalColumns()
    {
        $Products = $this->productRepo->findAll();
        $beforeProduct = $this->productRepo->findOneBy([], ['id' => 'ASC']);
        $csv = [[
            '商品ID',
            '公開ステータス(ID)',
            '商品名',
            '販売種別(ID)',
            '規格分類1(ID)',
            '規格分類2(ID)',
            '発送日目安(ID)',
            '商品コード',
            '在庫数',
            '在庫数無制限フラグ',
            '販売制限数',
            '通常価格',
            '販売価格',
            '送料',
        ]];
        foreach ($Products as $Product) {
            foreach ($Product->getProductClasses() as $ProductClass) {
                $csv[] = [
                    $Product->getId(),
                    $Product->getStatus()->getId(),
                    $Product->getName(),
                    $ProductClass->getSaleType()->getId(),
                    $ProductClass->getClassCategory1() == null ? null : $ProductClass->getClassCategory1()->getId(),
                    $ProductClass->getClassCategory2() == null ? null : $ProductClass->getClassCategory2()->getId(),
                    $ProductClass->getDeliveryDuration() == null ? null : $ProductClass->getDeliveryDuration()->getId(),
                    $ProductClass->getCode(),
                    $ProductClass->getStock(),
                    $ProductClass->isStockUnlimited(),
                    $ProductClass->getSaleLimit(),
                    (int) $ProductClass->getPrice01(),
                    (int) $ProductClass->getPrice02(),
                    $ProductClass->getDeliveryFee(),
                ];
            }
        }
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();
        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );
        $afterProduct = $this->productRepo->findOneBy([], ['id' => 'ASC']);
        $this->assertEquals($beforeProduct->getDescriptionDetail(), $afterProduct->getDescriptionDetail());
    }

    /**
     * 既存商品の更新時, カンマ区切りの在庫数が数値として保存されることを確認する.
     */
    public function testCsvImportWithExistsProductsStockWithComma(): void
    {
        $Product = $this->createProduct('カンマ在庫商品', 1);
        /** @var ProductClass $ProductClass */
        $ProductClass = $Product->getProductClasses()->first();

        $csv = [[
            '商品ID',
            '公開ステータス(ID)',
            '商品名',
            '販売種別(ID)',
            '規格分類1(ID)',
            '規格分類2(ID)',
            '発送日目安(ID)',
            '商品コード',
            '在庫数',
            '在庫数無制限フラグ',
            '販売制限数',
            '通常価格',
            '販売価格',
            '送料',
        ]];
        $csv[] = [
            $Product->getId(),
            $Product->getStatus()->getId(),
            $Product->getName(),
            $ProductClass->getSaleType()->getId(),
            $ProductClass->getClassCategory1() == null ? null : $ProductClass->getClassCategory1()->getId(),
            $ProductClass->getClassCategory2() == null ? null : $ProductClass->getClassCategory2()->getId(),
            $ProductClass->getDeliveryDuration() == null ? null : $ProductClass->getDeliveryDuration()->getId(),
            $ProductClass->getCode(),
            '1,000',
            0,
            $ProductClass->getSaleLimit(),
            (int) $ProductClass->getPrice01(),
            (int) $ProductClass->getPrice02(),
            $ProductClass->getDeliveryFee(),
        ];

        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );

        $this->entityManager->refresh($ProductClass);
        $this->entityManager->refresh($ProductClass->getProductStock());

        $this->expected = 1000;
        $this->actual = (int) $ProductClass->getStock();
        $this->verify('カンマ区切りの在庫数は数値として保存される');

        $this->expected = 1000;
        $this->actual = (int) $ProductClass->getProductStock()->getStock();
        $this->verify('在庫テーブルにも数値として反映される');
    }

    /**
     * CSV で新規登録した規格の在庫数が ProductStock に保存されることを確認する.
     *
     * 在庫数は ProductStock に委譲されるため, 規格の作成時に ProductStock を差し替えると入力値が失われる.
     */
    public function testCsvImportNewProductClassKeepsStock(): void
    {
        $productName = 'csv-new-stock-'.StringUtil::random(8);
        $csv = [[
            '商品ID',
            '公開ステータス(ID)',
            '商品名',
            '販売種別(ID)',
            '規格分類1(ID)',
            '規格分類2(ID)',
            '発送日目安(ID)',
            '商品コード',
            '在庫数',
            '在庫数無制限フラグ',
            '販売制限数',
            '通常価格',
            '販売価格',
            '送料',
        ], [
            null, 1, $productName, 1, null, null, null, 'csv-new-stock', 50, 0, null, 1000, 900, null,
        ]];

        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );

        $this->entityManager->clear();
        $Product = $this->productRepo->findOneBy(['name' => $productName]);
        $this->assertInstanceOf(Product::class, $Product);
        $ProductClass = $Product->getProductClasses()->first();

        $this->assertSame('50', $ProductClass->getStock());
        $this->assertTrue($ProductClass->isInStock());
        $this->assertSame(1, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM dtb_product_stock WHERE product_class_id = ?',
            [$ProductClass->getId()]
        ));
    }

    /**
     * CSV で規格ありの商品を新規登録したとき, 各規格の在庫の行が 1 行ずつ作成されることを確認する.
     *
     * 規格ありの行は規格なしの規格を clone して作るため, ProductClass::__clone() で複製した
     * ProductStock が重複して保存されないことを検証する.
     */
    public function testCsvImportNewProductWithClassCategoriesKeepsSingleStock(): void
    {
        $productName = 'csv-new-class-stock-'.StringUtil::random(8);
        $header = [
            '商品ID',
            '公開ステータス(ID)',
            '商品名',
            '販売種別(ID)',
            '規格分類1(ID)',
            '規格分類2(ID)',
            '発送日目安(ID)',
            '商品コード',
            '在庫数',
            '在庫数無制限フラグ',
            '販売制限数',
            '通常価格',
            '販売価格',
            '送料',
        ];
        $csv = [
            $header,
            [null, 1, $productName, 1, 1, 4, null, 'csv-new-class-stock-1', 10, 0, null, 1000, 900, null],
        ];

        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );

        $this->entityManager->clear();
        $Product = $this->productRepo->findOneBy(['name' => $productName]);
        $this->assertInstanceOf(Product::class, $Product);

        $conn = $this->entityManager->getConnection();
        $ProductClasses = $Product->getProductClasses();
        $this->assertGreaterThanOrEqual(2, count($ProductClasses));
        foreach ($ProductClasses as $ProductClass) {
            $this->assertSame(1, (int) $conn->fetchOne(
                'SELECT COUNT(*) FROM dtb_product_stock WHERE product_class_id = ?',
                [$ProductClass->getId()]
            ), sprintf('規格 %d の在庫の行は 1 行', $ProductClass->getId()));
        }
        $this->assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM dtb_product_stock WHERE product_class_id IS NULL'));
    }

    // ======================================================================
    // CATEGORY Import Test
    // ======================================================================

    /**
     * Import csv test
     */
    public function testCsvCategory()
    {
        $this->filepath = sys_get_temp_dir().'/categories.csv';
        copy(__DIR__.'/../../../../../Fixtures/categories.csv', $this->filepath); // 削除されてしまうのでコピーしておく

        $crawler = $this->scenario('admin_product_category_csv_import', 'categories.csv');

        $Categories = $this->categoryRepo->findAll();

        $this->expected = 6;
        $this->actual = count($Categories);
        $this->verify();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());
    }

    /**
     * Import new csv test
     */
    public function testCsvCategoryWithNew()
    {
        $this->filepath = sys_get_temp_dir().'/categories.csv';
        copy(__DIR__.'/../../../../../Fixtures/categories.csv', $this->filepath);
        $csv = [
            ['カテゴリID', 'カテゴリ名', '親カテゴリID', 'カテゴリ削除フラグ'],
            ['', '新カテゴリ', '', ''],
        ];
        $this->filepath = $this->createCsvFromArray($csv, 'categories.csv');

        $crawler = $this->scenario('admin_product_category_csv_import', 'categories.csv');

        $Categories = $this->categoryRepo->findBy(['name' => '新カテゴリ']);

        $this->expected = 1;
        $this->actual = count($Categories);
        $this->verify();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());
    }

    /**
     * Import only exist category name.
     */
    public function testCsvCategoryWithOnlyCategoryName()
    {
        $this->filepath = sys_get_temp_dir().'/categories.csv';
        copy(__DIR__.'/../../../../../Fixtures/categories.csv', $this->filepath); // 削除されてしまうのでコピーしておく

        $csv = [
            ['カテゴリ名'],
            ['新カテゴリ'],
        ];
        $this->filepath = $this->createCsvFromArray($csv, 'categories.csv');

        $crawler = $this->scenario('admin_product_category_csv_import', 'categories.csv');

        $Categories = $this->categoryRepo->findBy(['name' => '新カテゴリ']);

        $this->expected = 1;
        $this->actual = count($Categories);
        $this->verify();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());
    }

    /**
     * Category name is null
     */
    public function testCsvCategoryWithCategoryNameIsNull()
    {
        $this->filepath = sys_get_temp_dir().'/categories.csv';
        copy(__DIR__.'/../../../../../Fixtures/categories.csv', $this->filepath); // 削除されてしまうのでコピーしておく

        $categories = $this->categoryRepo->findAll();
        $this->expected = count($categories);

        $csv = [
            ['カテゴリID', 'カテゴリ名'],
            [null, null],
        ];
        $this->filepath = $this->createCsvFromArray($csv, 'categories.csv');

        $crawler = $this->scenario('admin_product_category_csv_import', 'categories.csv');

        $arrCategory = $this->categoryRepo->findAll();
        $this->actual = count($arrCategory);
        $this->verify();

        $this->assertMatchesRegularExpression('/2行目のカテゴリ名が設定されていません。/u', $crawler->filter('#upload-form > div:nth-child(4)')->text());
    }

    /**
     * Import do not exist category name column.
     */
    public function testCsvCategoryWithoutCategoryNameColumn()
    {
        $this->filepath = sys_get_temp_dir().'/categories.csv';
        copy(__DIR__.'/../../../../../Fixtures/categories.csv', $this->filepath); // 削除されてしまうのでコピーしておく

        $categories = $this->categoryRepo->findAll();
        $this->expected = count($categories);

        $csv = [
            ['カテゴリID'],
            [''],
        ];
        $this->filepath = $this->createCsvFromArray($csv, 'categories.csv');

        $crawler = $this->scenario('admin_product_category_csv_import', 'categories.csv');

        $arrCategory = $this->categoryRepo->findAll();
        $this->actual = count($arrCategory);
        $this->verify();

        $this->assertMatchesRegularExpression('/CSVのフォーマットが一致しません/u', $crawler->filter('#upload-form > div:nth-child(4)')->text());
    }

    /**
     * Testing the column was mixed.
     */
    public function testCsvCategoryWithColumnSorted()
    {
        $this->filepath = sys_get_temp_dir().'/categories.csv';
        copy(__DIR__.'/../../../../../Fixtures/categories.csv', $this->filepath); // 削除されてしまうのでコピーしておく
        /* @var Generator $faker */
        $this->getFaker();
        $categoryName = 'CategoryNameTest';
        $csv = [
            ['カテゴリ名', 'カテゴリID'],
            [$categoryName, ''],
        ];
        $this->filepath = $this->createCsvFromArray($csv, 'categories.csv');

        $crawler = $this->scenario('admin_product_category_csv_import', 'categories.csv');

        $arrCategory = $this->categoryRepo->findBy(['name' => $categoryName]);
        $this->actual = count($arrCategory);
        $this->expected = 1;
        $this->verify();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());
    }

    // ======================================================================
    //    CSV export template test
    // ======================================================================

    public function testCsvTemplateWithCategory(): void
    {
        $this->assertCsvTemplate('category', 'category.csv', [
            'カテゴリID',
            'カテゴリ名',
            '親カテゴリID',
            'カテゴリ削除フラグ',
        ]);
    }

    /**
     * CSV 雛形ダウンロードのヘッダ行を検証する.
     *
     * 雛形は eccube_csv_export_encoding (既定は SJIS-win) へ変換して出力されるため,
     * 出力を UTF-8 へ復号してから列名の配列として比較する.
     * バイト列のまま比較しないのは, SJIS では 2 バイト目に 0x5C (fputcsv のエスケープ文字) を
     * 含む文字 (例: 「表」= 0x95 0x5C) があり, その列だけが引用符で囲まれるため.
     *
     * @param string[] $expectedColumns UTF-8 の期待列名
     */
    private function assertCsvTemplate(string $type, string $filename, array $expectedColumns): void
    {
        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_product_csv_template', ['type' => $type])
        );

        $Response = $this->client->getResponse();
        $this->assertTrue($Response->isSuccessful());
        $this->assertInstanceOf(StreamedResponse::class, $Response);
        $this->assertSame('application/octet-stream', $Response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename='.$filename, $Response->headers->get('Content-Disposition'));

        $encoding = $this->eccubeConfig['eccube_csv_export_encoding'];
        $content = $this->client->getInternalResponse()->getContent();
        $this->assertTrue(
            mb_check_encoding($content, $encoding),
            sprintf('CSV 雛形は %s で出力される', $encoding)
        );

        $decoded = rtrim(mb_convert_encoding($content, 'UTF-8', $encoding), "\n");

        $this->assertSame(
            $expectedColumns,
            str_getcsv($decoded, $this->eccubeConfig['eccube_csv_export_separator'], '"', '\\')
        );
    }

    // ======================================================================
    //    CSV import product test
    // ======================================================================

    /**
     * Check the imported products with csv column is missed
     */
    public function testImportProductWithColumnIsMissed()
    {
        $Products = $this->productRepo->findAll();
        $this->expected = count($Products) + 1;
        // csv missing id column
        $csv = $this->createCsvAsArray();
        unset($csv[0][0]);
        unset($csv[1][0]);
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();
        $Products = $this->productRepo->findAll();
        $this->actual = count($Products);
        $this->verify();
        // ProductCategoryTest
        // カテゴリーIDs
        foreach ($csv as $csvRow) {
            $csvCat[md5((string) $csvRow[2])] = $csvRow[10];
        }
        foreach ($Products as $Product) {
            $nameHash = md5((string) $Product->getName());
            if (!isset($csvCat[$nameHash])) {
                continue;
            }
            // expected categories is
            $expectedIds = $this->getExpectedCategoriesIdList($csvCat[$nameHash]);
            $actualIds = [];
            /** @var Product $Product */
            foreach ($Product->getProductCategories() as $ProductCategory) {
                /* @var ProductCategory $ProductCategory */
                $actualIds[$ProductCategory->getCategoryId()] = $ProductCategory->getCategoryId();
                $this->expected = $expectedIds[$ProductCategory->getCategoryId()];
                $this->actual = $ProductCategory->getCategoryId();
                $this->verify();
            }
            foreach ($expectedIds as $catId) {
                $this->expected = $catId;
                $this->actual = $actualIds[$catId];
                $this->verify();
            }
        }
        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());
    }

    /**
     * Imported products tested with just the column is required.
     */
    public function testImportProductWithColumnIsRequiredOnly()
    {
        $Products = $this->productRepo->findAll();
        $this->expected = count($Products) + 1;
        $faker = $this->getFaker();
        // 1 product case stock_unlimited = true
        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格'];
        $csv[] = [1,  '商品名'.$faker->word().'商品名', 1, 1, $faker->randomNumber(5)];
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $Products = $this->productRepo->findAll();
        $this->actual = count($Products);
        $this->verify();
        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());

        // 2 case no stock_unlimited
        $this->expected = count($Products) + 1;
        // 1 product case stock_unlimited = true
        $csv = [];
        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数', '販売価格'];
        $csv[] = [1,  '商品名'.$faker->word().'商品名', 1, 1, $faker->randomNumber(5)];
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $Products = $this->productRepo->findAll();
        $this->actual = count($Products);
        $this->verify();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());
    }

    /**
     * Imported product ID is incorrect.
     *
     * @param $id
     * @param $expectedMessage
     */
    #[DataProvider(methodName: 'dataProductIdProvider')]
    public function testImportProductWithIdIsWrong($id, $expectedMessage)
    {
        $Products = $this->productRepo->findAll();
        $this->expected = count($Products);
        // 1 product
        $csv = $this->createCsvAsArray();
        $csv[1][0] = $id;
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $Products = $this->productRepo->findAll();
        $this->actual = count($Products);
        $this->verify();
        $this->assertMatchesRegularExpression("/$expectedMessage/u", $crawler->filter('form#upload-form')->text());
    }

    /**
     * Imported product status flg is incorrect.
     *
     * @param $status
     * @param $expectedMessage
     */
    #[DataProvider(methodName: 'dataStatusProvider')]
    public function testImportProductWithPublicIdIsIncorrect($status, $expectedMessage)
    {
        $faker = $this->getFaker();
        // 1 product
        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格'];
        $csv[] = [$status, '商品名'.$faker->word().'商品名', 1, 1, $faker->randomNumber(5)];
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $this->assertMatchesRegularExpression("/$expectedMessage/u", $crawler->filter('form#upload-form')->text());
    }

    /**
     * @see https://github.com/EC-CUBE/ec-cube/pull/4177
     *
     * @param mixed $optionDeliveryFee
     * @param mixed $expected
     */
    #[DataProvider(methodName: 'dataDeliveryFeeProvider')]
    public function testImportDeliveryFee($optionDeliveryFee, $expected)
    {
        /** @var BaseInfo $BaseInfo */
        $BaseInfo = $this->entityManager->find(BaseInfo::class, 1);
        $BaseInfo->setOptionProductDeliveryFee($optionDeliveryFee);
        $this->entityManager->flush($BaseInfo);
        $this->entityManager->clear();

        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格', '送料'];
        $csv[] = [1, '送料更新用', 1, 1, 1, 5000];
        $this->filepath = $this->createCsvFromArray($csv);

        $crawler = $this->scenario();
        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());

        $Product = $this->productRepo->findOneBy(['name' => '送料更新用']);
        $this->assertInstanceOf(Product::class, $Product);
        $ProductClass = $Product->getProductClasses()[0];
        $this->expected = $expected;
        $this->actual = $ProductClass->getDeliveryFee();
        $this->verify();
    }

    public static function dataDeliveryFeeProvider(): \Iterator
    {
        yield [true, '5000'];
        // 送料オプション有効時は更新
        yield [false, null];
    }

    /**
     * Data for case check product id.
     */
    public static function dataProductIdProvider(): \Iterator
    {
        yield [99999, '2行目の商品IDが存在しません'];
        yield ['abc', '2行目の商品IDが存在しません'];
    }

    /**
     * Data for case check product status flg.
     */
    public static function dataStatusProvider(): \Iterator
    {
        yield [99, '2行目の公開ステータス\(ID\)が存在しません'];
        yield ['abc', '2行目の公開ステータス\(ID\)が存在しません'];
        yield ['', '2行目の公開ステータス\(ID\)が設定されていません'];
    }

    /**
     * $this->filepath のファイルを CSV アップロードし, 完了画面の crawler を返す.
     */
    protected function scenario(string $bind = 'admin_product_csv_import', string $original_name = 'products.csv', mixed $isXmlHttpRequest = false): Crawler
    {
        $file = new UploadedFile(
            $this->filepath,    // file path
            $original_name,     // original name
            'text/csv',         // mimeType
            null,               // error
            true                // test mode
        );

        return $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl($bind),
            [
                'admin_csv_import' => [
                    '_token' => 'dummy',
                    'import_file' => $file,
                ],
            ],
            ['admin_csv_import' => ['import_file' => $file]],
            $isXmlHttpRequest ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []
        );
    }

    private function getExpectedCategoriesIdList($categoriesStr)
    {
        $catIds = [];
        $tmp = explode(',', (string) $categoriesStr);
        foreach ($tmp as $id) {
            $id = trim($id);
            if (is_numeric($id)) {
                $catIds[$id] = (int) $id;
                foreach ($this->getParentsCategoriesId($id) as $parentCategoryId) {
                    $catIds[$parentCategoryId] = $parentCategoryId;
                }
            }
        }

        return $catIds;
    }

    private function getParentsCategoriesId($categoryId)
    {
        if (!isset($this->categoriesIdList[$categoryId])) {
            $this->categoriesIdList[$categoryId] = [];
            $Category = $this->categoryRepo->find($categoryId);
            if ($Category) {
                $this->categoriesIdList[$categoryId][$Category->getId()] = $Category->getId();
                foreach ($Category->getPath() as $ParentCategory) {
                    $this->categoriesIdList[$categoryId][$ParentCategory->getId()] = $ParentCategory->getId();
                }
            }
        }

        return $this->categoriesIdList[$categoryId];
    }

    /**
     * @see https://github.com/EC-CUBE/ec-cube/pull/4218
     *
     * @param mixed $length
     * @param mixed $selector
     * @param mixed $pattern
     */
    #[DataProvider(methodName: 'dataDescriptionDetailProvider')]
    public function testImportDescriptionetail($length, $selector, $pattern)
    {
        $csv = [];
        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格', '商品説明(詳細)'];
        $csv[] = [1, '商品詳細テスト用', 1, 1, 1, str_repeat('a', $length)];
        $this->filepath = $this->createCsvFromArray($csv);

        $crawler = $this->scenario();
        $this->assertMatchesRegularExpression($pattern, $crawler->filter($selector)->text());
    }

    public static function dataDescriptionDetailProvider(): \Iterator
    {
        yield [2999, 'div.alert-success', '/CSVファイルをアップロードしました/u'];
        yield [3000, 'div.alert-success', '/CSVファイルをアップロードしました/u'];
        yield [3001, 'div.text-danger', '/2行目の商品説明\(詳細\)は3000文字以下の文字列を指定してください。/u'];
    }

    /**
     * 商品CSVインポートで受注管理用メモ列が取り込まれることを確認する.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/6821
     */
    public function testImportProductWithOrderMemo(): void
    {
        $csv = [];
        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格', '受注管理用メモ'];
        $csv[] = [1, '受注メモCSVテスト', 1, 1, 1000, '梱包時は割れ物注意'];
        $this->filepath = $this->createCsvFromArray($csv);

        $crawler = $this->scenario();
        $this->assertMatchesRegularExpression(
            '/CSVファイルをアップロードしました/u',
            $crawler->filter('div.alert-success')->text()
        );

        $Product = $this->productRepo->findOneBy(['name' => '受注メモCSVテスト']);
        $this->assertInstanceOf(Product::class, $Product);
        $this->assertSame('梱包時は割れ物注意', $Product->getOrderMemo());
    }

    /**
     * @see https://github.com/EC-CUBE/ec-cube/pull/4281
     *
     * @param bool $optionTaxRule
     * @param string $preTaxRate
     * @param string|null $postTaxRate
     *
     * @throws \Exception
     */
    #[DataProvider(methodName: 'dataTaxRuleProvider')]
    #[Group(name: 'decimal')]
    public function testImportTaxRule($optionTaxRule, $preTaxRate, $postTaxRate)
    {
        /** @var BaseInfo $BaseInfo */
        $BaseInfo = $this->entityManager->find(BaseInfo::class, 1);
        $BaseInfo->setOptionProductTaxRule($optionTaxRule);
        $this->entityManager->flush($BaseInfo);
        $this->entityManager->clear();

        $csv = [];
        $csv[] = ['公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格', '税率'];
        $csv[] = [1, '商品別税率テスト用', 1, 1, 1, $preTaxRate];
        $this->filepath = $this->createCsvFromArray($csv);

        $crawler = $this->scenario();
        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());

        $Product = $this->productRepo->findOneBy(['name' => '商品別税率テスト用']);
        /** @var ProductClass $ProductClass */
        $ProductClass = $Product->getProductClasses()[0];
        $this->expected = $postTaxRate ?? null;
        if ($ProductClass->getTaxRule() == null) {
            $this->actual = $ProductClass->getTaxRule();
        } else {
            $this->actual = $ProductClass->getTaxRule()->getTaxRate();
        }
        $this->verify();
    }

    public static function dataTaxRuleProvider(): \Iterator
    {
        yield [true, '0', '0'];
        yield [true, '12', '12'];
        yield [true, '', null];
        yield [false, '0', null];
        yield [false, '12', null];
        yield [false, '', null];
    }

    public function testImportProductWithProductClassInvisible()
    {
        $Product = $this->createProduct('商品規格が1つの商品を生成', 1);
        /** @var ProductClass $ProductClass */
        $ProductClass = $Product->getProductClasses()->filter(
            fn (ProductClass $ProductClass) => $ProductClass->getClassCategory1() !== null
        )[0];
        $faker = $this->getFaker();
        $csv[] = ['商品ID', '公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格', '規格分類1(ID)', '規格分類2(ID)', '商品規格表示フラグ'];
        $csv[] = [$Product->getId(),
            1, '商品名'.$faker->word().'商品名', 1, 1, $faker->randomNumber(5),
            $ProductClass->getClassCategory1()->getId(),
            $ProductClass->getClassCategory2() ? $ProductClass->getClassCategory2()->getId() : null,
            '0',           // 商品規格非表示
        ];
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());

        /** @var Product $Product */
        $Product = $this->productRepo->find($Product->getId());

        foreach ($Product->getProductClasses() as $ProductClass) {
            if ($ProductClass->getClassCategory1() !== null) {
                $this->assertFalse($ProductClass->isVisible());
            }
        }
    }

    public function testImportProductWithProductClassVisible()
    {
        $Product = $this->createProduct('商品規格が1つの商品を生成', 1);
        /** @var ProductClass $ProductClass */
        $ProductClass = $Product->getProductClasses()->filter(
            fn (ProductClass $ProductClass) => $ProductClass->getClassCategory1() !== null
        )[0];
        $faker = $this->getFaker();
        $csv[] = ['商品ID', '公開ステータス(ID)', '商品名', '販売種別(ID)', '在庫数無制限フラグ', '販売価格', '規格分類1(ID)', '規格分類2(ID)', '商品規格表示フラグ'];
        $csv[] = [$Product->getId(),
            1, '商品名'.$faker->word().'商品名', 1, 1, $faker->randomNumber(5),
            $ProductClass->getClassCategory1()->getId(),
            $ProductClass->getClassCategory2() ? $ProductClass->getClassCategory2()->getId() : null,
            '1',           // 商品規格表示
        ];
        $this->filepath = $this->createCsvFromArray($csv);
        $crawler = $this->scenario();

        $this->assertMatchesRegularExpression('/CSVファイルをアップロードしました/u', $crawler->filter('div.alert-success')->text());

        /** @var Product $Product */
        $Product = $this->productRepo->find($Product->getId());

        foreach ($Product->getProductClasses() as $ProductClass) {
            if ($ProductClass->getClassCategory1() !== null) {
                $this->assertTrue($ProductClass->isVisible());
            }
        }
    }

    /**
     * 商品を削除する際に、他の商品画像が参照しているファイルは削除せず、それ以外は削除することをテスト
     */
    public function testDeleteImage()
    {
        /** @var Generator $generator */
        $generator = static::getContainer()->get(Generator::class);
        $Product1 = $generator->createProduct(null, 0, true);
        $Product2 = $generator->createProduct(null, 0, true);

        $DuplicatedImage = $Product1->getProductImage()->first();
        $this->assertInstanceOf(ProductImage::class, $DuplicatedImage);

        $NotDuplicatedImage = $Product1->getProductImage()->last();
        $this->assertInstanceOf(ProductImage::class, $NotDuplicatedImage);

        $NewProduct2Image = new ProductImage();
        $NewProduct2Image
            ->setProduct($Product2)
            ->setFileName($DuplicatedImage->getFileName())
            ->setSortNo(999);
        $Product2->addProductImage($NewProduct2Image);
        $this->entityManager->persist($NewProduct2Image);
        $this->entityManager->flush();

        $csv[] = ['商品ID', '公開ステータス(ID)', '商品名', '商品削除フラグ', '販売種別(ID)', '販売価格'];
        $csv[] = [$Product1->getId(), '1', 'hoge', '1', '1', '1000'];
        $this->filepath = $this->createCsvFromArray($csv);
        $this->scenario();

        $dir = __DIR__.'/../../../../../../html/upload/save_image/';
        $this->assertFileExists($dir.$DuplicatedImage->getFileName());
        $this->assertFileDoesNotExist($dir.$NotDuplicatedImage->getFileName());
    }

    /**
     * @see https://github.com/EC-CUBE/ec-cube/issues/4781
     */
    public function testSjisWinCsvTest()
    {
        // CSV生成
        $csv = $this->createCsvAsArray();
        $csv[1][2] = 'テスト①'; // 商品名：機種依存文字で設定
        $csv[1][3] = 'sjis-win-test';
        $this->filepath = $this->createCsvFromArray($csv);

        // sjis-winに変換
        $content = file_get_contents($this->filepath);
        $content = mb_convert_encoding($content, 'sjis-win', 'UTF-8');
        file_put_contents($this->filepath, $content);

        $this->scenario();

        $Product = $this->productRepo->findOneBy(['note' => 'sjis-win-test']);

        // 文字化けしないことを確認
        $this->expected = 'テスト①';
        $this->assertInstanceOf(Product::class, $Product);
        $this->actual = $Product->getName();
        $this->verify();
    }

    /**
     * @param mixed $lineNo
     * @param mixed $expecedFileNo
     */
    #[DataProvider(methodName: 'splitCsvDataProvider')]
    public function testSplitCsv($lineNo, $expecedFileNo)
    {
        [$header, $row] = $this->createCsvAsArray();
        $csv = [$header];
        for ($i = 0; $i < $lineNo; $i++) {
            $csv[] = $row;
        }
        $this->filepath = $this->createCsvFromArray($csv);

        $this->scenario('admin_product_csv_split', 'products.csv', true);

        $response = $this->client->getResponse();
        $this->assertTrue($response->isSuccessful());

        $json = \json_decode($response->getContent(), true);
        $this->assertTrue($json['success']);
        $this->assertNotEmpty($json['file_name']);
        $this->assertEquals($expecedFileNo, $json['max_file_no']);

        $files = $this->getCsvTempFiles();
        $this->assertCount($expecedFileNo, $files, $expecedFileNo.'ファイル生成されているはず');
    }

    public static function splitCsvDataProvider(): \Iterator
    {
        yield [0, 1];
        yield [1, 1];
        yield [99, 1];
        yield [100, 1];
        yield [101, 2];
        yield [199, 2];
        yield [200, 2];
        yield [201, 3];
    }

    public function testImportCsv()
    {
        $fileName = 'product.csv';
        $fileNo = 1;

        $this->filepath = $this->createCsvFromArray($this->createCsvAsArray());
        copy($this->filepath, $this->eccubeConfig['eccube_csv_temp_realdir'].'/'.$fileName);

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_product_csv_split_import'),
            [
                'file_name' => $fileName,
                'file_no' => $fileNo,
            ],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $response = $this->client->getResponse();
        $this->assertTrue($response->isSuccessful());

        $json = \json_decode($response->getContent(), true);
        $this->assertTrue($json['success']);
        $this->assertSame('2行目〜2行目を登録しました', $json['success_message']);
    }

    /**
     * 販売価格の誤りで分割インポートがエラーになっても, エラー内容を JSON で返す.
     *
     * @see https://github.com/EC-CUBE/ec-cube/issues/7261
     */
    #[DataProvider(methodName: 'dataInvalidPrice02Provider')]
    public function testImportCsvWithInvalidPrice02(string $price02, string $expectedError): void
    {
        $fileName = 'product.csv';
        $fileNo = 1;

        $csv = $this->createCsvAsArray();
        $csv[1][array_search('販売価格', $csv[0], true)] = $price02;
        $this->filepath = $this->createCsvFromArray($csv);
        copy($this->filepath, $this->eccubeConfig['eccube_csv_temp_realdir'].'/'.$fileName);

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_product_csv_split_import'),
            [
                'file_name' => $fileName,
                'file_no' => $fileNo,
            ],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $response = $this->client->getResponse();
        $this->assertTrue($response->isSuccessful());

        $json = \json_decode($response->getContent(), true);
        $this->assertFalse($json['success']);
        $this->assertContains($expectedError, $json['errors']);
        $this->assertSame('エラーが発生しました。2行目以降の登録処理はキャンセルされました', $json['error_message']);
    }

    public static function dataInvalidPrice02Provider(): \Iterator
    {
        yield ['', '2行目の販売価格が設定されていません'];
        yield ['-1', '2行目の販売価格は0以上の数値を設定してください。'];
    }

    public function testCleanupCsv()
    {
        $fileName = 'product.csv';
        touch($this->eccubeConfig['eccube_csv_temp_realdir'].'/'.$fileName);

        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_product_csv_split_cleanup'),
            [
                'files' => [$fileName],
            ],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $response = $this->client->getResponse();
        $this->assertTrue($response->isSuccessful());

        $json = \json_decode($response->getContent(), true);
        $this->assertTrue($json['success']);
        $this->assertFileDoesNotExist($this->eccubeConfig['eccube_csv_temp_realdir'].'/'.$fileName);
    }

    private function getCsvTempFiles()
    {
        return Finder::create()
            ->in($this->eccubeConfig['eccube_csv_temp_realdir'])
            ->name('*.csv')
            ->files();
    }

    /**
     * 入力エラーに不正な UTF-8 を含む値があっても、エラーメッセージを JSON で返す.
     */
    public function testSplitCsvWithInvalidUtf8(): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_product_csv_split'),
            ['admin_csv_import' => ['_token' => 'dummy', "invalid\xff" => '1']],
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $response = $this->client->getResponse();
        $this->assertTrue($response->isSuccessful());
        $json = \json_decode((string) $response->getContent(), true);
        $this->assertFalse($json['success']);
        $this->assertNotEmpty($json['message']);
        foreach ($json['message'] as $error) {
            $this->assertIsString($error['message']);
        }
    }
}
