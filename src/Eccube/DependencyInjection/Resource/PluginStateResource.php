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

namespace Eccube\DependencyInjection\Resource;

use Eccube\DependencyInjection\PluginDatabaseConnection;
use Symfony\Component\Config\Resource\SelfCheckingResourceInterface;

/**
 * dtb_plugin の有効・無効をコンパイル済みコンテナの鮮度に反映するリソース.
 *
 * EccubeExtension::configurePlugins() は、コンテナのコンパイル時に dtb_plugin を読んで
 * eccube.plugins.enabled を決め、その値から Twig パス・翻訳・ルーティングを登録する。
 * このリソースが無いと、コンテナの鮮度はファイルの更新日時だけで判定されるため、
 * プラグインを有効化・無効化してもコンテナは作り直されず、DB と食い違ったまま使われる。
 *
 * 特に eccube:plugin:enable は、コマンド自身のカーネル起動でコンテナを作り直すことがあり、
 * その時点では enabled がまだ更新されていないため「有効化は成功したのに反映されない」状態になる。
 *
 * 鮮度の判定は kernel.debug が true のときだけ行われる (ConfigCache が debug のときのみ
 * リソースを検査する) ため、本番環境で毎リクエスト DB へ問い合わせることはない。
 *
 * 接続は configurePlugins() と同じ作り方 (PluginDatabaseConnection) で行う. 判定と別の DB を読むと,
 * 状態が毎回食い違って起動のたびにコンテナを作り直すことになる.
 */
class PluginStateResource implements SelfCheckingResourceInterface
{
    /**
     * @param array<string, bool>           $state      プラグインコード => 有効かどうか
     * @param PluginDatabaseConnection|null $connection configurePlugins() が dtb_plugin を読んだ接続の作り方
     */
    public function __construct(
        private readonly array $state,
        private readonly ?PluginDatabaseConnection $connection,
    ) {
    }

    #[\Override]
    public function __toString(): string
    {
        return 'eccube.plugin_state';
    }

    #[\Override]
    public function isFresh(int $timestamp): bool
    {
        // 接続の作り方を持たない (以前の版で書き出された) リソースは判定できないため, 一度作り直す
        $connection = $this->connection ?? null;
        if (null === $connection) {
            return false;
        }

        $current = self::currentState($connection);

        // DB へ接続できないときは鮮度を判定できない。作り直しても同じ状態にしか
        // ならないため、古いとは扱わない (インストール前や DB 停止中に毎回
        // コンパイルし直すのを避ける)。
        if (null === $current) {
            return true;
        }

        return $current === $this->state;
    }

    /**
     * dtb_plugin から現在の有効・無効を読む.
     *
     * @return array<string, bool>|null DB へ接続できない場合は null
     */
    public static function currentState(PluginDatabaseConnection $connection): ?array
    {
        try {
            $conn = $connection->connect();
        } catch (\Throwable) {
            return null;
        }
        if (null === $conn) {
            return null;
        }

        try {
            $plugins = $conn->executeQuery('select * from dtb_plugin')->fetchAllAssociative();
        } catch (\Throwable) {
            // 接続できない場合や, テーブルが無い (インストール前) 場合など.
            return null;
        } finally {
            $conn->close();
        }

        return self::toState($plugins);
    }

    /**
     * dtb_plugin の行から、コード => 有効かどうか の連想配列を作る.
     *
     * 比較に使うため、コード順に並べておく.
     *
     * @param array<int, array<string, mixed>> $plugins
     *
     * @return array<string, bool>
     */
    public static function toState(array $plugins): array
    {
        $state = [];
        foreach ($plugins as $plugin) {
            if (!array_key_exists('code', $plugin)) {
                continue;
            }
            $state[(string) $plugin['code']] = array_key_exists('enabled', $plugin) && (bool) $plugin['enabled'];
        }
        ksort($state);

        return $state;
    }
}
