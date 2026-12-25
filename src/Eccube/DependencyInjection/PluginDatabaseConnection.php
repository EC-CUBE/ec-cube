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

namespace Eccube\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

/**
 * 有効なプラグインの判定に使う DB 接続の作り方.
 *
 * 判定はコンテナのコンパイル中 (EccubeExtension::prepend()) と, コンパイル済みコンテナの鮮度判定
 * (PluginStateResource::isFresh()) で行うため, どちらでも doctrine.dbal.default_connection のサービスは使えない.
 * 代わりに, 判定専用の ContainerBuilder で DoctrineExtension を読み込み, 実行時の Connection に渡る引数
 * (URL の解析・ドライバ・server_version・charset・ドライバオプション等) を取り出して接続する.
 * DATABASE_URL を直接読んで接続を組み立てると, doctrine.yaml の設定や DBAL の URL の扱いとずれ,
 * 実行時には接続できる DB を判定時だけ読めないことがある.
 *
 * 接続引数は環境変数の参照 (%env(NAME)%) のまま持ち, 接続のたびに解決する.
 * 鮮度判定のリソースはコンテナのメタファイルへ書き出されるため, 解決した値 (パスワード等) を残さない.
 *
 * 実行時の ConnectionFactory と同じく, doctrine.dbal.types のカスタム型と driver_schemes の対応表も渡す
 * (mapping_types がカスタム型を参照する場合や, 独自のスキームの URL でも同じように接続できるように).
 * これらも接続引数と同じく, 環境変数は参照のまま持ち接続のたびに解決する.
 */
final readonly class PluginDatabaseConnection
{
    private const ENV_REFERENCE = '/%env\(([^()%]+)\)%/';

    /**
     * @param array<string, mixed>                $params       接続引数. 環境変数は %env(NAME)% のまま持つ
     * @param array<string, string>               $mappingTypes doctrine.dbal.mapping_types
     * @param array<string, mixed>                $parameters   環境変数の解決に要るパラメータ
     *                                                          (env(NAME) の既定値と, default: の代わりに使うパラメータ)
     * @param array<string, array{class: string}> $types        doctrine.dbal.types
     * @param array<string, string>               $schemeMap    URL のスキームとドライバの対応表 (driver_schemes を含む)
     */
    public function __construct(
        private array $params,
        private array $mappingTypes = [],
        private array $parameters = [],
        private array $types = [],
        private array $schemeMap = ConnectionFactory::DEFAULT_SCHEME_MAP,
    ) {
    }

    /**
     * コンパイル中のコンテナに読み込まれた doctrine.yaml の設定から作る.
     *
     * doctrine の設定が無い場合は null を返す.
     *
     * @throws \Throwable 設定を読めない場合
     */
    public static function fromContainer(ContainerBuilder $container): ?self
    {
        $configs = array_values(array_filter(array_map(
            static fn (array $config): array => array_intersect_key($config, ['dbal' => true]),
            $container->getExtensionConfig('doctrine')
        )));
        if ([] === $configs) {
            return null;
        }

        $parameters = $container->getParameterBag()->all();
        $builder = new ContainerBuilder(new EnvPlaceholderParameterBag($parameters));
        $configs = $builder->getParameterBag()->resolveValue($configs);
        (new DoctrineExtension())->load($configs, $builder);

        $connectionName = $builder->getParameter('doctrine.default_connection');
        $definition = $builder->getDefinition(sprintf('doctrine.dbal.%s_connection', $connectionName));

        // 環境変数を %env(NAME)% の参照へ戻す. 設定に書かれた "%" は "%%" のまま残っているため戻す
        // (実行時のコンテナはコンパイルの最後に戻している)
        $usedEnvs = [];
        $bag = $builder->getParameterBag();
        /** @var array<string, mixed> $params */
        $params = $bag->unescapeValue($builder->resolveEnvPlaceholders($definition->getArgument(0), '%%env(%s)%%', $usedEnvs));
        /** @var array<string, string> $mappingTypes */
        $mappingTypes = $bag->unescapeValue($builder->resolveEnvPlaceholders($definition->getArgument(3), '%%env(%s)%%', $usedEnvs));
        /** @var array<string, array{class: string}> $types */
        $types = $bag->unescapeValue($builder->resolveEnvPlaceholders($builder->getParameter('doctrine.dbal.connection_factory.types'), '%%env(%s)%%', $usedEnvs));
        /** @var array<string, string> $schemeMap */
        $schemeMap = $bag->unescapeValue($builder->resolveEnvPlaceholders($builder->getDefinition('doctrine.dbal.connection_factory.dsn_parser')->getArgument(0), '%%env(%s)%%', $usedEnvs));

        $required = [];
        foreach ($usedEnvs as $env) {
            // "resolve:DATABASE_URL" のように処理の接頭辞が付く場合も, 既定値は env(DATABASE_URL) に置かれる
            $required[] = 'env('.substr((string) strrchr(':'.$env, ':'), 1).')';
            // "default:db_url:DATABASE_URL" は, 環境変数が空ならパラメータ db_url を使う (無いと解決できない)
            $required = [...$required, ...self::defaultParameterNames($env)];
        }
        $required = array_intersect_key($parameters, array_flip($required));

        return new self($params, $mappingTypes, $required, $types, $schemeMap);
    }

    /**
     * 接続を作る. DATABASE_URL が未設定 (空) の場合は null を返す.
     *
     * 実際に接続するのは最初の問い合わせのときで, 接続できないことはその時点で例外になる.
     *
     * @throws \Throwable 接続引数を解決できない場合
     */
    public function connect(): ?Connection
    {
        $builder = new ContainerBuilder(new EnvPlaceholderParameterBag($this->parameters));

        /** @var array<string, mixed> $params */
        $params = $this->resolveEnv($builder, $this->params);

        if (array_key_exists('url', $params) && '' === (string) $params['url']) {
            return null;
        }

        // 接続しない場合に, 他の設定が参照する環境変数の未設定で失敗しないよう, 空の判定の後に解決する
        /** @var array<string, string> $mappingTypes */
        $mappingTypes = $this->resolveEnv($builder, $this->mappingTypes);
        /** @var array<string, array{class: string}> $types */
        $types = $this->resolveEnv($builder, $this->types);
        /** @var array<string, string> $schemeMap */
        $schemeMap = $this->resolveEnv($builder, $this->schemeMap);

        return (new ConnectionFactory($types, new DsnParser($schemeMap)))
            ->createConnection($params, null, null, $mappingTypes);
    }

    /**
     * 環境変数の参照 (処理の接頭辞付き) のうち, default: が代わりに使うパラメータの名前.
     *
     * 接頭辞は左から順に適用され, default: と key: は直後の 1 区切りを引数に取る
     * (例: "default:db_url:key:url:json:DB" は db_url).
     *
     * @return list<string>
     */
    private static function defaultParameterNames(string $env): array
    {
        $names = [];
        $parts = explode(':', $env);
        for ($i = 0, $n = count($parts) - 1; $i < $n; ++$i) {
            if (in_array($parts[$i], ['default', 'key'], true)) {
                if ('default' === $parts[$i] && '' !== $parts[$i + 1]) {
                    $names[] = $parts[$i + 1];
                }
                ++$i;
            }
        }

        return $names;
    }

    /**
     * %env(NAME)% を, 実行時のコンテナと同じ規則 (EnvVarProcessor) で環境変数の値へ置き換える.
     *
     * ParameterBag::resolveValue() を通すと, 値に含まれる "%" (パスワード等) をパラメータの参照と
     * 誤って解決してしまうため, 環境変数の参照だけを置き換える.
     */
    private function resolveEnv(ContainerBuilder $builder, mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $v): mixed => $this->resolveEnv($builder, $v), $value);
        }
        if (!is_string($value)) {
            return $value;
        }

        // resolveEnvPlaceholders() は解決した値の "%" を "%%" にエスケープして返す (パラメータとして
        // 再び解決される前提のため). 接続引数としてはそのまま使うので戻す. 戻さないと URL エンコードした
        // パスワード ("%40" 等) が壊れる
        $bag = $builder->getParameterBag();
        $resolve = static fn (string $env): mixed => $bag->unescapeValue($builder->resolveEnvPlaceholders($bag->get('env('.$env.')'), true));

        // 値全体が参照なら, 文字列以外 (int:, bool: 等の処理結果) もそのまま返す
        if (1 === preg_match('/\A'.substr(self::ENV_REFERENCE, 1, -1).'\z/', $value, $matches)) {
            return $resolve($matches[1]);
        }

        return preg_replace_callback(
            self::ENV_REFERENCE,
            static fn (array $matches): string => (string) $resolve($matches[1]),
            $value
        );
    }
}
