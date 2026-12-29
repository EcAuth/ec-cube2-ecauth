# CLAUDE.md

このファイルは Claude Code (claude.ai/code) がこのリポジトリで作業する際のガイダンスを提供します。
インストール手順・機能一覧・CI の構成は [README.md](./README.md) を参照してください。ここには
**ソースを読んでも分かりにくい / 毎回再導出する羽目になる事実**を書きます。

## プロジェクト概要

EC-CUBE 2 系（2.17 / 2.25）向け EcAuth 認証プラグイン `EcAuthLogin2`。
管理画面の B2B パスキーログインと、フロントの B2C ソーシャルログイン（OIDC）を提供する。

## 参考資料

**[EC-CUBE プラグイン開発マニュアル (12.0)](https://downloads.ec-cube.net/manual/12.0_plugin/plugin.pdf)**
（PDF・全 41 ページ）が一次情報。プラグインの構成やフックの作法で迷ったらまずこれを参照する。

読むときの要点:

| 章 | 内容 |
|---|---|
| 3-2 プラグインファイル構成 | `config.php` / `logo.png` の役割と配置先 |
| 3-3 アーカイブ作成方法 | tar.gz は**フォルダごとではなく中身**を固める |
| 3-7 / 3-8 フックポイント | スーパーフック / ローカルフック |
| 3-11 テンプレートの変更 | `prefilterTransform` / `outputfilterTransform` |
| 4-1 SC_Helper_Transform | `select` / `insertBefore` / `appendChild` 等のリファレンス |

**注意**: マニュアルに**管理画面メニューの追加方法は記載がない**。3-12 に出てくる「ナビに追加」は
`SC_Helper_Plugin::setHeadNavi`（`<head>` へのタグ追加）の話でメニューとは無関係。メニュー追加は
3-11 / 4-1 のテンプレート改変で行うしかない（後述）。

PDF はテキスト抽出して読むのが早い。

```bash
curl -sL -o /tmp/plugin.pdf https://downloads.ec-cube.net/manual/12.0_plugin/plugin.pdf
pdftotext -layout /tmp/plugin.pdf /tmp/plugin.txt
```

## 開発コマンド

```bash
docker compose up -d --build     # 起動（docker-entrypoint.sh がプラグインを自動インストール）
docker compose logs ec-cube      # ログ
docker compose down -v           # 破棄（-v でボリュームごと）

# MySQL で起動する（既定は PostgreSQL）。サービス名を付けて、使わない postgres を起動しない
docker compose -f docker-compose.yml -f docker-compose.mysql.yml up -d --build ec-cube

composer cs-check                # PHP CS Fixer (dry-run) / cs-fix で修正
composer phpstan                 # PHPStan
composer rector                  # Rector (dry-run) / rector:fix で修正
composer phpunit                 # PHPUnit

./tools/build-archive.sh         # dist/EcAuthLogin2-<version>.tar.gz を生成
```

### ポート競合に注意

`docker-compose.yml` は **443 を `8081` に publish** する。EcAuth 本体のローカル Docker 環境
（`docker compose -p ec-auth`）の `identityprovider` も 8081 を使うため、**両方を同時に起動できない**。

```bash
docker compose -p ec-auth down   # EcAuth 側を止めてから起動する
```

`HTTP_URL` / `HTTPS_URL` が `https://localhost:8081/` 前提なので、ポートだけ変えると
リダイレクトと `redirect_uri` が壊れる。別ポートで動かす場合は環境変数も併せて上書きすること。

### 構文チェックはホスト側の php で行う

`docker compose exec ec-cube php -l <path>` はコンテナ内の**ビルド時にコピーされた古いソース**を
見る（`Dockerfile` の `COPY plugin/EcAuthLogin2 …`）。ワーキングツリーを検査したいときは
ホストの php を使う。

```bash
php -l plugin/EcAuthLogin2/EcAuthLogin2.php
```

## ファイル配置の仕組み

EC-CUBE 2 のプラグインは、展開先（`data/downloads/plugin/EcAuthLogin2/`）から本体各所へ
**自前でファイルをコピーする**。その対応表が `filemap.php`。

```php
'logo.png' => 'PLUGIN_HTML_REALDIR:EcAuthLogin2/logo.png',
```

- プレースホルダは `EcAuthLogin2::expandDestSpec()` が解決する（`CLASS_REALDIR` /
  `HTML_REALDIR` / `ADMIN_HTML_REALDIR` / `PLUGIN_HTML_REALDIR`）
- **`PLUGIN_HTML_REALDIR` は `html/plugin/` までしか指さない**。プラグインコードのディレクトリは
  自分で付ける
- コピー先の親ディレクトリは `copyPluginFiles()` が `mkdir -p` 相当で作る
- `templates/` と `config.php` は `PLUGIN_UPLOAD_REALDIR` から直接読まれるため配置表に載せない

### ファイルを追加したら PLUGIN_VERSION を上げる

`plugin_update.php`（管理画面の「アップデート」）は**新バージョンの `filemap.php` を直接
require** して配置する。`plugin_info.php` の `$PLUGIN_VERSION` を上げないとアップデート自体が
走らず、**既存環境に新規ファイルが配置されない**。`@version` の docblock も併せて更新する。

なお `plugin_update::update()` は配置後に `SC_Utils_Ex::clearCompliedTemplate()` を呼ぶので、
テンプレート改変（後述）はアップデート経路でも反映される。

### 列・索引・表は schema.php に足す

インストール（`EcAuthLogin2::doInstall()`）とアップデート（`plugin_update.php`）の両方が
`schema.php` を実行する。アップデート中は旧版の `EcAuthLogin2` クラスが読み込み済みなので、
クラスのメソッドではなくファイルを直接 require する。**何度実行しても同じ形になるように書く。**
足したら `tests/check-schema.sh` の一覧にも足す。CI が新規インストールと 1.1.1 からのアップデートの
両方で、PostgreSQL と MySQL のそれぞれについて照合する。DB ごとに書き方が変わる SQL は
`isPostgres()` で分け、どちらの DB でも同じ一覧になるようにする。

### 同梱した auth-js を差し替えるとき

CDN ではなく `html/plugin/` のファイルを配置して読む。差し替えるときは次の 4 つを揃える
（`BundledAuthJsTest` が食い違いを検出する）。

1. `plugin/EcAuthLogin2/html/plugin/ecauth-auth.umd.js`
2. `plugin/EcAuthLogin2/html/plugin/ecauth-auth.css`（0.3.0 から）
3. `tools/auth-js.json`（版、元のコミット、ファイルごとの SHA-256）
4. `EcAuthLogin2::AUTH_JS_VERSION`（`{version}-{ハッシュの先頭 12 桁}`。URL に付けて古いキャッシュを避ける。
   ハッシュは `auth-js.json` の `files` の SHA-256 を順につないだ文字列の SHA-256）

リリース時に `tools/verify-auth-js.sh` が npm の公開版と一致するかを確かめるので、
**auth-js を先に npm へ公開する**。

### 店舗の画面の見た目は、auth-js の部品だけで組む

店舗のデザインは店ごとに違う。`templates/front/` には色や寸法を書かず（`style` 属性と `<style>` は
`BundledAuthJsTest` が落とす）、`ecauth-auth.css` のクラス（`ecauth-ui-*`）と `EcAuth.ui` で組む。
部品の一覧と決まりは auth-js の README と CLAUDE.md にある。4 系プラグインと同じ見た目になる。

- 文章は `<p>` ではなく `<div>` に、見出しは `role="heading"` を付けた `<div>` に入れる。
  本体テーマの `p` / `h3` への指定（背景や枠）を受けないため
- ボタン・入力欄・リンク・一覧には `data-role="none"` を付ける。スマートフォンのテンプレートの
  jQuery Mobile が、付いていない要素を自分の部品に作り替える
- 部品の囲み（`.ecauth-ui`）ごとに `EcAuth.ui.applyTone()` を呼ぶ。継承した文字色が背景に対して
  読めない店舗で、読める色に替える
- 差し込む部品（ログイン・会員登録・登録完了）は、スタイルシートと auth-js を JavaScript で読み込む。
  URL は `%%ECAUTH_FRONT_SETTINGS%%` の `authCssUrl` / `authJsUrl` で渡す
- 要素の ID は EcAuth リポジトリのプラグイン結合 E2E が使っている。変えるときは E2E も直す
- 店舗がテンプレートに `<div data-ecauth-slot="login"></div>`（会員登録の完了画面は `entry-complete`）を
  置けば、そこに出る

### パスキーの設定の案内は、マイページへのパスワードログインの直後にだけ出す

`EcAuthLogin2::prepareSetupPrompt()`（`preProcess`）が、本体のログイン処理（`frontparts/login_check.php`）の
前に、ログインの後の移動先（`$_POST['url']`）を案内の画面（`mypage/ecauth_passkey_setup.php`）に差し替える。
本体はログインに成功したときにだけ移動先を使う。条件は `SC_Helper_EcAuthLogin2_PasskeySetupPrompt` にあり、
`PasskeySetupPromptTest` が固定している。

- **パスキーを作る許可は、ログインできた後に出す。** `onCustomerLoginFinished()`
  （`LC_Page_FrontParts_LoginCheck_action_login`）は**ログインに失敗したときにも呼ばれる**ので、
  送られてきたパスワードがログイン中の会員のものであることを、もう一度確かめてから出す。
  省くと、別の会員でログイン済みの端末から、間違ったパスワードを送るだけで許可を得られる
- 許可は、案内へ進めると決めたログインにだけ出す。ログインのたびには出さない
- このフックは `plugin_info.php` の `$HOOK_POINTS` に書かず、`register()` で足す。書くと
  `dtb_plugin_hookpoint` に残り、アップデート直後に旧版のクラスが無いメソッドを呼ばれて落ちる
- ブラウザが対応しているかは、ログイン画面のスクリプトが Cookie（`ecauth_passkey_supported`）で知らせる。
  スマートフォン用のテンプレートはログインのフォームから決まった項目だけを送るので、フォームに項目を
  足しても届かない（4 系はフォームの項目で知らせる）
- 勧めるのは、ログインの後の移動先がマイページのときだけ。商品ページのログインブロックからのログインでは
  勧めない
- 「今はしない」は Cookie（30 日）に持つ。DB は変えない

### logo.png

プラグイン管理画面に表示されるロゴ。**縦 65 × 横 65 ピクセル**（マニュアル 3-2）。
`LC_Page_Admin_OwnersStore.php` が `PLUGIN_HTML_REALDIR.<plugin_code>/logo.png` の存在を見て、
無ければ `noimage_plugin_list.png` にフォールバックする。画像は EcAuthDocs のブランド資産
（`html/assets/logo/ecauth-icon-50.svg`）から書き出す。

```bash
rsvg-convert -w 65 -h 65 -o plugin/EcAuthLogin2/logo.png <EcAuthDocs>/html/assets/logo/ecauth-icon-50.svg
```

## 管理画面まわりの実装知識

### 権限は mtb_authority / mtb_permission で決まるが、メニューは CSS で隠している

`mtb_authority` は `0` = システム管理者 / `1` = 店舗オーナーの 2 値。アクセス制御は
`SC_Session::IsSuccess()`（`data/class/SC_Session.php`）が行う。

```php
foreach ($arrPERMISSION as $path => $auth) {
    // 実行中スクリプトと path が一致した場合のみ
    if ($auth < $this->authority) { return ACCESS_ERROR; }
}
return SUCCESS;   // ← 一致しなければ無条件で通過
```

**`mtb_permission` に登録が無いパスは全 authority が通過する。** 既定の登録は 12 件だけで、
`/system/*` が `0`、`/entry/*` 等が `1`。`/ownersstore/*` も本プラグインの `/ecauth/*` も未登録
なので、**アクセス制御上は店舗オーナーも到達できる**。

一方、メニューの出し分けは**本体 CSS** が行う。`main_frame.tpl` が
`<body class="authority_{$tpl_authority}">` を出力し、
`html/user_data/packages/admin/css/admin.css` の `.authority_1` が
`#navi-system` と `#navi-ownersstore` を含む項目を `visibility: hidden` にする。

> この非対称性が実際に不具合を生んだ。パスキー管理画面への導線がプラグイン設定画面
> （オーナーズストア配下）にしか無く、店舗オーナーからは**メニューごと見えない**ため、
> 権限はあるのに登録できなかった。全権限に見せたい画面は「基本情報管理」など隠されない
> メニューに置く（修正: PR #20）。

### メニューの追加は SC_Helper_Transform で行う

`prefilterTransform` で対象テンプレートを判定し、`SC_Helper_Transform` で挿入する
（実装例は `EcAuthLogin2::insertBasisSubnaviMenu()`）。

```php
$objTransform = new SC_Helper_Transform($source);
$objTransform->select('ul.level1', null, false)->appendChild($snippet);
$source = $objTransform->getHTML();
```

踏みやすい罠が 2 つある。

1. **`select()` の第 3 引数 `$require` は必ず `false` にする。** 既定の `true` だとセレクタ
   不一致が致命的エラーとして積まれ、`getHTML()` が `SC_Utils_Ex::sfDispSiteError()` を呼ぶ。
   メニュー 1 項目のために**画面全体がエラー表示になる**。`false` なら `appendChild` が何もせず、
   `getHTML()` は元ソースをそのまま返す
2. `getHTML()` はエラー時に `null` を返す。戻り値は `is_string()` で検査してから `$source` に代入する

挿入する断片に Smarty タグを含めてよい。`lfSetTransform()` が断片をプレースホルダ
（`<!--###00000000###-->`）に退避し、`getHTML()` で復元するため、**断片はパースされない**。
属性位置の `<!--{if $tpl_subno == '...'}--> class="on"<!--{/if}-->` も安全に書ける。

セレクタは**タグ名・ID 名・クラス名のみ**対応（マニュアル 4-1）。

### 管理画面ログインへの割り込みは LC_Page_Admin_Index_action_before

管理画面のパスワード認証は本体では `LC_Page_Admin_Index::lfIsLoginMember()` の 1 箇所だけで、
`mode=login` の POST でしかそこへ到達しない。割り込み位置は
`LC_Page_Admin_Index_action_before`（`EcAuthLogin2::onAdminLoginActionBefore()`）。

`LC_Page_Admin::init()` は `parent::init()`（＝ `LC_Page::init()`）を呼ばないが、
**ローカルフックの発火は自前で書いてある**ので、管理画面ページでもフックは効く。

```php
// LC_Page_Admin::init() の末尾
$this->doValidToken(true);   // ← CSRF 検証はフックより前
$this->setTokenTo();
$parent_class_name = get_parent_class($this);          // LC_Page_Admin_Index
$objPlugin->doAction($parent_class_name.'_action_before', [$this]);
```

`$this` は `LC_Page_Admin_Index_Ex` なので `get_parent_class()` は `LC_Page_Admin_Index`。
`_Ex` 側の名前でも発火するが、両方を購読すると 2 回呼ばれる。

この位置の性質:

- `init()` → `process()` → `action()` の順なので、**パスワード照合の前**に止められる
- `doValidToken(true)` の後なので **CSRF は検証済み**
- `dtb_member` を引く前なので、拒否しても「その `login_id` が存在するか」が漏れない

**フックからテンプレートは差し替えられない。** `LC_Page_Admin_Index::init()` は
`parent::init()`（フックの発火元）の**後**に `$this->tpl_mainpage = 'login.tpl'` を実行する。
そのため拒否は「`$_REQUEST` / `$_POST` / `$_GET` の `mode` を落として `action()` の
ログイン処理へ入らせない」形で行い、ログイン画面をそのまま再描画させている。
`SC_Utils_Ex::sfDispError(LOGIN_ERROR)` は使わない。文面が
「ＩＤまたはパスワードが正しくありません」で、事実と違うため。

### フックポイントを追加したら「アップデート」を通す

`plugin_info::$HOOK_POINTS` は `dtb_plugin_hookpoint` に永続化される。書き込まれるのは
インストール時と**アップデート時**で、後者は
`LC_Page_Admin_OwnersStore::registerData($info, 'update')` が既存行を delete してから
新しい `$HOOK_POINTS` で insert し直す。

つまり **tar.gz を手で差し替えただけではフックポイントの追加が反映されない**。
既存インストールへ新しいフックを届けるには管理画面の「アップデート」を通す必要がある。
開発環境の CLI インストーラ（`tools/install-plugin.php`）も、登録済みの場合は
同じように delete → insert し直す（既存 DB を使い回していると新しいフックが
永久に登録されない穴があったため）。

### 毎リクエスト変わる値は outputfilterTransform で差し替える

`prefilterTransform` はコンパイル時にしか走らない（次項）。差し込む断片に値を埋め込むと
`templates_c` が残る限り古いままになる。管理画面パスワード認証の状態表示がまさにこれで、
値を焼き込むと **「`config.php` の定数を消してパスワードログインへ戻す」緊急復旧のときに
フォームが隠れたまま**になる。

対策は、prefilter では `%%...%%` プレースホルダのままコンパイルさせ、
**毎リクエスト走る `outputfilterTransform` で置換する**こと
（`EcAuthLogin2::outputfilterTransform()`）。

出力フィルタで踏んだ点が 2 つある。

1. **`$filename` はフレーム側の名前になる。** 出力フィルタが受け取るのは描画された
   最終 HTML で、管理ログイン画面では `login.tpl` ではなく **`login_frame.tpl`**
   （`LOGIN_FRAME`）が渡る。prefilter とは値が違う。フレーム名はエラー画面とも共通なので、
   判定は `$filename` ではなく**プレースホルダの有無**（`strpos`）で行う。プレースホルダを足したら、早期 return の条件も見直す
2. 出力フィルタはサイト全体の全ページで走る。無関係なページで即座に抜けること

リクエスト内で状態を受け渡す先は**プラグインインスタンスのプロパティ**。
`SC_Helper_Plugin::load()` が生成したインスタンスに全フックがバインドされるので、
`LC_Page_Admin_Index_action_before` で立てたフラグを出力フィルタから読める。

**新しいプレースホルダは、値が固定でも `outputfilterTransform` で置換する。** アップデート直後は
OPcache に旧版のクラスが残り（`opcache.revalidate_freq` の既定は 2 秒）、旧版の `prefilterTransform` が
新しいテンプレートをコンパイルすることがある。コンパイル時に置換すると、旧版が知らない
プレースホルダが `templates_c` に残り続け、画面が壊れたままになる。

**店舗の画面は `prefilterTransform` を使わず、`outputfilterTransform` だけで差し込む**
（`insertCustomerPasskey()`）。上と同じ理由で、旧版がコンパイルすると目印そのものが入らないため。
対象の画面は `$filename` ではなく `$objPage->tpl_mainpage` で見分ける。ログインのボタンは `</body>` の前に出し、
JavaScript でフォームの中へ移す。2.17 系のスマートフォン用は jQuery Mobile がボタンを装飾するので
`data-role="none"` を付ける。

### ページオブジェクトに動的プロパティを足さない

`SC_Display::prepare()` → `SC_View::assignobj()` はページオブジェクトの public プロパティを
すべて Smarty へ assign するので、フックで `$objPage->foo = ...` と置けばテンプレートから
`$foo` で読める。**が、これはやらない。**

本体のページクラスは 2.25 時点で必要なプロパティをすべて宣言しており
（`LC_Page::$arrErr` など）、`#[AllowDynamicProperties]` は付いていない。宣言に無い名前を
足すと PHP 8.2 以降で `Creation of dynamic property ... is deprecated` が出る。
本体は `SC_Helper_HandleError::load()` で `error_reporting(E_ALL & ~E_NOTICE & ~E_USER_NOTICE)`
としていて **E_DEPRECATED を拾う**ため、`data/logs/error.log` に画面表示のたびに積まれる
（#27 と同種の問題）。

なお、`prefilterTransform` で差し込む断片の中の Smarty タグ自体は有効
（`'pre'` フィルタなのでコンパイル前のソースを書き換えるため、差し込んだタグはコンパイルされる）。
使えないのは「ページオブジェクト経由で値を渡す」側であって、Smarty タグではない。

### prefilter はコンパイル時にしか走らない

`prefilterTransform` は Smarty のコンパイル時のみ実行される。`templates_c/` にコンパイル済み
ファイルがあると走らないため、テンプレートだけ差し替えたときはキャッシュ削除が要る。
インストール／アップデート経路では本体・`plugin_update.php` が破棄するので通常は意識不要。

### ページクラスの tpl_mainno はメニューのハイライト先

`LC_Page_Admin_*::init()` の `tpl_mainno` / `tpl_subno` が、どのメニューを `on` にするかを決める。
**メニューを移したら `tpl_mainno` も合わせる。** ずれたままだと、店舗オーナーが開いたときに
ハイライト先が CSS で隠された要素になり表示が崩れる。

## EcAuth 連携で踏みやすい罠

### ecauth_subject は client_id 変更時に設定画面がクリアする

`SC_Helper_EcAuthLogin2::ensureB2BUser()` は `b2b_subject` を `dtb_member.ecauth_subject` に
永続化し、値があれば**無条件に再利用**する。一方 EcAuth 側の `B2BUser.Subject` はグローバル一意
なので、**テスト用テナントの `client_id` で試した後に本番用へ差し替えると、別 Organization に
同じ subject を登録しようとして必ず失敗する**（`register/options` が 400）。

そのため `LC_Page_Admin_EcAuthLogin2_Config::doPostMode()` が保存前後の `client_id` を比較し、
変わっていれば `SC_Helper_EcAuthLogin2::clearMemberEcauthSubjects()` で
`dtb_member.ecauth_subject` を一括クリアする（#18）。テナントを移す以上、古い subject に
紐づくパスキーはどのみち使えないため実害はない。設定画面側は送信前に `confirm()` で確認する
が、**確認はあくまで UI 上の保険**で、クリアの判断はサーバー側の新旧比較が行う。

**クリアは `saveConfig()` より先に実行する。** `SC_Query` は `force_run=false`（既定）だと
DB エラーで `trigger_error(E_USER_ERROR)` を呼びスクリプトごと終了するため、2 つの UPDATE を
try/catch で束ねられない。先に `client_id` を保存するとクリア側で落ちたときに「新しい
`client_id` + 古い subject」が残り、再保存しても新旧が同値になってクリア判定が立たず、
管理画面から復旧できなくなる（手動 SQL 送り）。逆順なら落ちても接続先は旧のままで、
保存し直せばやり直せる。

`dtb_customer.ecauth_subject` は、お客様用の Client ID を**別のものに変えたとき**だけ
`clearCustomerEcauthSubjects()` で消す。比べる相手は `front_client_id` ではなく
`front_subject_client_id`（空にして保存した後も残る）なので、いったん空にして同じ値に戻しても消えない。

自動クリアが効かない環境（旧バージョンのまま運用している等）でこの症状に当たった場合、
EcAuth 側のログに `Failed to create or retrieve B2BUser: <uuid>` が出ていればこれ。
手動での回避は対象管理者の `ecauth_subject` をクリアすること。

```sql
-- 123 は対象の管理者 ID（dtb_member.member_id）に置き換えて実行する
UPDATE dtb_member SET ecauth_subject = NULL, update_date = CURRENT_TIMESTAMP WHERE member_id = 123;
```

### external_id は `member:{member_id}`、表示名は `user_name`（EcAuthDocs#110）

`register/options` に渡す `external_id` は、EcAuth が発行元（`client_id`）ごとにハッシュ化して
保持し「同じ値なら同じ管理者」と解決するキー。**1.1.0 までは `login_id` を送っていた**が、
管理画面から変更できる値なので恒久キーにならず、1.1.1 から
`SC_Helper_EcAuthLogin2::buildExternalId()` が組み立てる `member:{dtb_member.member_id}` に変えた。
接頭辞は、旧バージョンが送った数字のみの `login_id` のハッシュと衝突させないためのもの
（根拠はメソッドの docblock）。4 系プラグイン（`Service/B2BExternalId`）も同じ形式で、
**変えると既存の identity と一致しなくなる**。`tests/Unit/ExternalIdTest.php` で固定。

認証器・パスキー管理画面に表示されるアカウント名（WebAuthn `user.name`）は EcAuth が
`external_id` から作っていたため、`member:2` が表示されないよう `user_name` に `login_id` を
別途渡す（EcAuth#544 で追加された任意項目）。`tests/admin-passkey-flow.spec.ts` の
「パスキーを新規登録する」が `options.user.name === login_id` を検証している。

移行の挙動: 旧 `hash(login_id)` の identity は EcAuth 側に残り、更新後に管理者が次にパスキーを
追加した時点で `hash(member:{member_id})` の identity が**追加**される（同一 subject の下に共存）。
それまでの間に `ecauth_subject` を失う操作（再インストール・`client_id` 変更）をすると、
`external_id` によるフォールバックが効かず新しい B2BUser が作られ、旧パスキーは再登録になる。

### リダイレクトで終わるページは skip_load_page_layout を立てる

`LC_Page::init()` は `skip_load_page_layout` が false のままだと `SCRIPT_NAME` をキーに
`dtb_pagelayout` を引きに行き、レコードが無いと「ページ情報を取得できませんでした」
「メイン部のテンプレートが存在しません」の `E_USER_WARNING` を 2 行出す。`callback.php` は
これを**認証成功のたびに** `data/logs/error.log` へ積んでいた（#27）。

`ecauth/*` のページはテンプレートを描画せずリダイレクトで終わるため、`init()` の
**`parent::init()` より前**にこのフラグを立てる。`LC_Page` 継承を外す必要はない。
なお `SC_Response_Ex::sendRedirect()` は内部で `exit` するので、これらのページの
`sendResponse()` は到達しない（呼ばない）。

管理画面側で同じ問題が起きないのは、`LC_Page_Admin::init()` が `parent::init()` を呼ばず
完全に上書きしているため。フロント側の `LC_Page_*` を新設するときだけ気にすればよい。

### 画面を出すページは、本体のページの配置を借りる

マイページのパスキー画面（`LC_Page_EcAuthLogin2_CustomerPasskey`）は `dtb_pagelayout` に行を足さず、
`skip_load_page_layout` を立ててから `sfGetPageLayout()` で「MYページ」の配置を読む。行を足すとテンプレートを
本体のディレクトリに置く必要があり、店舗が変えた配置とも別になるため。

### 会員の変更はリクエストの終わりに読み直して見つける

会員の更新を 1 か所で捕まえるフックは本体に無い。退会や会員情報の変更は `sendRedirect()` で終わるので、
`_action_after` も呼ばれない。`SC_Helper_EcAuthLogin2_CustomerSync` は、処理の前に会員の行を控え、
`register_shutdown_function` で読み直して比べる。

- **入口は `preProcess()`**。本体は `method_exists()` で確かめてから全ページのスーパーフックに登録する。
  `$HOOK_POINTS` に足すと、アップデート直後に OPcache に残った旧版のクラスで無いメソッドを呼び、PHP 8 では画面が落ちる
- 会員を変更する画面を増やしたら `resolveTarget()` にも足す
- リクエストの終わりに `inTransaction()` なら、本体の処理が途中で終わっている。記録も送信もしない
- 送るときは会員の行を `FOR UPDATE` でロックして、状態を読み直す。PostgreSQL は `SET` を PREPARE できないので、
  ロック待ちの上限は `set_config()` で指定する

### 会員登録と会員編集は preProcess() と process() で挟む

`SC_Helper_EcAuthLogin2_CustomerEntry` が、会員登録・確認リンク・管理画面の会員編集の 3 画面だけを扱う。
`process()` も `preProcess()` と同じく、メソッドがあれば本体が登録する（`LC_Page_process`）。`$HOOK_POINTS` には足さない。

- パスワードは本体の処理の前に `$_POST` で置き換える。本体の確認画面は `arrForm` を hidden で出すので、
  描画の前に `arrForm` から消す
- 確認リンクの処理は `sendRedirect()` で終わり、`process()` は呼ばれない。`LC_Page_Regist_action_regist` を、
  その場で `addAction()` する。本体が `secret_key` を作り直すので、会員は処理の前に控える
- 完了画面でパスキーを作る許可（`grantCreationAfterEntry()`）は `token` を持つ。本人確認で出した許可には無く、
  ログインせずには使えない。本体のログアウトはプラグインのセッションの値を消さないので、`start()` で消す。
  `token` は許可ごとに変わるので、画面のトークンの代わりに `X-CSRF-TOKEN` で送る
- 2.17 系の本体は、確認リンクを開いた会員をログインさせる。2.25 系はさせない
- 仮会員のメールアドレスが変わったときの確認リンクの作り直しは、お客様用を設定していない店舗でも行う。
  省くと、設定する前に変えた分の古いリンクが、設定した後に使えてしまう

### 会員のログインに SC_Customer::setLogin() を使わない

メールアドレスで会員を引き、携帯メールアドレスにも一致するので、別の会員でログインし得る。`ecauth_subject` で
1 件に決まった会員の行を `customer_data` に入れて `startSession()` を呼び、その後でセッション ID を作り直す。
顧客用の API では `SC_Helper_Session::isValidToken()` も使わない。一致しないと画面のトークンごと消すため。

### EcAuth API の日時は ISO 8601 (UTC)

`created_at` / `last_used_at` は `2026-08-07T09:53:16+00:00` 形式で返る。表示するときは
ローカル時刻へ変換する（`LC_Page_Admin_EcAuthLogin2_Passkey::formatDateTime()`）。タイムゾーンは
`Asia/Tokyo` を直書きせず `date_default_timezone_get()` に従う。本体が `SC_Initial` で
`date_default_timezone_set('Asia/Tokyo')` を実行済みのため、本体設定に追従できる。

### プラグインの接続先は client_id から解決される

プラグインは `/platform/v1/client-resolve` に `client_id` を投げ、返ってきた `base_url`
（`https://{tenant}.ec-auth.io`）を設定値として保存し、以降の API 呼び出しをそこへ送る。
`SC_Helper_EcAuthLogin2::CLIENT_RESOLVE_PATH` / `DEFAULT_DISCOVERY_URL` を参照。
`client-resolve` の応答は無条件に信頼せず `SC_Helper_EcAuthLogin2_BaseUrl` で検証している
（応答が汚染されるとトークン交換先ごと攻撃者のホストに向くため）。

### Client は管理者用とお客様用の 2 つ

Client ID の形は管理者用が `ec-{組織コード}-{32 桁}`、お客様用が `ec-{組織コード}-front-{32 桁}`。
逆の欄に入れると管理者全員の紐付けを消しかねないので、設定画面は**保存前に**止める。
組織コード自体が `-front` で終わることがあり、形だけでは決まらない。判定は
`SC_Helper_EcAuthLogin2_FrontClient` に置き、EC-CUBE 4 系プラグインの `FrontClientPolicy` と規則を揃える。

会員のパスキーの規則（`SC_Helper_EcAuthLogin2_CustomerPasskey`）と回数の上限（`SC_Helper_EcAuthLogin2_RateLimit`）も、
4 系の `CustomerPasskeyService` とレート制限の設定に揃える。会員登録（`SC_Helper_EcAuthLogin2_CustomerEntry`）は
`CustomerEntryListener` と `CustomerChangeListener` に揃える。片方だけを変えない。

## コーディング規約

- 行末の空白は削除、改行コードは LF
- PHP 7.4 で動くこと（`public const` は可、アロー関数や `match` は不可）
- コミット前に `composer cs-check` と `composer phpstan` を通す
- コミットメッセージは Conventional Commits + 日本語本文
- 本体のコアファイルを書き換えない。プラグインは**管理画面の Web インストーラーから導入できる**
  ことが絶対条件で、コア改変や docker 側の後付け修正に依存してはいけない
