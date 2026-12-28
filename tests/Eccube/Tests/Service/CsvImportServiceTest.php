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

namespace Eccube\Tests\Service;

use Eccube\Service\CsvImportService;
use Eccube\Stream\Filter\ConvertLineFeedFilter;
use Eccube\Stream\Filter\SjisToUtf8EncodingFilter;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;

/**
 * Copyright (C) 2012-2014 David de Boer <david@ddeboer.nl>
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of
 * the Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 *
 * CsvReaserTest より移植
 *
 * @see https://github.com/ddeboer/data-import/blob/master/tests/Reader/CsvReaderTest.php
 */
final class CsvImportServiceTest extends AbstractServiceTestCase
{
    public function testReadCsvFileWithColumnHeaders()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_column_headers.csv');
        $CsvImportService = new CsvImportService($file);
        $CsvImportService->setHeaderRowNumber(0);

        $this->assertSame(['id', 'number', 'description'], $CsvImportService->getFields());

        foreach ($CsvImportService as $row) {
            $this->assertNotNull($row['id']);
            $this->assertNotNull($row['number']);
            $this->assertNotNull($row['description']);
        }

        $this->assertSame(
            [
                'id' => '6',
                'number' => '456',
                'description' => 'Another description',
            ],
            $CsvImportService->getRow(2)
        );
    }

    public function testReadCsvFileWithoutColumnHeaders()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_no_column_headers.csv');
        $CsvImportService = new CsvImportService($file);

        $this->assertEmpty($CsvImportService->getColumnHeaders());
    }

    public function testReadCsvFileWithManualColumnHeaders()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_no_column_headers.csv');
        $CsvImportService = new CsvImportService($file);
        $CsvImportService->setColumnHeaders(['id', 'number', 'description']);

        foreach ($CsvImportService as $row) {
            $this->assertNotNull($row['id']);
            $this->assertNotNull($row['number']);
            $this->assertNotNull($row['description']);
        }
    }

    public function testReadCsvFileWithTrailingBlankLines()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_blank_lines.csv');

        $CsvImportService = new CsvImportService($file);
        $CsvImportService->setColumnHeaders(['id', 'number', 'description']);
        $blank_line = [0 => null];
        foreach ($CsvImportService as $row) {
            if ($row === $blank_line) {
                continue;
            }
            $this->assertNotNull($row['id']);
            $this->assertNotNull($row['number']);
            $this->assertNotNull($row['description']);
        }
    }

    public function testCountWithoutHeaders()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_no_column_headers.csv');
        $CsvImportService = new CsvImportService($file);
        $this->assertCount(3, $CsvImportService);
    }

    public function testCountWithHeaders()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_column_headers.csv');
        $CsvImportService = new CsvImportService($file);
        $CsvImportService->setHeaderRowNumber(0);
        $this->assertCount(3, $CsvImportService, 'Row count should not include header');
    }

    public function testCountDoesNotMoveFilePointer()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/data_column_headers.csv');
        $CsvImportService = new CsvImportService($file);
        $CsvImportService->setHeaderRowNumber(0);

        $key_before_count = $CsvImportService->key();
        $CsvImportService->count();
        $key_after_count = $CsvImportService->key();

        $this->assertEquals($key_after_count, $key_before_count);
    }

    public function testLineBreaks()
    {
        $reader = $this->getReader('data_cr_breaks.csv');
        $this->assertCount(3, $reader);
    }

    public function testDuplicateHeadersMerge()
    {
        $reader = $this->getReader('data_column_headers_duplicates.csv');
        $reader->setHeaderRowNumber(0, CsvImportService::DUPLICATE_HEADERS_MERGE);
        $reader->rewind();
        $current = $reader->current();

        $this->assertCount(4, $reader->getColumnHeaders());

        $expected = [
            'id' => '50',
            'description' => ['First', 'Second', 'Third'],
            'details' => ['Details1', 'Details2'],
            'last' => 'Last one',
        ];
        $this->assertSame($expected, $current);
    }

    /**
     * @see https://github.com/EC-CUBE/ec-cube/issues/5252
     */
    public function testImportWithSJIS()
    {
        $csv = new CsvImportService(new \SplFileObject(__DIR__.'/../../../Fixtures/sjis.csv'));
        $this->assertCount(4, $csv);

        $expected = [
            '商品名',
            '10テスト機構',
            '11テスト機構',
            '12テスト機構',
        ];
        $n = 0;
        foreach ($csv as $row) {
            $this->assertCount(7, $row, var_export($row, true));
            $this->assertSame($expected[$n], $row[3]);
            $n++;
        }
    }

    public function testApplyStreamFilter()
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/sjis.csv');
        $appliedFile = CsvImportService::applyStreamFilter(
            $file,
            SjisToUtf8EncodingFilter::class,
            ConvertLineFeedFilter::class
        );

        $actual = '';
        while (!$appliedFile->eof()) {
            $actual .= $appliedFile->fgets();
        }

        $expected = "商品ID,公開ステータス(ID),販売種別(ID),商品名,販売価格,在庫数,在庫数無制限フラグ\n"
            .",1,1,\"10テスト機構\",2800,100,\n"
            .",1,1,\"11テスト機構\",2800,100,\n"
            .',1,1,"12テスト機構",2800,100,';

        $this->assertSame($expected, $actual);
    }

    /**
     * 出力時に付与された先頭 ' を, ヘッダ・データ行とも対称に剥がして復元する.
     * 空行(null セル)を含んでも例外なく取り込めること(数式無害化導入時の回帰防止)もあわせて確認する.
     */
    public function testFormulaCellsAreUnescapedIncludingBlankLine(): void
    {
        // ヘッダ・データとも先頭 ' 付き(=出力済みCSV)、途中に空行を含む
        $reader = $this->getStringReader("'=col1,col2\n'=1+1,a\n\n'@SUM(1),b\n");
        $reader->setHeaderRowNumber(0);

        // ヘッダの先頭 ' が剥がれ、列キーが復元される
        $this->assertSame(['=col1', 'col2'], $reader->getColumnHeaders());

        $rows = [];
        foreach ($reader as $row) {
            $rows[] = $row;
        }

        $this->assertSame(['=col1' => '=1+1', 'col2' => 'a'], $rows[0]);
        $this->assertSame([0 => null], $rows[1]);
        $this->assertSame(['=col1' => '@SUM(1)', 'col2' => 'b'], $rows[2]);
    }

    /**
     * EC-CUBE 以外が作成した CSV の正規の先頭 ' (直後が数式トリガでない) は取込時に保持する.
     */
    public function testExternalLeadingQuoteIsPreserved(): void
    {
        $reader = $this->getStringReader("col1,col2\n'Hello,'07012345678\n");
        $reader->setHeaderRowNumber(0);

        $this->assertSame(['col1' => "'Hello", 'col2' => "'07012345678"], $reader->getRow(1));
    }

    /**
     * 無効化時(unescapeFormulas=false)は先頭 ' を剥がさず素通しする.
     */
    public function testLeadingQuoteIsKeptWhenUnescapeDisabled(): void
    {
        $file = $this->createStringFile("'=col1,col2\n'=1+1,a\n");
        $reader = new CsvImportService($file, ',', '"', '\\', false);
        $reader->setHeaderRowNumber(0);

        $this->assertSame(["'=col1", 'col2'], $reader->getColumnHeaders());
        $this->assertSame(["'=col1" => "'=1+1", 'col2' => 'a'], $reader->getRow(1));
    }

    /**
     * 区切り文字等が SplFileObject の既定値と異なる場合は従来どおり反映する.
     *
     * SplFileObject::setCsvControl() は PHP 8.6 で非推奨のため既定値では呼ばないが,
     * eccube_csv_import_delimiter 等で既定値以外を設定した環境の読み込み結果は変えない.
     * (PHP 8.6 では E_DEPRECATED が出るため, このテストだけ非推奨の検出から外す)
     */
    #[IgnoreDeprecations]
    public function testNonDefaultCsvControlIsApplied(): void
    {
        $file = $this->createStringFile("id;name\n1;'a;b'\n");
        $reader = new CsvImportService($file, ';', "'");
        $reader->setHeaderRowNumber(0);

        $this->assertSame(['id', 'name'], $reader->getColumnHeaders());
        $this->assertSame(['id' => '1', 'name' => 'a;b'], $reader->getRow(1));
    }

    protected function getReader(string $filename): CsvImportService
    {
        $file = new \SplFileObject(__DIR__.'/../../../Fixtures/'.$filename);

        return new CsvImportService($file);
    }

    private function createStringFile(string $contents): \SplFileObject
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_import_test_');
        file_put_contents($path, $contents);

        return new \SplFileObject($path);
    }

    private function getStringReader(string $contents): CsvImportService
    {
        return new CsvImportService($this->createStringFile($contents));
    }
}
