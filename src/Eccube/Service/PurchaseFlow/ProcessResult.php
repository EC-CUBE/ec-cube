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

namespace Eccube\Service\PurchaseFlow;

class ProcessResult
{
    public const ERROR = 'ERROR';
    public const WARNING = 'WARNING';
    public const SUCCESS = 'SUCCESS';

    /**
     * @param string|null $class 呼び出し元クラス
     */
    private function __construct(protected string $type, protected ?string $message = null, protected ?string $class = null)
    {
    }

    public static function warn(?string $message = null, ?string $class = null): ProcessResult
    {
        return new self(self::WARNING, $message, $class);
    }

    public static function error(?string $message = null, ?string $class = null): ProcessResult
    {
        return new self(self::ERROR, $message, $class);
    }

    public static function success(?string $message = null, ?string $class = null): ProcessResult
    {
        return new self(self::SUCCESS, $message, $class);
    }

    public function isError(): bool
    {
        return $this->type === self::ERROR;
    }

    public function isWarning(): bool
    {
        return $this->type === self::WARNING;
    }

    public function isSuccess(): bool
    {
        return $this->type === self::SUCCESS;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    /**
     * 結果を返した Processor / Validator のクラス名 (呼び出し元が渡していなければ null).
     */
    public function getClass(): ?string
    {
        return $this->class;
    }
}
