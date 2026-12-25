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

namespace Eccube\Security\Http\Authentication;

use Symfony\Component\HttpFoundation\Request;

/**
 * ログインの成功・失敗後の遷移先を、絶対 URL から相対パスに変換する処理.
 */
trait RelativeTargetUrlTrait
{
    /**
     * 絶対 URL の場合のみ、パス以降（クエリ文字列と # 以降を含む）を取り出して返す.
     */
    private function toRelativeTargetUrl(Request $request, string $targetUrl): string
    {
        if (!preg_match('/^https?:\/\//i', $targetUrl)) {
            return $targetUrl;
        }

        $parsedUrl = parse_url($targetUrl);
        $path = $parsedUrl['path'] ?? '/';
        // ベースパスがある場合は追加
        $basePath = $request->getBasePath();
        if ($basePath && !str_starts_with($path, $basePath)) {
            $path = $basePath.$path;
        }

        // "//host" や "/\host" で始まるパスは、ブラウザが別ホストの URL として解釈するため、トップへ戻す
        if (preg_match('#^[/\\\\]{2}#', $path)) {
            return $basePath.'/';
        }

        // クエリ文字列と URL の # 以降を付け直す（OAuth の認可リクエスト等で必要）
        if (isset($parsedUrl['query'])) {
            $path .= '?'.$parsedUrl['query'];
        }
        if (isset($parsedUrl['fragment'])) {
            $path .= '#'.$parsedUrl['fragment'];
        }

        return $path;
    }
}
