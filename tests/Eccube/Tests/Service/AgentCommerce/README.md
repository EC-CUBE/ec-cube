# Agent Commerce テスト (ACP / UCP)

`src/Eccube/Service/AgentCommerce` 配下 (Product Feed / Catalog / Discovery) のテストです。
ローカルでは EC-CUBE 既定の SQLite で実行できます。

```bash
# DB 不要の純ロジック/契約テスト + DB を使う Web テストを含め一括実行
vendor/bin/phpunit tests/Eccube/Tests/Service/AgentCommerce tests/Eccube/Tests/Web/AgentCommerce
```

## スキーマ契約テストと spec schema の解決

UCP の JSON Schema は**リポジトリに同梱しません** (取得物のため。Apache-2.0 ライセンスの露出を避ける)。
ACP の JSON Schema は runtime 検証 (pre-push) に必要なため `src/Eccube/Resource/AgentCommerce/Acp/schema.feed.json` を同梱します。

### ACP feed schema

`AcpFeedSchemaContractTest` / `AcpFeedConformanceTest` は **製品に同梱された runtime リソース**
`src/Eccube/Resource/AgentCommerce/Acp/schema.feed.json` を使います (pre-push 検証と同一)。
追加取得は不要です。出所は [`src/Eccube/Resource/AgentCommerce/README.md`](../../../../../src/Eccube/Resource/AgentCommerce/README.md) を参照。

### UCP schema (公式リポジトリから取得)

次のテストは UCP 公式リポジトリの `source/schemas` ツリーを参照します。
`SchemaValidatorTrait` が次の順で解決し、**いずれも無ければ `markTestSkipped`** します:

| テスト | 検証対象 | schema 定義 |
|---|---|---|
| `Schema/UcpCatalogSchemaContractTest` | Catalog API の search / get_product 応答 | `shopping/catalog_search.json` / `shopping/catalog_lookup.json` |
| `Schema/UcpProfileSchemaContractTest` | `UcpProfileBuilder` が組み立てる discovery profile の `ucp` メンバ (正常系 + 負例) | `ucp.json#/$defs/business_schema` |
| `Web/AgentCommerce/UcpDiscoveryControllerTest::testProfileConformsToOfficialBusinessSchema` | `GET /.well-known/ucp` で**実際に配信された生 JSON** (空レジストリの `{}` 正規化を含む) | `ucp.json#/$defs/business_schema` |
| `Web/AgentCommerce/UcpCheckoutSchemaContractTest` | UCP checkout の create / update / get / complete / cancel とビジネスエラー (HTTP 2xx + `messages[]`) の応答 (正常系 + 負例) | `shopping/checkout.json` (→ `ucp.json#/$defs/response_checkout_schema`、`types/*.json`) |

既知の未充足要件は `markTestIncomplete` で 1 要件 1 テストとして残し、正常系は当該要件だけを補填 (shim) して
残り全体を検証します。shim は「まだ未充足であること」を先に断言するため、修正が landing すると意図的に失敗し、
shim の撤去と incomplete テストの有効化を促します (`UcpCheckoutSchemaContractTest::assertConformsExceptKnownGaps`)。

散文の MUST 文に現れない構造制約 (レジストリの値がエントリの配列であること等) は schema でしか
表現されないため、手書き断言とは別に **配信する文書は必ず公式 schema で機械検証**します。
生 JSON をそのまま検証するには `assertValidUcpJson()` を使います (連想配列経由では空の PHP 配列が
JSON の `[]` になり、`{}` を要求する空レジストリを表現できません)。

1. 環境変数 `ECCUBE_UCP_SCHEMA_DIR`
2. `var/agent-commerce-spec/ucp/source/schemas` (CI で clone・`var/` は gitignore)
3. `specifications/ucp/source/schemas` (ローカル開発クローン)

ローカルでこのテストを実行するには、いずれかを用意してください:

```bash
# 例: var/ 配下に公式リポジトリのリリースタグ v2026-04-08 を取得
git clone --filter=blob:none --branch v2026-04-08 --single-branch \
  https://github.com/Universal-Commerce-Protocol/ucp.git var/agent-commerce-spec/ucp

# または既存クローンを環境変数で指定
ECCUBE_UCP_SCHEMA_DIR=/path/to/ucp/source/schemas vendor/bin/phpunit tests/Eccube/Tests/Service/AgentCommerce/Schema
```

`specifications/ucp` (ローカル開発クローン) は `main` 相当で、CI が pin する `v2026-04-08` より新しい schema を
含むことがあります。CI と同じ結果を得るには `git archive v2026-04-08 source/schemas` で展開したツリーを
`ECCUBE_UCP_SCHEMA_DIR` で指定してください。

CI (`.github/workflows/unit-test.yml` / `coverage.yml`) はリリースタグ `v2026-04-08` を自動で clone します。

### バリデータが評価しないキーワード

UCP schema は draft 2020-12 で書かれていますが、`justinrainbow/json-schema` は次のキーワードを**評価せず黙って
通します** (`CHECK_MODE_STRICT` は 2020-12 の schema に対して例外になるため回避策になりません)。
UCP の契約テストすべて (profile / checkout / catalog) に効く制限なので、これらで表された制約は
schema 検証が緑でも担保されていません。担保が必要なものは手書きの断言で補います。

| キーワード | UCP schema での主な使い所 | 手書きの断言 |
|---|---|---|
| `propertyNames` | `ucp.json` のレジストリキー (reverse-domain 名)・`supported_versions` のキー | `UcpDiscoveryControllerTest::testRegistryKeysAreReverseDomain` |
| `if` / `then` | `types/total.json` の金額の符号 (discount は負、subtotal / fulfillment / tax / fee は非負)、`types/totals.json` の未知の type の `display_text` 必須、`types/pagination.json` | `UcpCheckoutSchemaContractTest::assertTotalsSemantics` (pagination は未担保) |
| `contains` (`minContains` / `maxContains`) | `types/totals.json` の「subtotal と total をちょうど 1 件ずつ含む」 | `UcpCheckoutSchemaContractTest::assertTotalsSemantics` |

負例テストを書くときは、変異させる制約がこれらのキーワードで表されていないことを確かめてください
(表されていると、バリデータが評価しないため負例が成立しません)。

## ライセンス / 出所

- **ACP** schema: [agentic-commerce-protocol](https://github.com/agentic-commerce-protocol/agentic-commerce-protocol) `spec/2026-04-17` (Apache-2.0)
- **UCP** schema: [Universal-Commerce-Protocol/ucp](https://github.com/Universal-Commerce-Protocol/ucp) `v2026-04-08` 相当 (Apache-2.0)

UCP schema は取得物であり本リポジトリには含めません。ACP schema は runtime 検証に必要なため
`src/Eccube/Resource/AgentCommerce/Acp/` に同梱し、出所・ライセンスを明記しています。
