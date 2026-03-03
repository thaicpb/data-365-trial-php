# data365 SNS トライアル

[data365](https://data365.co) APIを使ったSNSデータ収集のトライアルプロジェクト。
X（Twitter）・Facebook・TikTok・Instagramの投稿を取得する。

## セットアップ

```bash
cp .env.example .env   # .env に ACCESS_TOKEN を設定
composer install
```

## クリップ設定

`clips.csv` を編集する。各行がひとつのクリップで、検索キーワードを指定する。

```
id,keyword,ignore_keyword
36586,"キーワード1,キーワード2","除外ワード"
```

## 実行コマンド

### SNSごとに実行

| コマンド | 説明 |
|---|---|
| `composer x` | X — ランダムで1件のクリップを実行 |
| `composer x:all` | X — 全クリップを実行 |
| `composer facebook` | Facebook — ランダムで1件のクリップを実行 |
| `composer facebook:all` | Facebook — 全クリップを実行 |
| `composer tiktok` | TikTok — ランダムで1件のクリップを実行 |
| `composer tiktok:all` | TikTok — 全クリップを実行 |
| `composer instagram` | Instagram（キーワード検索）— ランダムで1件 |
| `composer instagram:all` | Instagram（キーワード検索）— 全クリップ |
| `composer instagram:hashtag` | Instagram（ハッシュタグ検索）— ランダムで1件 |
| `composer instagram:hashtag:all` | Instagram（ハッシュタグ検索）— 全クリップ |
| `composer tiktok:hashtag` | TikTok（ハッシュタグ検索）— ランダムで1件 |
| `composer tiktok:hashtag:all` | TikTok（ハッシュタグ検索）— 全クリップ |

### 全SNS並列実行（X・Facebook・TikTok・Instagramキーワード）

```bash
composer all
```

### `:skip` オプション

末尾に `:skip` を付けると API updateステップ（API 1）をスキップし、キャッシュ済みデータのみ取得する。

```bash
composer x:all:skip
composer all:skip
```

## 出力ファイル

結果は `src/{sns}/results/{timestamp}/` に保存される。

| ファイル | 内容 |
|---|---|
| `result_{clip_id}_{timestamp}.json` | 各クリップの投稿一覧 |
| `summary.json` | バッチ全体の統計（処理クリップ数・消費クレジット・取得投稿数） |

クレジット使用履歴は `usages/{sns}_api_usage.json` に追記される。
