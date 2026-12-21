<?php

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

namespace Eccube\Service;

use Eccube\Stream\Filter\ConvertLineFeedFilter;
use Eccube\Stream\Filter\SjisToUtf8EncodingFilter;
use Eccube\Util\CsvFormulaGuard;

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
 */

/**
 * CSV reader
 *
 * @implements \Iterator<int, array<int|string, string>>
 * @implements \SeekableIterator<int, array<int|string, string>>
 */
class CsvImportService implements \Iterator, \SeekableIterator, \Countable
{
    public const DUPLICATE_HEADERS_INCREMENT = 1;
    public const DUPLICATE_HEADERS_MERGE = 2;

    /**
     * Number of the row that contains the column names
     */
    protected ?int $headerRowNumber = null;

    /**
     * CSV file
     */
    protected \SplFileObject $file;

    /**
     * Column header name => occurrence count (see array_count_values()).
     *
     * @var array<string, positive-int>
     */
    protected array $columnHeaders = [];

    /**
     * Number of column headers, stored and re-used for performance
     *
     * In case of duplicate headers, this is always the number of unmerged headers.
     */
    protected int $headersCount = 0;

    /**
     * Total number of rows in the CSV file
     */
    protected ?int $count = null;

    /**
     * Faulty CSV rows
     *
     * @var array<int, string>
     */
    protected array $errors = [];

    /**
     * How to handle duplicate headers
     */
    protected ?int $duplicateHeadersFlag = null;

    public function __construct(\SplFileObject $file, string $delimiter = ',', string $enclosure = '"', string $escape = '\\', protected bool $unescapeFormulas = true)
    {
        // stream filter を適用して文字エンコーディングと改行コードの変換を行う
        // see https://github.com/EC-CUBE/ec-cube/issues/5252
        $filters = [
            ConvertLineFeedFilter::class,
        ];

        if (!\mb_check_encoding($file->current(), 'UTF-8')) {
            // UTF-8 が検出できなかった場合は SJIS-win の stream filter を適用する
            $filters[] = SjisToUtf8EncodingFilter::class;
        }

        $this->file = self::applyStreamFilter($file, ...$filters);
        $this->file->setFlags(
            \SplFileObject::READ_CSV |
            \SplFileObject::SKIP_EMPTY |
            \SplFileObject::READ_AHEAD
        );
        // SplFileObject::setCsvControl() は PHP 8.6 で非推奨になった。READ_CSV の区切り文字等を
        // 指定する代替手段は無いため, SplFileObject の既定値 (',' '"' '\\') と異なる場合だけ呼ぶ。
        // 既定値以外を設定している環境では PHP 8.6 で E_DEPRECATED が出るが, 動作は変わらない。
        if ([$delimiter, $enclosure, $escape] !== [',', '"', '\\']) {
            $this->file->setCsvControl(
                $delimiter,
                $enclosure,
                $escape
            );
        }
    }

    /**
     * Return the current row as an array
     *
     * If a header row has been set, an associative array will be returned
     *
     * @return array<int|string, string>|null
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function current(): ?array
    {
        // If the CSV has no column headers just return the line
        if (empty($this->columnHeaders)) {
            return $this->unescapeRow($this->file->current());
        }

        // Since the CSV has column headers use them to construct an associative array for the columns in this line
        if ($this->valid()) {
            $current = $this->unescapeRow($this->file->current());

            $line = $current;

            // See if values for duplicate headers should be merged
            if (self::DUPLICATE_HEADERS_MERGE === $this->duplicateHeadersFlag) {
                $line = $this->mergeDuplicates($line);
            }

            // Count the number of elements in both: they must be equal.
            if (count($this->columnHeaders) === count($line)) {
                $row = [];
                $i = 0;
                foreach (array_keys($this->columnHeaders) as $headerName) {
                    $row[$headerName] = $line[$i];
                    ++$i;
                }

                return $row;
            }

            return $line;
        }

        return null;
    }

    /**
     * CSV インジェクション対策で出力時に付与された先頭の ' を除去し, 元の値を復元する.
     * ヘッダ行・データ行とも出力側で付与されるため, 同じ規則で対称に剥がす.
     *
     * @param array<int, string|null>|string|false $row
     *
     * @return array<int, string|null>|string|false
     */
    private function unescapeRow(array|string|false $row): array|string|false
    {
        if (!$this->unescapeFormulas || !is_array($row)) {
            return $row;
        }

        // 空行は [0 => null] として読まれるため null セルを素通しする
        return array_map(
            static fn (?string $value): ?string => $value === null ? null : CsvFormulaGuard::unescape($value),
            $row
        );
    }

    /**
     * Get column headers
     *
     * @return list<string>
     */
    public function getColumnHeaders(): array
    {
        return array_keys($this->columnHeaders);
    }

    /**
     * Set column headers
     *
     * @param array<int, string> $columnHeaders
     */
    public function setColumnHeaders(array $columnHeaders): void
    {
        $this->columnHeaders = array_count_values($columnHeaders);
        $this->headersCount = count($columnHeaders);
    }

    /**
     * Set header row number
     *
     * @param int $rowNumber Number of the row that contains column header names
     * @param int $duplicates How to handle duplicates (optional). One of:
     *                        - CsvReader::DUPLICATE_HEADERS_INCREMENT;
     *                        increments duplicates (dup, dup1, dup2 etc.)
     *                        - CsvReader::DUPLICATE_HEADERS_MERGE; merges
     *                        values for duplicate headers into an array
     *                        (dup => [value1, value2, value3])
     */
    public function setHeaderRowNumber(int $rowNumber, ?int $duplicates = null): bool
    {
        $this->duplicateHeadersFlag = $duplicates;
        $this->headerRowNumber = $rowNumber;
        $headers = $this->readHeaderRow($rowNumber);

        if ($headers === false) {
            return false;
        }
        $this->setColumnHeaders($headers);

        return true;
    }

    /**
     * Rewind the file pointer
     *
     * If a header row has been set, the pointer is set just below the header
     * row. That way, when you iterate over the rows, that header row is
     * skipped.
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function rewind(): void
    {
        $this->file->rewind();
        if (null !== $this->headerRowNumber) {
            $this->file->seek($this->headerRowNumber + 1);
        }
    }

    /**
     * {@inheritdoc}
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function count(): int
    {
        if (null === $this->count) {
            $position = $this->key();

            $this->count = iterator_count($this);

            $this->seek($position);
        }

        return $this->count;
    }

    /**
     * {@inheritdoc}
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function next()
    {
        $this->file->next();
    }

    /**
     * {@inheritdoc}
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function valid()
    {
        return $this->file->valid();
    }

    /**
     * {@inheritdoc}
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function key()
    {
        return $this->file->key();
    }

    /**
     * {@inheritdoc}
     */
    #[\ReturnTypeWillChange]
    #[\Override]
    public function seek($pointer): void
    {
        $this->file->seek($pointer);
    }

    /**
     * @return array<int, string>
     */
    public function getFields(): array
    {
        return $this->getColumnHeaders();
    }

    /**
     * Get a row
     *
     * @param int $number Row number
     *
     * @return array<int, string>|null
     */
    public function getRow(int $number): ?array
    {
        $this->seek($number);

        return $this->current();
    }

    /**
     * Get rows that have an invalid number of columns
     *
     * @return array<mixed>
     */
    public function getErrors(): array
    {
        if (0 === $this->key()) {
            // Iterator has not yet been processed, so do that now
            foreach ($this as $row) { /* noop */
            }
        }

        return $this->errors;
    }

    /**
     * Does the reader contain any invalid rows?
     */
    public function hasErrors(): bool
    {
        return count($this->getErrors()) > 0;
    }

    /**
     * Stream filter を適用し, 新たな SplFileObject を返す.
     *
     * @param \SplFileObject $file Stream filter を適用する SplFileObject
     * @param string $filters 適用する stream filter のクラス名
     *
     * @return \SplFileObject 適用後の SplFileObject
     */
    public static function applyStreamFilter(\SplFileObject $file, string ...$filters): \SplFileObject
    {
        foreach ($filters as $filter) {
            \stream_filter_register($filter, $filter);
        }

        $tempFile = tmpfile();
        try {
            foreach ($filters as $filter) {
                \stream_filter_append($tempFile, $filter);
            }
            foreach ($file as $line) {
                fwrite($tempFile, $line);
            }
            $meta = \stream_get_meta_data($tempFile);

            return new \SplFileObject($meta['uri'], 'r');
        } finally {
            fclose($tempFile);
        }
    }

    /**
     * Read header row from CSV file
     *
     * @param int $rowNumber Row number
     *
     * @return array<int, string>|string|false
     */
    protected function readHeaderRow(int $rowNumber): array|string|false
    {
        $this->file->seek($rowNumber);

        return $this->unescapeRow($this->file->current());
    }

    /**
     * Add an increment to duplicate headers
     *
     * So the following line:
     * |duplicate|duplicate|duplicate|
     * |first    |second   |third    |
     *
     * Yields value:
     * $duplicate => 'first', $duplicate1 => 'second', $duplicate2 => 'third'
     *
     * @param array<int, string> $headers
     *
     * @return array<int, string>
     */
    protected function incrementHeaders(array $headers): array
    {
        $incrementedHeaders = [];
        foreach (array_count_values($headers) as $header => $count) {
            if ($count > 1) {
                $incrementedHeaders[] = $header;
                for ($i = 1; $i < $count; $i++) {
                    $incrementedHeaders[] = $header.$i;
                }
            } else {
                $incrementedHeaders[] = $header;
            }
        }

        return $incrementedHeaders;
    }

    /**
     * Merges values for duplicate headers into an array
     *
     * So the following line:
     * |duplicate|duplicate|duplicate|
     * |first    |second   |third    |
     *
     * Yields value:
     * $duplicate => ['first', 'second', 'third']
     *
     * @param array<int, string> $line
     *
     * @return array<int, string>
     */
    protected function mergeDuplicates(array $line): array
    {
        $values = [];

        $i = 0;
        foreach ($this->columnHeaders as $count) {
            if (1 === $count) {
                $values[] = $line[$i];
            } else {
                $values[] = array_slice($line, $i, $count);
            }

            $i += $count;
        }

        return $values;
    }
}
