# AGENTS.md

EC-CUBE 4.4 を扱う AI コーディングエージェント共通の指示です（`CLAUDE.md` / `GEMINI.md` はこのファイルを読み込むだけのポインタ）。
エージェント向けファイルや Skill を足す・直すときは [`docs/ai-agent-docs.md`](./docs/ai-agent-docs.md) を読んでください。

## プロジェクト

日本で広く使われる OSS の EC プラットフォーム。本ブランチ（4.4）は **Symfony 7.4 / PHP 8.2〜8.5**、Doctrine ORM 3 / DBAL 4、Twig 3、
PostgreSQL 13–18 または MySQL 8.4、フロントは SCSS / esbuild / Bootstrap 5.3 / jQuery 4。ドメイン仕様は https://doc4.ec-cube.net/ 。

- テストは PHPUnit 11 を `vendor/bin/phpunit` で直接実行する。`symfony/phpunit-bridge` の `SYMFONY_DEPRECATIONS_HELPER` は
  PHPUnit 10 以上では効かない。非推奨の検出は `phpunit.xml.dist` の `failOnDeprecation`。
- `app/proxy/entity/` は生成物。直接編集せず `bin/console eccube:generate:proxies` で作り直す。

## 開発コマンド

```bash
docker compose -f docker-compose.yml -f docker-compose.pgsql.yml up -d   # 起動（Docker 推奨）

vendor/bin/phpunit tests/Eccube/Tests/Web/ShoppingControllerTest.php    # 単一ファイル（--filter も可）
(cd e2e && npm ci && npx playwright test --project=setup --project=front-tests front-product.spec.ts)
                                                                        # E2E。project は e2e/playwright.config.ts を参照
vendor/bin/phpstan analyse src                                          # level 6
vendor/bin/php-cs-fixer fix                                             # @Symfony ルール・ライセンスヘッダを自動付与
vendor/bin/rector process --dry-run --config=rector.php                 # 先に APP_ENV=dev APP_DEBUG=1 bin/console cache:clear（dev コンテナの XML を参照する）
npm ci && npm run build                                                 # SCSS / JS（生成物もコミットする。Skill eccube-asset）
```

キャッシュは 3 つに分かれる。`var/build/{env}`（コンテナ・ルーティング・prod の twig）と `var/cache/{env}`（翻訳等）は
CLI が生成しリクエスト中は読み取りのみ、`var/runtime/{env}`（cache pool・mcp-sessions 等）はリクエスト中に生成される。

```bash
bin/console eccube:cache:build            # var/build を再生成（テンプレートの事前コンパイルを含む）
bin/console cache:pool:clear --all        # 実行時キャッシュだけを消す
bin/console doctrine:schema:update --force   # スキーマの源泉は Entity 属性。単純なカラム追加にマイグレーションは不要
bin/console doctrine:migrations:migrate      # INSERT・型変更など schema:update で扱えない分（Skill eccube-migration）
```

次のどれかを触るときは [`docs/permission-lanes.md`](./docs/permission-lanes.md) を先に読む:
Web サーバーと CLI の権限分離（`docker-compose.permission-lanes.yml`）、管理画面の代替 CLI（`eccube:page:*` `eccube:env:*` 等）と
`eccube:contents:*`、ファイル作成の権限・keystore・CLI のログ出力（`ECCUBE_UMASK` `ECCUBE_KEYSTORE_STRICT_PERMISSIONS`
`ECCUBE_RESTRICT_FILE_UPLOAD` `ECCUBE_CLI_LOG_TO_FILE`）。

## 規約

- 書式・型・属性の規約は php-cs-fixer / PHPStan / rector が強制する（要点は `eccube-pre-impl`）。上の 3 コマンドを通す。
- **置き場**: 本体へのコントリビュート（Issue 対応・機能追加・バグ修正）は `src/Eccube/` を改修する。
  `app/Customize/` は店舗が自分のプロジェクト固有コードを置く場所で、本体の機能追加には使わない。
  依頼文からどちらの立場か判別できないときは、実装を始める前に確認する。
- 推測で書かず、既存コード・ドキュメントで裏取りする。

### レイヤ別の規約（Skill）

レイヤ別の実装パターンは `.claude/skills/<name>/SKILL.md` にある（素の Markdown。Skill に対応しないツールは直接読む）。
自動では発火しないことがあるため、**設計・実装を始める前に** [`eccube-pre-impl`](./.claude/skills/eccube-pre-impl/SKILL.md) を読み、
触るレイヤの Skill を特定して既存コードより先に読む。各レイヤの「よくある間違い」は `eccube-pre-impl` に集約している。
実装が一区切りついたら `eccube-review-responsibility` で横断点検する。

`eccube-controller` `eccube-service` `eccube-entity` `eccube-repository` `eccube-formtype` `eccube-migration` `eccube-security`
`eccube-purchase-flow` `eccube-event-subscriber` `eccube-twig-template` `eccube-plugin` `eccube-mail` `eccube-csv` `eccube-command`
`eccube-asset` `eccube-phpunit` `eccube-e2e` `eccube-contributing`

## ドメイン（コードからは読み取りにくい知識）

- **受注ステータス**: `PROCESSING`（購入処理中）・`PENDING`（決済処理中）は**確定前の仮受注**。カート確定の入口で
  `OrderHelper` が `PROCESSING` で作り、購入完了で `NEW` になる。「`Order` がある＝確定済み注文」ではない。
  自動では除外されないため、集計や一覧のクエリでは条件を書くか、`OrderStatusFilter`（既定は無効）を
  `incomplete_order_status_hidden` で有効にして除外する。
- **販売種別（SaleType）**: 注文を決済単位に分ける区分。Web のカートは販売種別ごとに分かれ、別の `Order` になる。
  エージェント決済では 1 つの `Order` に販売種別ごとの `Shipping` ができる。
  使える支払方法・配送業者の組み合わせも販売種別で決まる。
- **明細種別（OrderItemType）**: 商品だけでなく送料・手数料・値引きも `OrderItem` の 1 行。受注金額はその合算。
- **Shipping**: 1 受注に複数あり得る（複数配送先・お届け日違い）。送料は Shipping 単位で計算する。
- **ProductClass**: 在庫・価格は `Product` ではなく `ProductClass` が持つ。規格のない商品も `ProductClass` を 1 つ持つ
  （規格の有無は `Product::hasProductClass()`）。
- **Member** は管理者ユーザー（会員は `Customer`）。店舗設定は `BaseInfo`。
- **STI**: マスタ系（`mtb_*`）や `dtb_block` は単一テーブル継承。INSERT では `discriminator_type`
  （例 `mtb_sale_type` は `'saletype'`、`dtb_block` は `'block'`）が必須。
- **バージョン**: `4.x`（例 4.3→4.4）は破壊的変更を伴う**メジャー更新**、`4.x.y` がマイナー、`-pN` がパッチ。
  `@deprecated` の撤去はメジャーの節目なら可能で、残っているのは互換維持の判断による。「BC ロックで修正不可」と断じない。
