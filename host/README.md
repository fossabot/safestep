# SafeStep AI - Docker Compose deployment

## 構成

- PHP 8.3 + Apache (`php:8.3-apache-bookworm`)
- MariaDB 11.4 (`mariadb:11.4`)
- Docker volume `db_data` にDBデータを永続化
- `restart: unless-stopped` で常時稼働を想定
- DBはCompose内部ネットワークのみ。ホスト側へ3306番を公開しません。
- PHP設定ファイルはWeb公開ディレクトリ外の `/var/www/private/config.php` に読み取り専用でマウントします。

## 重要：既存DBを先にバックアップ

このアーカイブには `host/` のWebアプリケーションのみが含まれ、元の `safestep_private/config.php` とMySQLデータベースのダンプは含まれていません。
そのため、元環境のDB接続情報・ログイン情報・APIキーは、元環境から安全に移してください。新規の認証情報を設定すると、既存クライアント側のAPIキー等も更新が必要になる場合があります。

元のMySQLで、まずバックアップを取得してください（DB名は実際の値に置き換えます）。

```bash
mysqldump -u <DB_USER> -p --single-transaction --routines --triggers <DB_NAME> > safestep-backup.sql
```

既存の `events` テーブル定義を必ず確認してください。`database/init/001-create-events.sql` は、添付PHPコードから読み取れる列をもとにした新規構築用の初期スキーマです。元DBに既存テーブルがある場合は、元DBのスキーマを優先してください。

## Raspberry Pi 5への配置

1. Raspberry Pi OS 64-bit (ARM64) を用意し、Docker Engine と Docker Compose plugin をインストールします。
2. このフォルダーをPiへコピーし、作業ディレクトリを `SafeStepAI-docker` にします。
3. `.env.example` を `.env` にコピーし、値を設定します。
4. `private/config.php` はコンテナ外・Web公開領域外に置きます（Composeが読み取り専用でマウントします）。
5. DBバックアップを移行する場合は、下記「既存DBの復元」を参照してからWebを起動します。

```bash
cp .env.example .env
mkdir -p logs/apache
```

`.env` の `DB_PASSWORD` と `DB_ROOT_PASSWORD` は別々の長いランダム値に変更してください。`.env` はGit等へコミットしないでください。

ログインパスワードのハッシュを生成する例：

```bash
docker run --rm php:8.3-cli php -r 'echo password_hash("ここにログインパスワード", PASSWORD_DEFAULT), PHP_EOL;'
```

出力されたハッシュを `.env` の `APP_PASSWORD_HASH` に設定します。bcrypt等のハッシュには `$` が含まれるため、`.env` では必ずシングルクォートで囲んでください（例：`APP_PASSWORD_HASH='$2y$...'`）。`APP_USERNAME` にはログインユーザー名を設定します。`API_KEY` はイベント送信元が送る `X-API-Key` と一致させます。

## private/config.php

`.env` の値をPHPから読み込む設定ファイルです。通常はそのまま利用できます。

```php
<?php
declare(strict_types=1);

return [
    'db_host' => getenv('DB_HOST') ?: 'db',
    'db_name' => getenv('DB_NAME') ?: 'safestep',
    'db_user' => getenv('DB_USER') ?: 'safestep',
    'db_pass' => getenv('DB_PASSWORD') ?: '',
    'username' => getenv('APP_USERNAME') ?: '',
    'password_hash' => getenv('APP_PASSWORD_HASH') ?: '',
    'api_key' => getenv('API_KEY') ?: '',
];
```

元システムの `safestep_private/config.php` にあるキー名は、PHP側で使用している `db_host`, `db_name`, `db_user`, `db_pass`, `username`, `password_hash`, `api_key` です。値を移行する際に取り違えないでください。

## 既存DBの復元

既存DBのフルダンプを使う場合、初期化SQLによる仮テーブル作成を避けるため、初回起動前に次のファイルを一時的に別の場所へ移動します。

```bash
mkdir -p database/init.disabled
mv database/init/001-create-events.sql database/init.disabled/
```

DBだけ起動します。

```bash
docker compose up -d db
docker compose ps
```

ダンプをインポートします（`safestep-backup.sql` をPi上に配置し、`.env` のDB名・ユーザー名に合わせてください）。

```bash
docker compose exec -T db sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' < safestep-backup.sql
```

インポート後、`events` の列・インデックス・文字コードが元環境と一致することを確認してください。元DBをフルダンプから復元した場合、`001-create-events.sql` を戻す必要はありません。ただし、ダンプが端末管理機能（`devices` など）の追加前のものである場合は、次の「既存DBへの端末管理テーブルの追加」を実施してください。

## 既存DBへの端末管理テーブルの追加（002）

`database/init/` のSQLは、DBボリュームが**空の初回起動時にしか**実行されません。端末管理・heartbeat・レポート機能の追加前から使っているDBでは、`devices`、`device_settings`、`device_status` が存在せず、`/admin.php` と `/api/device/heartbeat.php` などがエラー（HTTP 500）になります。次のコマンドで手動適用してください（`CREATE TABLE IF NOT EXISTS` のため繰り返し実行しても安全で、`events` には触れません）。先にバックアップを取得してください。

```bash
docker compose exec -T db sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' < database/init/002-device-management.sql
docker compose exec -T db sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE" -e "SHOW TABLES;"'
```

## 新規DBで起動する場合

既存DBを復元しない場合は、同梱の初期化SQLをそのまま使います。

```bash
docker compose up -d --build
docker compose ps
docker compose logs -f
```

ブラウザーで `http://<Raspberry-PiのIPアドレス>:8080/` を開きます。

## 動作確認

イベントAPI（APIキーは実際の値に置換）：

```bash
curl -i -X POST http://<Raspberry-PiのIPアドレス>:8080/api/event.php \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: <API_KEY>' \
  -d '{"device_name":"device_01","occurred_at":"2026-11-06 10:00:00","track_id":1,"direction":"UP","is_reverse":0}'
```

成功時はHTTP 201と `{"ok":true}` が返ります。ダッシュボードと分析APIはログインセッションが必要です。

ログ確認：

```bash
docker compose logs --tail=100 db
tail -n 100 logs/apache/error.log
tail -n 100 logs/apache/access.log
```

このComposeは `/var/log/apache2` を `./logs/apache` にマウントしているため、Apache・PHPのログ（PHPの `error_log()` を含む）はホスト側の `logs/apache/` に出力されます。この場合、`docker compose logs web` にはApache・PHPのログが表示されないことがあります。ログのローテーションは設定されていないため、長期運用ではファイルサイズを定期的に確認してください。

停止・再起動：

```bash
docker compose down
docker compose up -d
```

`docker compose down -v` はDBボリュームも削除するため、通常運用では実行しないでください。

## バックアップ

定期的にDBダンプを取得し、Pi本体以外にもコピーしてください。

```bash
mkdir -p backups
docker compose exec -T db sh -c 'exec mariadb-dump -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > "backups/safestep-$(date +%F).sql"
```

## 運用上の注意

- このComposeはHTTPの8080番で公開します。インターネットへ直接公開せず、LAN内またはVPN経由で利用してください。外部公開が必要ならTLS対応リバースプロキシ（Caddy等）を前段に追加し、ファイアウォールも設定してください。
- `index.php` と `report.php` はChart.jsをjsDelivr CDNから読み込みます。管理画面を開く端末にインターネット接続がない場合は、Chart.jsをローカル配信へ切り替えてください。
- 時刻設定：DBコンテナは `TZ: Asia/Tokyo`、Webコンテナも `TZ` と `date.timezone=Asia/Tokyo` を設定しています（`Dockerfile` を変更したため、反映には `docker compose up -d --build` が必要です）。DBの時刻は次のコマンドで確認できます。`system_time_zone` が `JST` で、`NOW()` が日本時間になっているはずです。直近24時間の集計はこの前提で動作します。

  ```bash
  docker compose exec -T db sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" -e "SELECT @@system_time_zone, NOW(), UTC_TIMESTAMP();"'
  ```
- `host/host/lib/bootstrap.php`（端末管理・レポート・heartbeatのAPIが読み込む共通処理）がリポジトリに含まれていることを確認してください。ない場合、それらのAPIはHTTP 500になります。
- ログイン試行制限：同じ接続元IPから**5回続けて**ログインに失敗すると、そのIPを**15分間**ロックします（ロック中は正しいパスワードでも拒否され、HTTP 429 を返します）。ログインに成功すると回数はリセットされます。状態はWebコンテナ内の一時ファイル（`/tmp/safestep_login`）に保存され、データベースは使いません。コンテナを作り直すとロックは解除されます。今すぐ解除する場合は次を実行してください。

  ```bash
  docker compose exec web rm -rf /tmp/safestep_login
  ```

  接続元IPは `REMOTE_ADDR` だけを使います。Dockerの設定によっては、LAN内のすべての端末が同じIP（Dockerのゲートウェイ）に見えることがあり、その場合は全員が一緒にロックされます。`tail -n 5 logs/apache/access.log` の先頭のIPが、実際の端末のIPになっているか確認してください。
- Raspberry Pi 5の冷却・電源・ストレージ品質を確保してください。24/7用途では高耐久microSDよりSSDの利用を推奨します。
- `restart: unless-stopped` はプロセス停止時の再起動設定であり、電源・ストレージ故障やDBバックアップの代替にはなりません。
- イメージタグはメジャー・マイナーバージョンを固定していますが、長期運用では定期的にセキュリティ更新とバックアップ検証を行ってください。
- 実機でのビルド・負荷・長期稼働テストは、この作成環境では実施していません。初回は必ずテストデータで動作確認してください。
