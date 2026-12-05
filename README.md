# Kurage 建設業許可 期限管理（kkensetsu）

建設業許可の許可日と決算月から、有効期間の満了日・更新申請の期限・決算変更届の期限を計算し、顧客ごとの許可をまとめて管理する PHP です。2つの画面でできています。

- `php/kkensetsu.php` … だれでも使える期限の計算と、47都道府県の更新の窓口（1ファイル・データベース不要）
- `php/kkensetsu_kanri.php` … 事務所の管理画面。許可を保存し、期限の近い順の一覧・提出済みの記録・期限前のメール通知・カレンダー購読・CSV の取り込みと書き出し（PHP＋SQLite）

公開: https://kurage.exbridge.jp/kkensetsu.php/ （計算）・https://proto.exbridge.jp/kkensetsu/ （管理画面のデモ。毎日0時に見本へ戻る）

## できること

- 有効期間の満了日（許可日から5年目を経過する日の前日。満了日が休日でも動かない）
- 更新申請の期限（満了日の30日前。行政機関の休日に当たるときは直後の開庁日）
- 次の決算変更届の期限（事業年度経過後4か月以内。休日なら翌開庁日）
- 期限の状態（期限切れ・近い・余裕あり）と、期限の近い順の一覧。期限を `.ics` で書き出し（14日前の通知つき）
- 47都道府県ごとのページ（`/p/23/` など）：更新の窓口・手数料の納め方・電子申請（JCIP）の受付・公式の手引きへのリンク
- `sitemap.xml`・`robots.txt`・`llms.txt`

計算はブラウザの中だけで行い、入力した許可日・決算月はサーバーへ送りません。

## 根拠

- 建設業法 第3条第3項・第4項、第11条第2項
- 建設業法施行規則 第5条
- 建設業法施行令 第4条、地方公共団体の手数料の標準に関する政令
- 行政機関の休日に関する法律 第1条・第2条
- 国土交通省関東地方整備局「建設業許可申請・変更の手引き」（満了日の数え方・休日の扱い）

## しないこと

申請書の作成・提出の代行はしません（行政書士の業務です）。計算は目安で、受付と必要書類は許可行政庁の手引きによります。

## 置き方

PHP 8.1 以上と SQLite（pdo_sqlite）が使えるレンタルサーバーに置きます。常駐プロセスや外部の API は要りません。

1. 計算画面：`php/kkensetsu.php` と `data/prefs.json`（`kkensetsu_prefs.json` の名前で同じ場所に）を置き、`SITE` / `BASE` 定数を自分の URL に変える。
2. 管理画面：`php/kkensetsu_kanri.php` と `php/kkensetsu_data/`（中の `.htaccess` で外から読めないようにしてある）を置き、`php/kkensetsu_config.php.example` を `kkensetsu_config.php` に写して合言葉・通知先・cron の鍵を書く。`kkensetsu_data/` はサーバーから書き込めるようにする。
3. 通知：サーバーの cron で1日1回 `kkensetsu_kanri.php?cron=鍵` を呼ぶ（期限の90/60/30/14/7日前と期限切れを1通にまとめて送る。同じ知らせは2度送らない）。
4. カレンダー：管理画面の「取り込み・通知」にある購読 URL を Google カレンダーなどに追加する。

## AI に読ませる窓口（MCP）

管理画面に登録した許可の期限を、Claude Code / Claude Desktop / Codex などの AI から読めます。できるのは読むことだけです（登録・変更・提出済みの記録・通知はできません）。

- `kensetsu_permits` … 次の期限（更新申請・決算変更届）の近い順の一覧。何日以内か・会社名などで絞る
- `kensetsu_permit` … 1件の中身（期限の一覧・連絡先・メモ・提出済みの記録）

1. サーバー：`kkensetsu_config.php` の `api_token` に32字以上の合言葉を入れる（`php -r "echo bin2hex(random_bytes(32));"`）。空なら窓口は閉じていて 404 を返します。
2. 手元の PC：`kkensetsu_mcp.php`（1ファイル・PHP の curl だけ使う）を置いて登録する。

```
claude mcp add kkensetsu -e KK_URL=https://example.co.jp/kkensetsu/kkensetsu_kanri.php -e KK_TOKEN=（合言葉） -- php /path/to/kkensetsu_mcp.php
```

呼び出しは `kkensetsu_data/api_log.jsonl` に残ります（日時・AI の名前・件数だけ）。合言葉の違う呼び出しは 0.3 秒待たせて 401 を返します。

## データの更新

- 国民の祝日：内閣府の `syukujitsu.csv` が翌年分を公表したら、`kkensetsu.php` の `HOLIDAYS` と `HOLIDAYS_UNTIL`、`kkensetsu_kanri.php` の `HOLIDAYS` に足す（それより先は土日と年末年始だけで判定する）
- 都道府県の窓口・納め方：`data/prefs.json`（各都道府県の公式ページで確認した値と確認日）

## 確かめ方

- `scripts/check_calc.py` … 休日のずれ・和暦・2月29日を含む既知の答えと、計算画面の結果を突き合わせる
- `scripts/check_kanri.py` … 管理画面（demo 設定）で、登録・提出済みの記録・CSV の取り込みと書き出し・カレンダー購読・CSRF を一通り操作して確かめる

## ライセンス

MIT
