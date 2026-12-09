---
name: eccube-service
description: EC-CUBE 4.4 の Service を実装・改修するときの責務分離規約。「サービスを作って」「ロジックをサービスに切り出して」「このサービスを直して」「コントローラから業務処理を抽出して」などと言われたとき、またはサービスを作成・編集するとき（コア・app/Customize・プラグインのいずれでも）に使用する。業務ロジックの受け皿を単一責任・HTTP非依存に保つための規約。
---

# Service 規約 — 業務ロジックの置き場所（EC-CUBE 4.4）

**対象**: `src/Eccube/Service/**/*.php`, `app/Customize/Service/**/*.php`, `app/Plugin/*/Service/**/*.php`
**前提**: Symfony 7.4 / PHP 8.2+

> 目的: コントローラから抽出した業務ロジックの受け皿。Service は「単一責任」を保ち、
> 上位層（Controller / HTTP）に依存しないことで、テスト容易性と再利用性を確保する。
> Skill `eccube-controller` と対で使う。

## Service の責務（ここに置くもの）

- **業務ロジック**: 税の算出、各種マスタを使った判定、ステータス遷移など。
  - 例: `TaxRuleService::getTax()` / `calcTax()` のような計算は Service に集約されている。
  - ただし**受注に関わる計算・検証・確定（在庫引当・採番・ポイント付与・送料/値引き）は PurchaseFlow へ**（後述）。
- **永続化を伴う業務操作**: `EntityManager` の `persist()` / `flush()` は **Service に置いてよい**（むしろここが正しい置き場所）。
- **複数 Repository をまたぐ処理**・外部 API 連携・メール送信・ファイル入出力。
- 同一処理の再利用（複数のコントローラ/コマンドから呼ばれる共通ロジック）。

```php
namespace Eccube\Service;

class ExampleService
{
    public function __construct(
        private readonly ExampleRepository $exampleRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function update(Example $Example): void
    {
        // 業務ロジックと永続化は Service に集約する
        $Example->recalculate();
        $this->entityManager->persist($Example);
        $this->entityManager->flush();
    }
}
```

## 受注処理は PurchaseFlow へ（EC-CUBE の核）

「業務ロジック = Service」は一般化しすぎ。**注文に関わる計算・検証・確定は、汎用 Service ではなく
`src/Eccube/Service/PurchaseFlow/` の PurchaseFlow パイプライン**に置く。これが EC-CUBE の受注処理の核心。

| 段階 | 担うコンポーネント | 例 |
|---|---|---|
| 明細の準備 | `ItemPreprocessor` / `ItemHolderPreprocessor` | 送料・手数料の計算 |
| 明細の検証 | `ItemValidator` / `ItemHolderValidator` | 在庫・販売制限・合計金額のチェック |
| 最終検証 | `ItemHolderPostValidator` | 全処理後の最終バリデーション |
| 購入確定 | `PurchaseProcessor` | **在庫引当・注文番号の採番・ポイント付与** |
| 値引き適用 | `DiscountProcessor` | 値引きの算出・適用 |

- **在庫引当・採番・ポイント付与・値引きを、コントローラや汎用 Service に直書きしない**。該当する Processor/Validator を拡張する。
- 設定は `app/config/eccube/packages/purchaseflow.yaml`。
- 受注に直接関わらない業務ロジック（商品管理・会員管理・メール送信等）は通常の Service に置いてよい。

## やってはいけないこと

- **上位層（Controller）への依存**: Service が `Eccube\Controller\...` を `use` / 型ヒントするのは
  **レイヤ違反**。依存の向きは Controller → Service → Repository の一方向に保つ。
- **HTTP の知識を持ち込む**: `Request` / `Response` を引数で受け取る設計は避け、必要な値（プリミティブやエンティティ）だけを渡す。
  （`Session` 等の利用は EC-CUBE 既存実装にもあるが、新規では極力 HTTP 非依存に保つ）
- **God Service 化**: 1 つの Service に無関係な責務を詰め込まない。責務が増えたら分割する。

## Fat 化のシグナル（質的）

数値（メソッド行数・依存数）で線を引かない。
代わりに**単一責任が崩れる質的シグナル**で判断する:

- 1 つの Service に**無関係な責務**（例: 商品検索とメール送信）が同居している → 分割。
- メソッドが**複数の関心事**（取得・整形・永続化・通知）を一気に処理している → private メソッド／別 Service へ。
- トランザクション境界が曖昧。`flush()` をループ内で乱発している → まとめて `flush()`。

## 既存サービスの上書き / デコレーション

**EC-CUBE は `#[AsDecorator]` 属性を使っていない**（コアに用例なし）。
`app/config/eccube/services.yaml` に明示的な定義を足し、Symfony のデコレーション（`decorates`）で包む。

```yaml
# app/config/eccube/services.yaml に追記
services:
    Customize\Service\MyCartServiceDecorator:
        decorates: Eccube\Service\CartService
        # 元サービスは .inner で受け取る（コンストラクタ DI）
        arguments:
            $inner: '@.inner'
```

```php
// app/Customize/Service/MyCartServiceDecorator.php
namespace Customize\Service;

use Eccube\Entity\ProductClass;
use Eccube\Service\CartService;

// CartService 型の引数（CartController 等）へ注入されるため、CartService を継承して型を満たす。
// CartService はインターフェースを持たない具象クラスなので implements はできない。
class MyCartServiceDecorator extends CartService
{
    // 親のコンストラクタは呼ばない。状態はすべて $inner が持つ
    public function __construct(private CartService $inner)
    {
    }

    public function addProduct(ProductClass|int $ProductClass, string $quantity = '1'): bool
    {
        // 振る舞いを変える処理
        return $this->inner->addProduct($ProductClass, $quantity);
    }

    public function getCarts(bool $empty_delete = false): array
    {
        return $this->inner->getCarts($empty_delete);
    }

    // 残りの public メソッドも同じシグネチャですべて $this->inner へ委譲する。
    // 委譲を漏らすと親の実装が未初期化のプロパティで動き、Error になる。
}
```

- `decorates` / `decoration_priority` / `decoration_inner_name` 等のサービスキーが使える
  （`app/config/eccube/reference.php` の DefaultsType/InstanceofType に定義あり）。
- **同名サービス ID を `class:` で置き換える**手もあるが、元の振る舞いを残したい拡張はデコレーションが安全。
  元クラスへ依存している箇所を壊さないよう、**型は元サービスを満たすこと**。
- プラグインから包む場合も同じ作法。プラグイン側の `services.yaml` に定義する。

## ツールに委ねる（整形・変換）

整形・型・変換は散文で重複説明せず、ローカルでツールを実行して担保する:

```bash
vendor/bin/rector process --dry-run            # アノテ→PHP8属性、コンストラクタDI 等
vendor/bin/phpstan analyse src                 # 型宣言・静的解析（level 6）
vendor/bin/php-cs-fixer fix                     # PSR-12 整形・ライセンスヘッダ
```

> `npm ci` で husky が有効になると、commit 時は `.husky/pre-commit` が staged な `.php`（`app/Customize` 配下を含む）を php-cs-fixer で整形して add し直す。push 時は `.husky/pre-push` が rector(dry-run)→phpstan を実行する。rector の対象は `rector.php` の `src`・`tests` 等、phpstan は `src/` だけで、どちらも `app/Customize` は検査しない。
> 実行環境は自動で選ぶ。ec-cube コンテナが応答せず、host にも php とその hook が使う `vendor/bin` のツール（commit は php-cs-fixer、push は rector と phpstan）が揃っていなければ、メッセージを出して成功で終わる（`npm ci` だけでは Composer のツールは入らない）。`HUSKY=0` か `ECCUBE_HOOK_RUNNER=skip` で迂回できる。

## よくある間違い

このレイヤの「よくある間違い」は [`eccube-pre-impl`](../eccube-pre-impl/SKILL.md) の「サービス」節に集約している。
全レイヤの注意を 1 か所で読めるようにするため、ここには重複して置かない。
