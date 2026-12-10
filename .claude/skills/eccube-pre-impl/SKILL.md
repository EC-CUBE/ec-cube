---
name: eccube-pre-impl
description: 新規機能の設計・実装を始める直前のチェックリスト。「〜を作りたい」「〜機能を追加したい」「実装する前に確認して」「設計から相談したい」「どう作ればいいか相談したい」「Issue に対応して」「#NNNN を対応して」「この Issue をやって」などと言われたとき、既存コードの調査より先に該当レイヤの規約 Skill を読むよう誘導する。設計フェーズと実装フェーズの橋渡し用。
---

# 実装時の注意（EC-CUBE 4.4・全レイヤ）

**対象**: 新規機能・カスタマイズ・プラグイン開発の設計〜実装着手前
**使い方**: **既存コードの調査・grep より先にこのファイルを読む。** 該当レイヤの節だけ見ればよい。

> レイヤごとに Skill を分けて索引から辿らせる作りでは、入口が発火しても
> **半数が個別 Skill を読まずに回答を終える**ため規約が届かなかった。
> このファイルは全レイヤの注意を 1 か所に集約している（実測: 規約の到達が 3 倍）。

## 0. まず置き場を決める

- 本体へのコントリビュート（Issue 対応・機能追加・バグ修正）なら **`src/Eccube/`** を改修する。
- `app/Customize/` は**店舗のプロジェクト固有コード用**。本体の機能追加には使わない。
- 判別できない依頼なら実装を始める前に確認する（**間違えると成果物がまるごと無駄になる**）。
- 実装したら該当レイヤのテストを書く（`tests/Eccube/Tests/`）。

## 0-1. 全レイヤ共通

- 引数・戻り値に型宣言を付ける（PHPStan level 6）。PHP ファイル先頭のライセンスヘッダは必須。
- Entity のマッピングは PHP8 属性 `#[ORM\...]`。ルーティングは `#[Route]` 属性。
- 実装後: `vendor/bin/phpstan analyse src` と `vendor/bin/php-cs-fixer fix` を通す。
- 実装が一区切りついたら `eccube-review-responsibility` で責務分離・セキュリティを横断点検する。

---

## セキュリティ（認証・認可・CSRF・IDOR）

**触るとき**: 認可・CSRF・IDOR・セキュリティ点検

- ❌ 管理アクションを `%eccube_admin_route%` 配下**以外**に置く → ✅ 配下に置き admin firewall の保護下にする
- ❌ Ajax 専用アクションで XHR 以外も受け付ける → ✅ CSRF 検証に加え **`$request->isXmlHttpRequest()`** を併用し XHR に限定する
- ❌ フロントで `{id}` から取得したエンティティを所有権チェックせず編集/削除（**IDOR**）
- ❌ パスワード変更・退会など重要操作を `IS_AUTHENTICATED_REMEMBERED` で許可
- ❌ 独自 Voter で対象外を `DENIED`、権限不足を `ABSTAIN` で返す → ✅ 対象外は `ABSTAIN`、権限不足は `DENIED`（ABSTAIN は他 Voter の GRANT で通る）
- ❌ 自前でパスワードをハッシュ/平文比較 → ✅ `PasswordHasher` 経由に統一
- ❌ ユーザー入力を Twig で `|raw` 出力 → ✅ エスケープを効かせる（Skill `eccube-twig-template`）
- ❌ ファイル操作を伴う管理ルートを新設して `eccube_restrict_file_upload` を考慮しない → ✅ 遮断対象（`eccube_restrict_file_upload_urls`）に含めるべきか検討する
- ❌ ユーザー指定のパスをそのまま読み書き（**ディレクトリトラバーサル**）→ ✅ `..` を拒否し `realpath()` で解決、許可ベース配下かを検証（手本: `UserDataFileService::tryResolve()`）

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-security/SKILL.md`

## コントローラ

**触るとき**: 画面・ルーティング・アクション

- ❌ コントローラ内に金額/在庫/送料の計算ロジック → ✅ Service に移し、コントローラは結果を受け取るだけ
- ❌ アクション内で `$em->persist()`/`$em->flush()` を直書きして業務処理 → ✅ Service のメソッドに集約
- ❌ 複数アクションに同じ処理をコピペ → ✅ Service の 1 メソッドに共通化
- ❌ 具象クラス型ヒントで密結合 → ✅ インターフェース型ヒント＋コンストラクタ DI
- ❌ 戻り値を捨てた `isTokenValid();` を「CSRF 未検証」と誤読 → ✅ 無効時は例外を投げるので bare 呼び出しで検証は成立する。`if (!isTokenValid())` の false 分岐はデッドコード
- ❌ `#[Template]` 付きアクションが常に再描画されると前提する → ✅ engage するのは配列を返したときだけ。Response/Redirect を返すパスでは描画されない
- ❌ `executePurchaseFlow()` を複数回呼んで 2 回目以降の `FlowResult` を無視する → ✅ 毎回 `hasError()`/`hasWarning()` を同じに分岐させる
- ❌ 配列が来うるリクエスト値を `getString()` でスカラーに強制する → ✅ `InputBag` は非スカラーで例外を投げるので強制できない。`all()` で受けて型を検査する
- ❌ 削除で外部キー違反だけ個別の例外型を catch → ✅ コアは `catch (\Exception)` ＋ `delete_error_foreign_key` に統一。絞るのは正しいがコア非準拠

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-controller/SKILL.md`

## サービス

**触るとき**: 業務ロジック・Service 切り出し

- ❌ Service が Controller を `use` する → ✅ 依存は一方向（Controller → Service）
- ❌ 1 つの Service に無関係な処理を寄せ集める → ✅ 単一責任で分割
- ❌ `Request` を Service に渡す → ✅ 必要な値だけを引数で渡す
- ❌ ループ内で毎回 `flush()` → ✅ まとめて `flush()`（トランザクション境界を意識）
- ❌ `flush()` を確定として扱う → ✅ `TransactionListener` が 1 リクエスト＝1 トランザクションで包み、コミットは `kernel.terminate`。`flush` は SQL 発行のみ
- ❌ `if` の下のロックを「条件付きだからほぼ通らない」と読む → ✅ 条件に使うプロパティが永続化されているか確かめる。非永続（transient）なら DB 読み込み直後は常に `null` で、その分岐は毎回実行される
- ❌ 既存サービスを `#[AsDecorator]` で包む（コアに用例が無く作法が不一致）→ ✅ `services.yaml` で `decorates` ＋ `$inner: '@.inner'` 委譲にする
- ❌ DB を commit してからテンプレートを `dumpFile()` する → ✅ トランザクションの中で DB → ファイルの順。書き出しの失敗は DB ごと戻るが、書き出し後の commit 失敗ではファイルが残る
- ❌ テンプレートを無条件に `dumpFile()` する → ✅ 本文が同じなら書かない（`app/template` の写しが upstream の修正を隠す）
- ❌ 管理画面と CLI で検証や書き出しを別々に実装する → ✅ 同じ `*ContentService` を通し、検証は FormType の submit で行う

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-service/SKILL.md`

## Entity

**触るとき**: エンティティ・テーブル・カラム追加

- ❌ カラムを足したので ALTER マイグレーションを書く → ✅ 属性を足すだけ（`schema:update` が反映）。マイグレーションは INSERT・型変更等に限る
- ❌ CSV 出力対象（`Customer`/`Product`/`Order`）に業務カラムを足して `dtb_csv` に登録しない → ✅ 登録する。認証情報は除く
- ❌ 在庫引当・採番・ポイント付与などの受注処理をエンティティに書く → ✅ PurchaseFlow / Service へ。エンティティは自身の状態から導く計算/判定まで
- ❌ `create_date` / `update_date` を自前の `#[ORM\PrePersist]` でセット → ✅ `SaveEventSubscriber` が自動セットするので二重実装
- ❌ 他エンティティへの関連で親削除時の挙動を未決定 → ✅ FK は既定で削除を止めるので、未指定だと親の削除が FK 違反で失敗する。`onDelete` を指定するか Service 側で後始末する（コアは大半が後者）
- ❌ 金額を int/float で扱う → ✅ DECIMAL は `?string`（getter は `string`）。四則演算は `bcmath`（`bcadd` / `bcmul` / `bccomp`）。スケールは対象カラムの scale に合わせる
- ❌ `@deprecated` なゲッタを未使用と判断して削除する → ✅ CSV 出力項目（`dtb_csv`）のアクセサとして現役のことがあり、削除は仕様変更になる。先に CSV 定義と照合する
- ❌ プロキシ絡みの不具合を「手元で再現しないから誤検知」と判断 → ✅ 対象クラスが未宣言のときだけプロキシが `require` される。先にロードした状態で試す
- ❌ プロパティだけ `?T = null` にしてカラム属性は据え置く → ✅ `nullable: true` が無ければ DB は NOT NULL。上位層で補完する設計は、その経路を通らない永続化で INSERT が落ちる

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-entity/SKILL.md`

## Repository

**触るとき**: 検索・一覧・クエリ

- ❌ 生 SQL の文字列連結・値の直挿し → ✅ QueryBuilder ＋ `setParameter()` バインド
- ❌ Repository に業務ロジックを書く → ✅ データアクセスに徹し、ロジックは Service
- ❌ `ServiceEntityRepository` を直接継承 → ✅ `AbstractRepository<T>` を継承
- ❌ オーバーライドで親と異なるシグネチャ → ✅ 親シグネチャを厳守
- ❌ 画面表示の一覧・関連取得を無制限に全件取得（件数が際限なく増え得る）→ ✅ ページング（Paginator 用に QueryBuilder を返す）か上限を設ける
- ❌ join 先への絞り込みを EXISTS 部分クエリへ移すとき、その別名に掛かっていた既存の制約を引き継がない → ✅ 同じ制約を EXISTS 内に再掲し、集計・出力側の母集団と一致させる
- ❌ 1 対多の範囲絞り込みで下限・上限を独立した EXISTS 2 本に分ける（別々の子行が満たせばヒットしてしまう）→ ✅ 同一の子行に両条件を要求するなら EXISTS 1 本にまとめる
- ❌ `AbstractRepository::save()` 直後に `getId()` 参照 → ✅ `persist()` のみで flush せず id 未採番。`save()`/`delete()` を `#[\Override]` し flush する

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-repository/SKILL.md`

## FormType

**触るとき**: 入力フォーム・バリデーション

- ❌ `getBlockPrefix()` の戻り値型を省略 → ✅ `: string` を付ける
- ❌ 店舗側で既存フォームを拡張するのにコアを直接改変 → ✅ `FormTypeExtension`（app/Customize）で拡張（本体の修正ならコアを直す）
- ❌ 管理画面検索フォームで CSRF 無効化 → ✅ CSRF 保護を保つ
- ❌ 具象クラス依存 → ✅ コンストラクタ DI ＋ 必要なサービスの注入
- ❌ 既存フォームに二重送信防止/楽観ロック用の unmapped hidden を足し、サーバー側で値未送信を即エラー扱い → ✅ 値が空/未送信なら判定をスキップ（プログラム的 POST・既存テスト・外部連携を壊さない後方互換を保つ）
- ❌ 共通 FormType(RepeatedPasswordType 等)を子で使い `options.constraints` を渡す（親が定義した制約が全置換され消える） → ✅ 親の制約一式も再掲して付与する
- ❌ `CollectionType`＋`allow_delete` 欄が上書きテンプレートで未描画 → ✅ 送信キー欠落は空コレクション扱いで既存の子が無警告で全削除。hidden で描画済みを示し、無ければ `PRE_SUBMIT` で `remove()`
- ❌ TextType 系で `empty_data` を省く → ✅ 必須なら `'empty_data' => ''`、任意なら setter を nullable に。空送信は null 化し検証前に setter へ渡る
- ❌ `data_class` が無いから配列にマップされる＝安全、と判断 → ✅ Controller が `createForm()` の第 2 引数でエンティティを渡していれば、そのエンティティへ直接書き込まれる

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-formtype/SKILL.md`

## Twig / テンプレート

**触るとき**: テンプレート・Twig 拡張

- ❌ ユーザー入力・DB 値に `{{ value|raw }}` → ✅ `|raw` を外す。HTML が必要なら出力前にサニタイズ
- ❌ JS の中に `{{ value }}`（HTML エスケープのみ）→ ✅ `{{ value|escape('js') }}`
- ❌ `is_safe => ['html']` を付けた関数内で外部入力を未エスケープ連結 → ✅ `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`
- ❌ HTML を返すフィルタに `is_safe` を付け忘れ → ✅ 付ける（さもないと二重エスケープで `&lt;` 等が表示される）
- ❌ 上書きを `app/template/` 直下に置く / `@admin` 名前空間を付け忘れる → ✅ 正しいサブディレクトリ・名前空間に置く
- ❌ **管理画面テンプレートだから安全**と油断して `|raw` する → ✅ admin 配下も XSS シンク（過去の XSS 修正は管理画面テンプレートに多い）。DB/入力由来の値は admin でも必ずエスケープする
- ❌ テンプレートイベントにエンティティ永続化など業務処理を書く → ✅ 見た目調整のみ。業務は対応するコントローライベントへ
- ❌ inline `<script>` に素の `json_encode` で埋める → ✅ `</script>` で XSS。`|json_encode_safe`（JSON-LD は `|json_ld`）を使う。属性値には不可
- ❌ `on('show.bs.modal', …)` を「BS5 は jQuery 非対応」と書き換える → ✅ 本体は BS5.3 と jQuery を併存させ、jQuery 側にも発火する。実機で確認する
- ❌ 変更しないコアテンプレートを `app/template/` にコピーして置く → ✅ 写しが upstream の修正を隠す。変えるものだけ置く

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-twig-template/SKILL.md`

## アセットビルド（SCSS / JS）

**触るとき**: スタイル・SCSS・JS バンドル・生成物のコミット

- ❌ `.scss` だけ変更してコミットする → ✅ 生成物（`css/*.css` `*.min.css` `*.map`）も同じコミットに含める。含めないと実機のスタイルが変わらない
- ❌ 反映されないので `css/style.css` を直接編集する → ✅ 次のビルドで消える。`scss/` を直して再ビルドする
- ❌ `css/` 配下すべてを生成物と決めつける → ✅ 対応する `.scss` が無いものは手管理ファイルで、再ビルドしても更新されない。`.map` の有無と scss の実在で判別する
- ❌ 「E2E が緑だから生成物は最新」と判断する → ✅ E2E のワークフローは自分で `npm run build` するため、コミット済み生成物が古くても緑になる
- ❌ 部分ファイルを `_` 始まりにしない → ✅ SCSS エントリは自動検出なので、`_` を付けないと単独の CSS として出力され余計な生成物が増える
- ❌ 生成された `css` に手で `@media` を追記する → ✅ `postcss-sort-media-queries` の並べ替えを通らず、次のビルドで消える
- ❌ ace のモードを増やすテンプレートを足したのに `aceFiles` を更新しない → ✅ ビルドは通り、その画面を開いたときだけ壊れる
- ❌ 生成物のパーミッション差分（`.css` は 100755 / `.map` は 100644）に気づかずモードだけ変えてコミットする → ✅ `git diff` でモード変更が出たら戻す
- ❌ ホストとコンテナでビルドを混在させ、sass のバージョン差で無関係な行まで差分が出る → ✅ どちらかに統一する（Docker 推奨）
- ❌ 依存ライブラリの生成物（dist CSS 等）への lint 指摘をそのまま直す → ✅ 手編集できない生成物で、指摘自体が誤検知のこともある。上流の出力を確認する

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-asset/SKILL.md`

## イベント（Subscriber）

**触るとき**: イベント・フック・差し込み

- ❌ `getSubscribedEvents()` を非 static で定義 → ✅ `public static function` にする（さもないと登録されない）
- ❌ イベント名を文字列直書き（`'front.product.index.initialize'`）→ ✅ `EccubeEvents::FRONT_PRODUCT_INDEX_INITIALIZE` 定数
- ❌ autoconfigure 済みなのに services.yaml で手動登録 → ✅ 登録しない（二重発火を防ぐ）
- ❌ EventArgs の第1引数に値を直接渡す → ✅ `['key' => $value]` の連想配列で渡し `getArgument('key')` で取る
- ❌ 優先度を「小さいほど先」と誤解 → ✅ **大きい数値が先**
- ❌ Kernel イベントでサブリクエストを除外し忘れる → ✅ `if (!$event->isMainRequest()) return;`
- ❌ テンプレートイベント／Doctrine イベントに業務ロジックを書き込む → ✅ Service へ委譲し、リスナーは薄く保つ

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-event-subscriber/SKILL.md`

## マイグレーション

**触るとき**: カラム追加の要否判断・型変更・マスタ投入

- ❌ カラム追加で反射的に `ALTER TABLE ... ADD COLUMN` を書く → ✅ Entity 属性を足すだけ。`schema:update --force` が反映する
- ❌ `migrations:diff` で ALTER を自動生成する → ✅ `migrations:generate` の空雛形に、INSERT・型変更など `schema:update` で扱えない分だけ手書きする
- ❌ マイグレーションでテーブルを"新規定義"してスキーマの源泉にする → ✅ 源泉は Entity 属性
- ❌ INSERT・構造変更でガードなし → 再実行や環境差で失敗。✅ 存在チェックで冪等にする
- ❌ `down()` 未実装 → ロールバック不能。✅ `up()`/`down()` を対で実装

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-migration/SKILL.md`

## 受注処理（PurchaseFlow）

**触るとき**: 受注処理・送料・在庫・ポイント

- ❌ 在庫引当・採番・ポイント付与・送料/値引き計算をコントローラや汎用 Service に直書き → ✅ 該当 Processor/Validator を拡張する
- ❌ 検証なのに ItemHolderPreprocessor、明細付与なのに Validator、と取り違える → ✅ パイプライン表で役割に合うコンポーネントを選ぶ
- ❌ Preprocessor で明細を追加しっぱなし（再実行で多重化） → ✅ `setProcessorName(self::class)` で印を付け、毎回削除→再追加で冪等にする
- ❌ 値引きで合計金額を超える明細を作る → ✅ 利用可能額まで丸めるかスキップし `ProcessResult::warn()` を返す
- ❌ 金額を float / `+`・`*` で計算 → ✅ `bcadd`/`bcsub`/`bcmul`/`bccomp` を使う
- ❌ `Cart` でも `getShippings()` / `getCustomer()` を呼ぶ → ✅ `instanceof Order` でガード（Cart には Shipping もポイントも無い）
- ❌ PurchaseProcessor の `rollback()` を実装し忘れる → ✅ `prepare()` の逆操作（在庫戻し等）を必ず実装する
- ❌ 属性で実行順を制御する／YAML タグと属性を両方付ける → ✅ 順序は YAML タグの `priority`（降順）。登録はどちらか一方（既定はコア=YAML / プラグイン=属性、順序が要るならプラグインも YAML）
- ❌ `execute()` を override して自前 try-catch → ✅ `validate()` だけ実装し `InvalidItemException` を投げる。中断は Holder 側
- ❌ 送料無料を商品単位の性質として扱う → ✅ `DeliveryFeeFreePreprocessor` はカート合計と `BaseInfo` の閾値を比べる**カート全体の条件**。確定前の商品ページでは判定できないので出さない

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-purchase-flow/SKILL.md`

## プラグイン

**触るとき**: プラグイン全体・PluginManager

- ❌ 雛形を手で一から作る → ✅ `bin/console eccube:plugin:generate <name> <code> <ver>` で骨組みを生成し、不要分を削る
- ❌ `composer.json` に `extra.code` が無い → ✅ 必須。無いと install で失敗
- ❌ PluginCode に `-` を使う → ✅ `^\w+$`（英数字・アンダースコアのみ）
- ❌ install しただけで動くと思う → ✅ install 直後は無効。`eccube:plugin:enable --code=...` で有効化
- ❌ エンティティトレイトに `#[EntityExtension(Target::class)]` を付け忘れ → ✅ 付けないとプロキシに乗らない
- ❌ トレイト追加後にプロキシ再生成を忘れる → ✅ `bin/console eccube:generate:proxies`
- ❌ 「無効化したプラグインは読み込まれない」と考える → ✅ `registerBundles()` は DB を見ず `app/Plugin` 直下の `bundles.php` を全て `require` する
- ❌ `eccube:plugin:*` の終了コード `0` で完了扱いにし、そのままアクセスを受ける → ✅ 続けて `eccube:cache:build`。分離した構成ではコンテナ未生成で 500
- ❌ プラグインが実行時に `app/PluginData` へ書く → ✅ `eccube_runtime_dir` 配下か DB へ。`app/PluginData` はレーン S

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-plugin/SKILL.md`

## メール

**触るとき**: メール送信・テンプレート

- ❌ コントローラで `MailerInterface` を直接呼んで `Email` を組み立てる → ✅ `MailService` の送信メソッドに集約する
- ❌ 差出人・返信先をハードコードする → ✅ `BaseInfo` の `email01`（From/Bcc）/ `email03`（ReplyTo）/ `email04`（ReturnPath）を使う
- ❌ 宛先に生の文字列を `->to($email)` で渡す → ✅ `convertRFCViolatingEmail($email)` を通す
- ❌ 件名・本文を PHP 内で文字列連結する → ✅ `MailTemplate` ＋ Twig（`render()`）で組み立てる
- ❌ プレーンテキストメール twig を素で書く / 通常の HTML エスケープをかける → ✅ `{% autoescape 'safe_textmail' %}` で囲む
- ❌ HTML メール用に送信メソッドへ分岐を足す → ✅ 同名 `*.html.twig` を置けば `getHtmlTemplate()` が自動で multipart 化する
- ❌ 送信失敗で例外を投げて受注処理を止める → ✅ `TransportExceptionInterface` を catch して `log_critical` で記録（既存の方針に合わせる）
- ❌ `MailService` 内で `flush()`／会員系メールを `MailHistory` に残す → ✅ persist まで。履歴の関連は `Order` と `Creator` のみ
- ❌ 店舗側でコアの `Mail/*.twig` を直接書き換える → ✅ `app/template/<コード>/Mail/` で上書きする（本体の修正ならコア側を直す）
- ❌ 送信前のイベント dispatch を省く → ✅ プラグインの差し替え口として `EccubeEvents::MAIL_*` を必ず発火する

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-mail/SKILL.md`

## CSV 入出力

**触るとき**: CSV 入出力

- ❌ `fgetcsv` / `fputcsv` を直書きする → ✅ `CsvImportService` / `CsvExportService::fputcsv()` に乗る（数式の無害化も効く）
- ❌ 文字コード・区切り文字をハードコードする → ✅ `EccubeConfig` の `eccube_csv_export_*` / `eccube_csv_import_*` を使う
- ❌ エクスポートで全件を配列に貯めて一括出力する → ✅ `StreamedResponse` ＋ `exportData()` のページング（100 件ずつ `em->clear()`）で逐次出力
- ❌ 出力項目をコントローラに `if` で羅列する → ✅ `dtb_csv` 定義（`field_name` / `sort_no` / `enabled`）で表現し `getData()` に引かせる
- ❌ インポートで自前エンコーディング判定や全行読み込みをする → ✅ `CsvImportService`（stream filter 自動適用・Iterator）に任せ 1 行ずつ処理
- ❌ インポートをトランザクション無しで `flush()`／一時ファイルを残す → ✅ `beginTransaction`〜`commit`/`rollback` で囲み `removeUploadedFile()` する
- ❌ 出力項目追加のためにコアの export 処理を改変する → ✅ `ADMIN_*_CSV_EXPORT*` イベントを購読して `ExportCsvRow` に列追加
- ❌ `mtb_csv_type` へ `discriminator_type` なしで INSERT する → ✅ STI なので必ず指定する（Skill `eccube-migration`）

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-csv/SKILL.md`

## コンソールコマンド

**触るとき**: コンソールコマンド・バッチ

- ❌ `execute()` に業務的な計算・判定・複数 Repository 横断処理を直書き → ✅ Service／Repository へ委譲し、コマンドは入出力と終了コードに徹する
- ❌ コンストラクタで `parent::__construct()` を呼び忘れる → ✅ コマンドでは必須（呼ばないと実行時エラー）
- ❌ サービス定義に手書きで `console.command` タグを足す → ✅ `#[AsCommand]` ＋ `autoconfigure` 任せ（手動登録不要）
- ❌ `execute()` の戻り値を書かない／`void` にする → ✅ `int` を返す（`0` 正常 / `1` 失敗 / `2` 引数不正 / `3` 完了したが手動操作が必要）
- ❌ キャッシュ削除に失敗しても `$io->error()` を出して `return 0` → ✅ `3`（`EXIT_MANUAL_ACTION_REQUIRED`）と必要な操作の案内を返す
- ❌ コンテンツの書き込みを `new`/`edit` に分ける・`--dry-run`/`--format=json` が無い → ✅ `apply`（upsert）＋ `ContentCommandTrait`（鍵の差し替え等は別の契約）
- ❌ ループ内で毎回 `flush()` してバッチが遅い → ✅ バッチサイズごとにまとめて `flush()`、端数も最後に flush
- ❌ 「Symfony Scheduler で定期実行」と推測で書く → ✅ コアに機構は無い。OS の cron から `bin/console` を叩く前提で冪等に作る
- ❌ コマンド名を独自の命名で付ける → ✅ `eccube:` 接頭辞のコロン区切り（既存コマンドに倣う）
- ❌ `Process` を既定のまま長時間 subprocess を実行 → ✅ cwd に `kernel.project_dir`、`setTimeout(null)`（既定60秒で cache:build 等が kill される）

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-command/SKILL.md`

## 権限レーン（Web サーバー / CLI の書き込み分離）

**触るとき**: 実行時にファイルへ書く処理・キャッシュ・`bin/console` の実行ユーザー

- ❌ リクエスト処理中に `app/template` / `html/user_data` / `.env` / `var/build` へ書く → ✅ CLI コマンド化し、管理画面は読み取り専用モードで代替コマンドを案内する
- ❌ 実行時の一時ファイルを `kernel.cache_dir` や `var/` 直下に作る → ✅ `eccube_runtime_dir` 配下（レーン W）に置く
- ❌ `cache:clear --no-warmup` を分離した構成で実行する → ✅ `eccube:cache:build`。コンテナが再生成されず次のリクエストで 500 になる
- ❌ prod で `var/runtime/{env}/twig` を消して反映したつもりになる → ✅ 優先されるのは `var/build/{env}/twig`。`eccube:cache:build`
- ❌ `is_writable()` で Web サーバーから書けるかを判定する → ✅ 実行ユーザーの可否しか分からない。`PermissionDiagnostic` に任せる
- ❌ `mkdir($dir, 0777)` / `umask(0000)` を書く → ✅ `0755`。umask は `ECCUBE_UMASK` で運用側が決める
- ❌ 書き込み先を増やしたのに `PermissionRequirementProvider` へ登録しない → ✅ 登録しないパスは診断されない
- ❌ `www-data` をコード・設定・テストに固定する → ✅ 環境ごとに異なる。所有者から実測し、テストは所有者 +1 等の相対値で書く
- ❌ WARN だけの診断結果を「分離できている」と読む → ✅ `.web_server != null` と uid の不一致まで確認する
- ❌ root で `bin/console` を実行して権限エラーを回避する → ✅ 対象レーンの所有者で実行する。root 所有のファイルは双方から書けなくなる

> レーンの判断基準・実行ユーザーの選び方・診断の読み方: `.claude/skills/eccube-permission-lanes/SKILL.md`

## PHPUnit テスト

**触るとき**: PHPUnit テスト

- ❌ HTTP クライアント・URL・Entity を自前で用意する → ✅ 親クラスの `$this->client`、`$this->generateUrl()`、`createXxx()` ヘルパを使う
- ❌ 支払方法のテストで `find(1)` 等の ID 前提 → ✅ `Generator::createPayment()` で sort_no・利用条件を明示し `assertSame()` で固定する
- ❌ ステータス値のハードコーディング（`if ($status == 1)`）→ ✅ 定数（例: `OrderStatus::NEW`）を使う
- ❌ 回帰テストがゲートになるか確かめない → ✅ 修正を外して落ちるか実測する。`failOnWarning` が無いので Warning では落ちず、戻り値を assert する
- ❌ テストのプロパティを未宣言で代入／非 nullable で宣言 → ✅ nullable で宣言（`cleanUpProperties()` の null 代入で `TypeError` になる）
- ❌ HTML パートを持たないメールに `assertEmailHtmlBodyNotContains()` → ✅ `assertNull($Message->getHtmlBody())`。前者は必ず通る空振りになる
- ❌ ローカルだけ 500 のテストを自分の変更のせいに帰属 → ✅ `createFormData()` が送らない列で非 nullable setter に `null` が入る
- ❌ 依存ライブラリの例外メッセージを全文アサート → ✅ 版差で変わらない部分だけ含有判定する。上流はマイナー更新で書式を足すので、lock 更新だけで全マトリクスが落ちる
- ❌ `strpos()` の結果を順序比較にそのまま使う → ✅ 見つからないと `false` が `0` 扱いで空振りする。比較前に双方の存在を assert する
- ❌ 悲観ロックを使う処理を PHPUnit のテストで書く → ✅ test は `TransactionListener` 無効で `TransactionRequiredException` になる。E2E で書く（#7016）

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-phpunit/SKILL.md`

## E2E（Playwright）

**触るとき**: E2E（Playwright）

- ❌ `waitForTimeout(固定ms)` で同期を取る → ✅ web-first assertion で「状態」を待つ。外部 JS 由来の待機だけ例外とし、理由をコメントに書く
- ❌ `front-*` spec で管理者ログイン済みを前提にする → ✅ front は未認証 state。spec 内でログインするか admin 経由で会員作成する
- ❌ 一覧の件数や先頭行（`tr:first-child`）に依存する → ✅ 先行テストや retry で件数も並び順も変わる。件数は正規表現、行は ID で特定（`mode: 'serial'` での固定化は 1 件の失敗で後続が全滅）
- ❌ セレクタが複数要素にマッチ（strict mode violation）→ ✅ `.first()` か `data-*` 属性で一意化する
- ❌ テスト境界で管理者セッションが切れて 401 → ✅ `ensureAdminLoggedIn()` 等で再ログインしてから操作（`admin-basicinfo.spec.ts` 修正例）
- ❌ retry でプラグイン/データが残留し再失敗 → ✅ `beforeEach`/`afterEach` で cleanup（無効化 → 削除 → ディレクトリ削除）
- ❌ パスワードを見た目の文字数で作る → ✅ NFKC 正規化後で 15 文字以上か数える（min15。`[...str.normalize('NFKC')].length` で確認。#6488）
- ❌ 新規 spec を作ったのに CI で実行されない → ✅ `e2e-test.yml` の `suite:` 配列にファイル名（`.spec.ts` 抜き）を追加する
- ❌ 複数スイートが一斉に落ちたのを spec の不具合として追う → ✅ `setup-fixtures.php` は try-catch 無しの直列実行で、Fatal 以降のフィクスチャが未生成になる。ログ末尾の完了行を先に見る
- ❌ 更新直後の値を任意の画面から読む → ✅ `APP_ENV=e2e` は結果キャッシュ有効（dev/test は無効）で最大 10 秒古い。`enableResultCache` しない画面から読む（#7016）

> 実装パターン・コード例・実行方法: `.claude/skills/eccube-e2e/SKILL.md`

---

## 典型パターン（複数の節にまたがるもの）

| やりたいこと | 読む節 |
|-------------|-------|
| 会員に項目を追加 | Entity → マイグレーション → FormType → コントローラ → Twig |
| プラグインに管理画面を追加 | プラグイン → コントローラ → セキュリティ → FormType → Twig |
| 商品検索を拡張 | Repository → コントローラ → FormType |
| 注文確定時に処理を追加 | 受注処理 → イベント |
| 管理画面 CSV 出力 | CSV 入出力 → コントローラ → セキュリティ |

## 実行・確認方法

設計相談から始まったセッションで、最初の tool call がこの SKILL.md の読み込みであることを確認する。
「まず既存実装を確認します」だけで終わっていれば、この Skill の手順が守られていない。
