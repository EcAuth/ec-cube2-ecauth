# ec-cube2-ecauth

EC-CUBE 2 系向け EcAuth 認証プラグイン。
管理画面のパスキーログイン（B2B）と、会員のパスキーログイン（B2C）を提供する。

B2C ソーシャルログイン（OIDC フェデレーション）は実装途中であり、**未提供**。
フロントのログインボタンは設定値 `enable_b2c_login`（既定 `false`）で抑止されている。

## 対応バージョン

- EC-CUBE 2.17, 2.25
- PHP 7.4+ (8.x 動作確認)

> EC-CUBE 2.13 は対象外。ヘルパー各クラスがクラス定数の可視性修飾子
> (`public const` / `private const`、PHP 7.1 で導入) を使っており、
> 2.13 がサポートする PHP 5.3〜5.6 では読み込み時に Parse error になる。
- PostgreSQL / MySQL

## 機能

| 機能 | 対象 | 認証方式 |
|---|---|---|
| 管理画面パスキーログイン | EC-CUBE 管理者 | WebAuthn / FIDO2 + EcAuth /v1/b2b/passkey/* |
| 管理画面パスキー管理 | EC-CUBE 管理者 | パスワード再認証 + パスキー登録 / 削除 |
| 管理画面パスワード認証の無効化 | EC-CUBE 管理者 | `data/config/config.php` の定数で切り替え（後述） |
| 会員のパスキーログイン | 会員 | マイページと購入手続きのログイン画面 + EcAuth /v1/b2c/passkey/*。お客様用の Client を設定したときだけ出る |
| 会員のパスキー管理 | 会員 | マイページ「パスキー」。パスワードか登録済みのパスキーで本人確認をしてから追加する |
| パスキーだけの新規会員登録 | 会員 | 会員登録画面で選ぶ。確認メールのリンクを開いた後にパスキーを作る。確認メール（仮会員）が有効なときだけ出る |
| 顧客ソーシャルログイン **（未提供）** | EC-CUBE フロント顧客 | OIDC PKCE フロー（Google / LINE 等の外部 IdP）。既定で無効 |

## インストール

### 本番（管理画面 Web インストール）

1. [Releases](../../releases) から `EcAuthLogin2-X.Y.Z.tar.gz` をダウンロード（または自前で `./tools/build-archive.sh` で作成）。
2. EC-CUBE 管理画面 > **オーナーズストア > プラグイン > プラグインを追加する** から tar.gz をアップロードする。
3. プラグインを **有効化** する。
4. プラグイン一覧の **「設定」** リンクから、管理者用の `Client ID` / `Client Secret` を入力して保存。
5. （B2B のみ）管理画面 **基本情報管理 > パスキー管理** から「パスキーを追加」してパスワード再認証 → パスキー登録。
   パスキーは管理者ごとに登録するため、**店舗オーナー権限の管理者も各自で登録する**。
6. ログアウトすると、次回のログイン画面に **「パスキーでログイン」** ボタンが表示される。

> **重要**: 本番経路は管理画面からの tar.gz アップロードのみ。`docker-entrypoint.sh` や `tools/install-plugin.php` には依存しない。

### 開発環境（自動インストール）

```bash
git clone https://github.com/EcAuth/ec-cube2-ecauth.git
cd ec-cube2-ecauth

# Docker 環境起動。docker-entrypoint.sh が EC-CUBE 本体インストール後に
# プラグインを自動インストール（dtb_plugin INSERT + EcAuthLogin2::install()）する。
docker compose up -d --build
```

`.env` に EcAuth の接続情報を入れておくと、起動時に `dtb_plugin.free_field1` へ自動投入される。

```bash
# .env.tpl を参考に .env を作成
ECAUTH_CLIENT_ID=your_client_id
ECAUTH_CLIENT_SECRET=your_client_secret
ECAUTH_BASE_URL=https://shop1.ec-auth.io
```

## tar.gz アーカイブのビルド

```bash
./tools/build-archive.sh
# → dist/EcAuthLogin2-<version>.tar.gz が生成される
```

EC-CUBE 2 プラグイン仕様書 §3-3 に従い、フォルダごとではなく中身を直接アーカイブする。
開発専用ファイル（`tools/`）は除外される。

## CI / E2E テスト

GitHub Actions の `E2E (Web Install)` ワークフローで、tar.gz を実際に管理画面からアップロードする経路を毎回検証している。

- `.github/workflows/e2e-web-install.yml` — tar.gz ビルド + `SKIP_PLUGIN_INSTALL=true` で素の EC-CUBE を起動 → Playwright で Web インストール → 設定保存までを検証。
  公開済みの 1.1.1 からのアップデートも同じワークフローで検証する。どちらも PostgreSQL と MySQL の両方で回す
  （MySQL は `docker-compose.mysql.yml` を重ねて起動する）
- `tests/check-schema.sh` — 新規インストールとアップデートのどちらでも、列・索引・表・フックが同じ形で揃うことを DB で確かめる。
  PostgreSQL と MySQL を同じ一覧と比べる
- `tests/web-install.spec.ts` — 上記フローのテスト本体
- `tests/admin-passkey-flow.spec.ts` — `ECAUTH_E2E_ENABLED=1` 時のみ実行。仮想認証器（CDP `WebAuthn` ドメイン）を使ってパスキー登録〜ログインを検証
- `tests/ecauth-login.spec.ts` — B2C ソーシャルログインフロー
- `tests/admin-password-disabled.spec.ts` — `ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN` を有効にした状態の検証。
  EcAuth テナントに接続しないため 1Password のシークレットが不要で、fork PR でも実行される
  （`.github/workflows/playwright.yml` の `e2e-password-login-disabled` ジョブ）

ローカル実行:

```bash
# 1. tar.gz をビルド
./tools/build-archive.sh

# 2. 素の EC-CUBE を起動（プラグイン自動インストールをスキップ）
SKIP_PLUGIN_INSTALL=true docker compose up -d --build

# 3. Playwright 実行
ECCUBE_BASE_URL=https://localhost:8081 npx playwright test tests/web-install.spec.ts
```

パスワード認証を無効化した状態のローカル実行:

```bash
# docker-entrypoint.sh がこの環境変数を見て data/config/config.php へ define を追記する。
# 環境変数を外して起動し直せば元に戻る（追記行はマーカーごと毎回消してから貼り直す）。
ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN=1 docker compose up -d --build

E2E_ADMIN_PASSWORD_LOGIN_DISABLED=1 npx playwright test tests/admin-password-disabled.spec.ts
```

## ディレクトリ構成

```
ec-cube2-ecauth/
├── plugin/EcAuthLogin2/                     # ★ プラグイン本体（tar.gz の中身）
│   ├── EcAuthLogin2.php                     # メインクラス（install/uninstall/フック）
│   ├── plugin_info.php                      # プラグイン情報（PLUGIN_CODE 等）
│   ├── plugin_update.php                    # アップデート処理（ファイル再配置）
│   ├── config.php                           # プラグイン管理「設定」リンクのターゲット
│   ├── filemap.php                          # ファイル配置表
│   ├── filemap_legacy.php                   # 1.0.4 以前の旧配置（削除対象）の一覧
│   ├── required_files.php                   # 配置せずここから直接読むファイルの検証用一覧
│   ├── schema.php                           # 列・索引・表の追加（インストールとアップデートで共用）
│   ├── data/class/                          # ← EC-CUBE 本体へはコピーせず、ここから直接読む
│   │   ├── helper/SC_Helper_EcAuthLogin2.php           # EcAuth API クライアント + 共通処理
│   │   ├── helper/SC_Helper_EcAuthLogin2_FrontClient.php # お客様用 Client ID の判定
│   │   ├── helper/SC_Helper_EcAuthLogin2_CustomerPasskey.php # 会員のログイン・本人確認・登録・一覧・削除
│   │   ├── helper/SC_Helper_EcAuthLogin2_CustomerEntry.php # パスワードを決めない会員登録・確認済みメールアドレスの記録
│   │   ├── helper/SC_Helper_EcAuthLogin2_RateLimit.php  # 会員向け API の回数制限
│   │   ├── helper/SC_Helper_EcAuthLogin2_CustomerSync.php # 会員の退会・メールアドレス変更を EcAuth に伝える
│   │   └── pages/
│   │       ├── ecauth/                                  # フロント側ページクラス
│   │       │   ├── LC_Page_EcAuthLogin2_Authorize.php       # B2C 認可リダイレクト
│   │       │   ├── LC_Page_EcAuthLogin2_Callback.php        # B2B/B2C 共通コールバック
│   │       │   ├── LC_Page_EcAuthLogin2_CustomerPasskey.php # マイページのパスキー画面
│   │       │   ├── LC_Page_EcAuthLogin2_CustomerPasskeyApi.php # 会員向けのパスキー API
│   │       │   └── LC_Page_EcAuthLogin2_PasskeyApi.php      # パスキー認証 API 中継
│   │       └── admin/ecauth/                            # 管理画面ページクラス
│   │           ├── LC_Page_Admin_EcAuthLogin2_Config.php    # 設定画面
│   │           ├── LC_Page_Admin_EcAuthLogin2_Passkey.php   # パスキー管理画面
│   │           └── LC_Page_Admin_EcAuthLogin2_PasskeyApi.php # パスキー登録 API 中継
│   ├── html/
│   │   ├── ecauth/                                     # 公開 URL（/ecauth/*.php）
│   │   │   ├── authorize.php
│   │   │   ├── callback.php
│   │   │   ├── customer/                               # 会員向けのパスキー API
│   │   │   │   └── {login,entry,reauth,register}-{options,verify}.php, verify-password.php
│   │   │   └── passkey/
│   │   │       ├── authenticate-options.php
│   │   │       └── authenticate-verify.php
│   │   ├── mypage/ecauth_passkey.php                   # マイページのパスキー画面（/mypage/ecauth_passkey.php）
│   │   └── admin/ecauth/                               # 管理画面 URL（/admin/ecauth/*.php）
│   │       ├── passkey.php
│   │       └── api/{verify-password,register-options,register-verify}.php
│   ├── html/plugin/ecauth-auth.{umd.js,css}            # 同梱した auth-js（/plugin/EcAuthLogin2/ に配置）
│   ├── templates/
│   │   ├── admin/plg_EcAuthLogin2_admin_*.tpl          # 管理画面テンプレート
│   │   └── front/plg_EcAuthLogin2_*.tpl                # 店舗の画面のテンプレート
│   └── tools/install-plugin.php                        # ★ 開発環境専用 CLI インストーラ
├── tools/build-archive.sh                              # tar.gz アーカイブビルド
├── tools/{auth-js.json,verify-auth-js.sh}              # 同梱した auth-js の版の記録と、npm 公開版との照合
├── docker-entrypoint.sh                                # ★ 開発環境専用エントリポイント
├── Dockerfile                                          # plugin/EcAuthLogin2/ を data/downloads/ に配置するのみ
├── docker-compose.yml
├── tests/                                              # Playwright E2E
└── .github/workflows/e2e-web-install.yml               # tar.gz Web インストール経路の CI
```

## インストール時のファイル配置

インストール／アップデート時に EC-CUBE 本体のディレクトリツリーへコピーされるのは、
**Web 公開が必要なエントリポイントとロゴだけ**（配置表は `filemap.php`）。

| プラグイン内パス | 配置先 | 理由 |
|---|---|---|
| `html/ecauth/*.php` | `html/ecauth/` | フロントの公開 URL |
| `html/mypage/ecauth_passkey.php` | `html/mypage/` | マイページのパスキー画面の URL |
| `html/admin/ecauth/*.php` | `html/<ADMIN_DIR>/ecauth/` | 管理画面の URL。後述のとおり `ADMIN_DIR` 配下である必要がある |
| `logo.png` | `html/plugin/EcAuthLogin2/` | プラグイン管理画面のロゴ（本体仕様の配置先） |

**クラスファイル（`data/class/` 配下）はコピーしない。** `PLUGIN_UPLOAD_REALDIR`
（= `data/downloads/plugin/EcAuthLogin2/`）に置いたまま、各エントリポイントから
直接 `require_once` する。`config.php` と `templates/` も同様に、本体が
`PLUGIN_UPLOAD_REALDIR` から直接読む。

配置表に載らないファイルはインストール時の存在検証も効かないため、`required_files.php`
に一覧を持ち、インストール／アップデートの適用前に検証する。欠けたアーカイブで
「成功」と表示されたまま、実行時に `require_once` で fatal error になるのを防ぐ。

対象はプラグイン本体クラス（`EcAuthLogin2.php`）、`data/class/` 配下、`config.php`、
`filemap_legacy.php`、管理画面テンプレート。アップデートは `copyDirectory()` による
マージコピーなので、アーカイブから欠けたファイルは旧バージョンのものが残り、
`dtb_plugin` のバージョンだけ上がって新旧が混在する。それを適用前に止める。

1.0.4 以前は `data/class/` へコピーしていたが、コアのディレクトリツリーを汚染するうえ、
本体が提供する `SC_Plugin_Installer::copyFile()` / `copyDirectory()` のコピー先は
`html/plugin/<plugin_code>/` に固定されており、そもそも本体のインストール API では
実現できない配置だった。1.0.5 でコピーを廃止し、旧バージョンが配置した残骸は
アップデート／アンインストール時に `filemap_legacy.php` を元に削除する。

### 管理画面エントリポイントを `html/plugin/` へ移さない理由

EC-CUBE 2 の管理画面認証は `data/require_base.php` から呼ばれる
`SC_Helper_Session::adminAuthorization()` が担っており、その判定は
**スクリプトの物理パスが `html/<ADMIN_DIR>/` 配下にあるか**で行われる。
`html/plugin/` 配下に置くとこの一括認証を素通りする。

`LC_Page_Admin::init()` には「`ADMIN_DIR` 以外からのリクエストは認証を要求する」
補完的な分岐があるが、これはリリースとしては **EC-CUBE 2.17.2 が初出**で、
2.17.0 / 2.17.1 には存在しない。それらのバージョンでは無認証でアクセス可能な
管理画面 API になってしまうため、管理画面のエントリポイントは
`html/<ADMIN_DIR>/` 配下に配置する。

## DB スキーマ拡張

インストール時とアップデート時に、`schema.php` が以下のカラムと表を追加する。何度実行しても同じ形になる。

| テーブル | カラム | 制約 | 用途 |
|---|---|---|---|
| `dtb_member` | `ecauth_subject VARCHAR(255)` | UNIQUE INDEX | B2B パスキーの subject を管理者と紐付け |
| `dtb_customer` | `ecauth_subject VARCHAR(255)` | UNIQUE INDEX | お客様用の subject を会員と紐付け |
| `dtb_customer` | `ecauth_verified_email_hash VARCHAR(64)` | − | 会員が確認を済ませたメールアドレスのハッシュ |

| 表 | 用途 |
|---|---|
| `plg_ecauth_customer_sync` | 会員のメールアドレス変更・退会を EcAuth へ送る予定 |
| `plg_ecauth_rate_limit` | 会員向け API の回数制限 |

`ecauth_verified_email_hash` と 2 つの表は、会員向けのパスキー機能が使う。

1.1.1 以前は `dtb_customer.ecauth_subject` の索引が一意ではなかった。アップデート時に重複があれば退会済みの会員の値を消し、
それでも有効な会員どうしの重複が残るときは一意にせず、`error_log` に記録して続行する。

`uninstall()` ではカラムと表を保持する（データ保護のため）。

## 管理画面のパスワード認証を無効化する

管理画面のログインをパスキーだけに絞り込める。EC-CUBE の `data/config/config.php` に
次の 1 行を追記する。

```php
defined('ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN') or define('ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN', true);
```

`config.php` の末尾が PHP の閉じタグ `?>` で終わっている場合は、**閉じタグより前**に
追記すること。閉じタグの後ろに書くと PHP として評価されず、定数は定義されない
（設定画面の状態表示が「有効」のままになるので気付ける）。

追記後は、管理画面ログインの ID / パスワード欄が表示されなくなり、フォームを直接
送信しても認証されない。現在の状態はプラグイン設定画面（オーナーズストア >
プラグイン管理 > プラグイン設定）に表示される。

> **無効化する前に、管理者全員がパスキーを登録済みであることを必ず確認すること。**
> パスキーを登録していない管理者は、この設定を戻すまで管理画面にログインできない。
> 新しく作成した管理者アカウントも同様にログインできない。

元に戻すときは追記した行を削除するかコメントアウトする。データベースの変更も
キャッシュの削除も不要で、次のリクエストから元どおりパスワードでログインできる。

有効値は `true` / `1` / `'1'` / `'true'` / `'on'` / `'yes'`。それ以外の値と未定義は
「無効化しない」として扱う。書き間違えると無効化されないため、設定画面の状態表示で
確認すること。

### この機構で防げること / 防げないこと

**防げること**

- 漏洩・推測されたパスワードでの管理画面ログイン
- 不正に作成された管理者アカウントでのログイン（パスキーが登録されていないため）

**防げないこと**

- **プラグインを無効化された場合。** 拒否はプラグインのフックポイントで行うため、
  `dtb_plugin.enable` を書き換えてプラグインを無効化されると、この機構は働かなくなる。
  つまりデータベースを直接書き換えられる攻撃者は迂回できる。
  防げるのは「管理画面から入ってくる攻撃者」であって、DB やファイルを直接触れる
  攻撃者ではない。
- **`data/config/config.php` を書き換えられた場合。** 同上。
- **EC-CUBE 本体の Web API（`SC_Api_Operation`）による管理者認証。**
  `API_AUTH_TYPE_MEMBER` は `dtb_member` のパスワードで認証するため、この機構では
  塞がない。ただし `API_ENABLE_FLAG` は既定で `false` であり、有効化していなければ
  この経路は存在しない。Web API を使う場合は `mtb_api_config` の認証方式を
  見直すこと。
- **パスキー登録時のパスワード再認証。** パスキー管理画面での登録は、これまでどおり
  パスワードの再入力を求める。これはログイン経路ではなく（既存の管理者セッションが
  無いと到達できない）、塞ぐとパスキーでログイン中の管理者が 2 つ目のパスキーを
  登録できなくなり、締め出しのリスクがかえって上がるため残している。

### なぜプラグイン設定ではなくファイルの定数なのか

`dtb_plugin.free_field1` に持たせると、管理画面を奪われた攻撃者が設定画面から
無効化を解除できてしまい、対策として成立しない。ファイルを書ける権限がなければ
戻せない、という性質そのものがこの機能の価値なので、切り替えは
`data/config/config.php` に置き、設定画面では状態の表示だけを行う。

EC-CUBE 4 系プラグイン（`EcAuthLogin43`）では同じ役割を環境変数
`ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN` が担う。名前を揃えてある。

## 設定値

`dtb_plugin.free_field1` に以下の JSON が保存される。

| キー | 必須 | 用途 |
|---|---|---|
| `client_id` | ◯ | 管理者用の Client ID |
| `client_secret` | ◯ | 管理者用の Client Secret |
| `front_client_id` | △ | お客様用の Client ID。会員向けの機能を使うときだけ設定する |
| `front_client_secret` | △ | お客様用の Client Secret |
| `front_subject_client_id` | − | 会員の `ecauth_subject` を発行したお客様用 Client ID。`front_client_id` を空にしても残し、同じ値に戻したときに紐付けを使う |
| `front_client_verified` | − | お客様用が管理者用と同じショップのものだと確かめられたら `1`。確かめられないまま保存したときは空で、次の保存で確かめ直す |
| `ecauth_base_url` | △ | 未入力時は client_id から ClientResolveService 経由で自動解決 |
| `rp_id` | △ | 未入力時はリクエストホスト名 |
| `provider_name` | △ | B2C ソーシャルログイン時のフェデレーション先（federate-oauth2 等） |
| `enable_b2c_login` | − | フロントに B2C ログインボタンを表示するか。**既定 `false`（未設定時も無効）**。有効値は JSON の `true` のみで、`"true"` のような文字列は無効として扱う |

`enable_b2c_login` は設定画面に入力欄が無い。B2C は未提供であり、管理者に選択肢として
見せる段階にないため。動作確認が必要な場合は `free_field1` の JSON を直接編集する。
`prefilterTransform` は Smarty のテンプレートコンパイル時にしか走らないので、変更後は
コンパイル済みテンプレート（`data/Smarty/templates_c/`）の削除が必要。

## 会員のパスキー

お客様用の Client ID / Client Secret を設定すると、次が使えるようになる。設定を空にするかプラグインを無効にすると、
画面からボタンが消え、API も 403 を返す。

- マイページと購入手続きのログイン画面に「パスキーでログイン」が出る（PC / スマートフォン）
- マイページに「パスキー」が増え、追加・一覧・削除ができる。追加の前に、パスワードか登録済みのパスキーで本人確認をする
- 会員登録画面に「パスワードを決めずに、パスキーで登録する」が出る。確認メール（仮会員）が有効なときだけ

ログインできるのは、退会していない本会員だけ。フィーチャーフォン用の画面は対象外。

### パスキーだけの新規会員登録

**会員登録の確認メール（仮会員）を有効にする必要がある。** 「システム設定 > パラメーター設定」の `CUSTOMER_CONFIRM_MAIL` を
`true` にする。EC-CUBE の初期値は `false` で、そのままでは会員登録画面に選択肢が出ず、プラグインの設定画面に警告が出る。

1. 会員登録画面で「パスワードを決めずに、パスキーで登録する」を選ぶと、パスワード欄が隠れる
2. 確認メールのリンクを開くと、登録完了の画面に「パスキーを作成」が出る。リンクを開いたブラウザで、10 分以内に 1 つ作れる。
   パスワードを決めて登録した会員にも出る
3. 作れなかった会員は、パスワードの再発行をするとログインできる。そのため、秘密の質問は入力してもらう

パスワードには、誰も知らないランダムな値が入る。画面にもメールにも出ない。

管理画面で仮会員のメールアドレスを変えると、送信済みの確認メールのリンクは使えなくなる。保存後の案内に従い、会員一覧の
「仮会員メール再送」で新しいアドレスに送る。プラグインを無効にしている間に変えた場合は、リンクは使えるまま残る。

### 退会とメールアドレスの変更

会員の退会（管理画面での削除を含む）と、パスキーを使っている会員のメールアドレスの変更は、EcAuth に自動で伝わる。
退会すると、EcAuth にあるその会員のデータとパスキーは消える。

- 変更は `plg_ecauth_customer_sync` に記録し、応答を返した後に送る。送れなかったものは、間隔を空けて
  （1 分から最長 1 日）、店舗か管理画面が開かれたときに送り直す
- PHP-FPM 以外では、送り終わるまでブラウザの読み込み中の表示が続くことがある。1 件の通信は 5 秒で打ち切る
- お客様用の Client を空にしている間の変更は、同じ Client ID に戻したときに送る
- プラグインを無効にしている間の退会や SQL で直接行った退会（`del_flg = 1`）も、有効な間に見つけて送る。
  ただし、次の 2 つは伝わらない
  - その間の**メールアドレスの変更**
  - お客様用の Client を別のものに切り替えて、パスキーとの紐付けが外れた会員の、その間の退会。元の Client に戻しても、
    会員がマイページのパスキーの画面を開くまで紐付けは戻らない

送れていないものは `SELECT * FROM plg_ecauth_customer_sync` で、失敗の記録は `data/logs/site.log` で確認できる。

### 回数の制限

EcAuth からは全員が店舗のサーバーの IP に見えるため、会員や IP ごとの制限はプラグインが `plg_ecauth_rate_limit` で行う。
超えると 429 を返す。

| 操作 | 数える単位 | 上限 |
|---|---|---|
| ログインの開始 | IP（`REMOTE_ADDR`） | 1 分に 10 回 |
| パスキーによる本人確認の開始 | 会員 | 1 分に 10 回 |
| 登録の開始（会員登録の完了画面を含む） | 会員 | 1 分に 10 回 |
| パスワードによる本人確認 | 会員 | 30 分に 10 回 |

> リバースプロキシや CDN の後ろでは、`REMOTE_ADDR` が全員同じになり、店舗全体で 1 分に 10 回になる。
> Apache の `mod_remoteip` などで、`REMOTE_ADDR` に接続元の IP が入るように設定する。

### ボタンや項目が出ないとき

- 会員登録画面に選択肢が出ないときは、`CUSTOMER_CONFIRM_MAIL` が `true` かを確かめる。テンプレートを作り替えている場合は、
  `password` の入力欄が表の行（`tr`）か `dd` の中に無いと出ない
- `https://` で開いているか、パスキーに対応したブラウザかを確かめる
- ログイン画面のテンプレートを作り替えている場合、フォームの ID（`login_mypage` / `member_form`）と
  `login_email` の入力欄が残っているかを確かめる。どちらも無いと、ボタンは画面の最後に出る
- マイページのナビを作り替えている場合、`ul.mynavi_list`（PC）か `#mypage_nav`（スマートフォン）が無いと
  「パスキー」の項目は出ない。`/mypage/ecauth_passkey.php` へのリンクをテンプレートに足す

## アーキテクチャ

### B2B パスキーログインフロー

```
[管理画面ログイン画面]
  ↓ 「パスキーでログイン」
[POST /ecauth/passkey/authenticate-options.php]
  → EcAuth /v1/b2b/passkey/authenticate/options (client_id)
  ← {session_id, options}     ← session_id をサーバーセッションに保存
  ↓ navigator.credentials.get()
[POST /ecauth/passkey/authenticate-verify.php]
  → state 生成保存 → EcAuth /v1/b2b/passkey/authenticate/verify
  ← {redirect_url}            ← フロントが location.href = redirect_url
[GET /ecauth/callback.php?code=...&state=...]
  → state 検証（B2B/B2C で session キー切り分け）
  → /v1/token で id_token 取得
  → id_token.sub で dtb_member 検索
  → 管理者セッション確立 → /admin/ にリダイレクト
```

### B2B パスキー登録フロー

```
[パスキー管理画面 「+追加」]
  → パスワード再認証モーダル
[POST /admin/ecauth/api/verify-password.php]
  → SC_Utils_Ex::sfGetHashString で照合
  → ensureB2BUser: dtb_member.ecauth_subject に UUID v4 を発番
  ← {b2b_subject}
[POST /admin/ecauth/api/register-options.php]
  → EcAuth /v1/b2b/passkey/register/options (client_id + secret)
  → reconcileEcauthSubject (EcAuth が解決した subject と Member を同期)
  ← options
  ↓ navigator.credentials.create()
[POST /admin/ecauth/api/register-verify.php]
  → EcAuth /v1/b2b/passkey/register/verify
```

## ライセンス

LGPL-2.1-or-later
