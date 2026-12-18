# AI エージェント向けドキュメントの管理

> AGENTS.md から移した内容（「本ファイル」などの指示語を `AGENTS.md` に置き換え、索引表に 2 行を足した）。定義ファイル・Skill を足したり直したりするときに読む。

## 参照の向き

**参照方向は一方向のみ**（循環参照を避けるため）:

- `CLAUDE.md` / `GEMINI.md` は、`AGENTS.md` を参照する薄いポインタです（下流）。
- `AGENTS.md` は `CLAUDE.md` / `GEMINI.md` を参照し返しません（上流）。
- レイヤ別規約は各 Skill 本文（`.claude/skills/<name>/SKILL.md`）が末端で、上流を参照し返しません。

## AI 向けドキュメント インデックス（定義ファイルと読み込み）

AI エージェント向けの情報は、`AGENTS.md` を**正典（ハブ）**とし、周辺の定義ファイルはすべて `AGENTS.md` へ収斂します。所在の一覧は次の通り。

| ファイル | 役割 | 主な読み手 |
|---|---|---|
| `AGENTS.md` | ベンダー中立の正典。毎回要る規約・ドメイン知識・Skill 索引の入口 | 全エージェント＋人間。`AGENTS.md` をネイティブに読むツール（Cursor / GitHub Copilot / Codex CLI / Google Antigravity 等）はこれを直接参照する |
| `CLAUDE.md` | 薄いポインタ（`@./AGENTS.md`）。Claude Code は `CLAUDE.md` をネイティブに読むため | Claude Code |
| `GEMINI.md` | 薄いポインタ。Gemini CLI は Skill 非対応のため索引経由で `SKILL.md` へ誘導 | Gemini CLI |
| `llms.txt` | 外部 LLM・クローラ向けの英語サマリ（llmstxt.org 準拠。公開 URL 前提） | LLM クローラ・外部 LLM |
| `.claude/skills/<name>/SKILL.md` | レイヤ別の詳細規約（末端）。`.codex/skills`・`.agents/skills` は symlink 共有 | Skill 対応ツール（詳細は「Skill の配置と各ツールの読み込み」節） |
| `docs/ai-agent-docs.md`（このファイル） | エージェント向けファイル・Skill を足す・直すときの方針 | 管理する人間・エージェント |
| `docs/permission-lanes.md` | 権限分離環境・代替 CLI・コンテンツの Git 管理（該当作業のときだけ読む） | 運用者・エージェント |

### 定義ファイルを増やすときの原則

- **ポインタ定義ファイルは「`AGENTS.md` をネイティブに読まないツール」にだけ置く。** それ以外は正典を二重に指すだけの冗長ファイルになるため作らない。
  - 必要な例: Claude Code → `CLAUDE.md`、Gemini CLI → `GEMINI.md`（いずれも `AGENTS.md` をネイティブに読まない）。
  - 不要な例: **Cursor / GitHub Copilot / Codex CLI は `AGENTS.md` をネイティブに読む**ため、`.cursor/rules/*` や `.github/copilot-instructions.md` は追加しない。
- 新しい定義ファイルを足すときは、上のインデックス表にも 1 行追加し、所在を本節で一元管理する。
- 設計思想・アーキテクチャの詳細文書（`DESIGN.md` / `ARCHITECTURE.md`）は現状未整備。整備する場合も `AGENTS.md` はハブに留め、詳細はそれらへリンクして本節の表に追記する。

## Skill の書き方

**Skill に書いてあるもの**: 見ても分からない罠・理由・EC-CUBE 固有の判断基準。
**Skill に書いていないもの**: 設定ファイルや `src/Eccube/` を見れば分かること（リンターが強制する規約など）。

> 規約は必要になった時点で `.claude/skills/eccube-<name>/SKILL.md` を 1 ファイル追加して足す（`.codex`/`.agents` は symlink で自動共有）。
> 各ファイルは frontmatter（`name` / `description`）＋本文の順で書き、本文は「対象／基本ルール／実装パターン／実行・確認方法」の構成を推奨する（推測を載せず、必ず `src/Eccube/` の実コードで裏取りする）。「よくある間違い」は `eccube-pre-impl` に書き、レイヤ Skill には誘導だけを置く。

**Skill 命名規則**: **`eccube-` 接頭辞を必ず付ける**（`eccube-controller` / `eccube-service` / `eccube-phpunit`）。
接頭辞の後ろは、自動発火するレイヤ規約系はトピック名、
人が明示的に実行するアクション系は動詞前置（`eccube-review-responsibility`）とする。

接頭辞を付ける理由は、**AI ツールの組み込みスラッシュコマンド・組み込み Skill との名前衝突を避ける**ため。
`plugin` は Claude Code 組み込みの `/plugin`（プラグイン管理 UI）と完全一致し、
本リポジトリを開いている間は組み込みコマンドへ到達できなくなっていた（#6978）。
`entity` `mail` `service` `command` のような汎用語は将来同じ問題を起こすため、
1 件ずつ例外対応せず全 Skill を `eccube-` 名前空間に入れる。接頭辞だけで衝突回避と
ピッカーでの一括絞り込みは足りるので、`-dev` のような接尾辞は付けない。

**「よくある間違い」を書き足すときの歯止め**: 追記先は `eccube-pre-impl` の該当レイヤ節。検証やレビューで得た知見を追記していくと、
放置すれば際限なく伸び、個別事例が一般則の顔で並ぶ。次の 3 点を守る。

- **一般化テスト**: 固有のメソッド名・列名・テーブル名を消しても項目が成立するか確認する。
  成立しないものは Skill に書かない（そのレイヤ全体に効く規約ではなく、特定の調査結果である）。
  成立するなら例示を削って一般則だけ残す。固有名を残すと、無関係な箇所へ誤って適用される。
- **上限**: 1 レイヤ節あたり 10 項・1 項 120 字程度に収める。超えたら**追記ではなく既存項への統合か削除**を選ぶ。
- **頻度順**: 踏まれやすいものを上に置く。読み手の注意は前方に効くため、頻度順でないリストは下位が実質死ぬ。

この歯止めは**追記するときに適用する**。現在は `eccube-pre-impl` の全レイヤ節が 10 項以内に収まっている。
超過の有無は次で確認できる。

```bash
awk '/^## /{if(n)printf "%-34s 項数=%-3s 最長=%s\n",s,n,m; s=substr($0,4); n=0; m=0}
     /^- /{n++; if(length>m)m=length}
     END{if(n)printf "%-34s 項数=%-3s 最長=%s\n",s,n,m}' \
  .claude/skills/eccube-pre-impl/SKILL.md | awk '$2!="項数=0"'
```

## Skill の配置と各ツールの読み込み

Skill（`SKILL.md`）の形式は Claude Code / Cursor / Codex / Antigravity で共通です。
ただしツールごとに読み込むディレクトリが異なるため、正本 `.claude/skills/` を各ツールのディレクトリへ symlink で共有しています。

| ツール | 読み込むディレクトリ |
|--------|----------------------|
| Claude Code | `.claude/skills/`（正本） |
| Cursor | `.cursor/skills/` ＋ 互換で `.claude/skills/` `.codex/skills/` も読む。root `AGENTS.md` も自動ロード |
| Codex CLI | `.codex/skills/`（→ `.claude/skills` への symlink）＋ root `AGENTS.md` |
| Google Antigravity | `.agents/skills/`（→ `.claude/skills` への symlink）＋ `AGENTS.md` |
| Gemini CLI | Skill 非対応。`GEMINI.md` 経由で `AGENTS.md` と `.claude/skills/*/SKILL.md` を参照 |

各 Skill の本文は `.claude/skills/<name>/SKILL.md` が直接保持します（薄いスタブと本文を分ける二層は廃止）。
`.codex/skills` `.agents/skills` は `.claude/skills` への **symlink**（`../.claude/skills`）で、正本は常に 1 つ。
コピー同期スクリプトや同期 CI は不要です（Windows で symlink を扱うには git の symlink サポート＝`core.symlinks=true` や Developer Mode が前提）。
