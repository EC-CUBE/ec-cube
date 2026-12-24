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

namespace Eccube\Util;

class FilesystemUtil
{
    /**
     * Format file size to human readable
     *
     * @param int|false $size
     */
    public static function sizeToHumanReadable(int|bool $size, int $decimals = 0): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];

        $power = $size > 0 ? floor(log($size, 1024)) : 0;

        return number_format($size / 1024 ** $power, $decimals, '.', ',').' '.$units[$power];
    }

    /**
     * パスの先頭にある $prefix だけを $replacement に置き換える.
     *
     * str_replace() と違い、パスの途中に現れる同じ名前（例: /src/src/Eccube の 2 つ目の /src）は置き換えない.
     */
    public static function replacePathPrefix(string $path, string $prefix, string $replacement = ''): string
    {
        return str_starts_with($path, $prefix) ? $replacement.substr($path, strlen($prefix)) : $path;
    }
}
