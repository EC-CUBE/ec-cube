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

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\DefaultAuthenticationSuccessHandler;

class EccubeAuthenticationSuccessHandler extends DefaultAuthenticationSuccessHandler
{
    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        try {
            /** @var RedirectResponse $response */
            $response = parent::onAuthenticationSuccess($request, $token);
        } catch (RouteNotFoundException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e, $e->getCode());
        }
        // 絶対URLの場合のみ、パス部分を抽出して相対パスに変換
        $targetUrl = $response->getTargetUrl();
        if (preg_match('/^https?:\/\//i', $targetUrl)) {
            // 絶対URLからパス部分を抽出
            $parsedUrl = parse_url($targetUrl);
            $path = $parsedUrl['path'] ?? '/';
            // ベースパスがある場合は追加
            $basePath = $request->getBasePath();
            if ($basePath && !str_starts_with($path, $basePath)) {
                $path = $basePath.$path;
            }
            // "//host" や "/\host" で始まるパスは、ブラウザが別ホストの URL として解釈するため、トップへ戻す
            if (preg_match('#^[/\\\\]{2}#', $path)) {
                $path = $basePath.'/';
            } else {
                // クエリ文字列と URL の # 以降を付け直す（OAuth の認可リクエスト等で必要）
                if (isset($parsedUrl['query'])) {
                    $path .= '?'.$parsedUrl['query'];
                }
                if (isset($parsedUrl['fragment'])) {
                    $path .= '#'.$parsedUrl['fragment'];
                }
            }
            $response->setTargetUrl($path);
        }

        return $response;
    }
}
