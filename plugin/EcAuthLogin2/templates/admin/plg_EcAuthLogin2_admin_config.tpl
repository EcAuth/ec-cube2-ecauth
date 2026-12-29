<!--{*
 * EcAuthLogin2 設定画面テンプレート
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 *}-->
<!--{*
 * この画面は プラグイン管理 > 「プラグイン設定」から
 *   eccube.openWindow('../load_plugin_config.php?plugin_id=N', 'load', 615, 400)
 * で開かれるポップアップ。615x400 は EC-CUBE 本体
 * (admin/ownersstore/plugin.tpl) のハードコードで変更できない。
 *
 * 通常の管理画面フレーム (MAIN_FRAME) は #contents が 1000px、
 * #navi-wrap が 1030px の固定幅で、この幅にはそもそも収まらない。
 * EC-CUBE はポップアップ用に専用レイアウトを持っており
 * (#popup-container が 560px)、そちらを使うのが本来の作り。
 * LC_Page_Admin_EcAuthLogin2_Config::init() が setTemplate() で
 * このテンプレートを直接描画するようにしているため、
 * ヘッダ／フッタはここで include する。
 *}-->
<!--{include file="`$smarty.const.TEMPLATE_ADMIN_REALDIR`admin_popup_header.tpl"}-->

<style>
/* #popup-container は 560px。size="60" の input はそのままだとセルを
   押し広げて横スクロールを生むので、セル幅に追従させる。 */
.ecauth-config table.list {
    width: 100%;
    table-layout: fixed;
}
.ecauth-config table.list th {
    width: 34%;
    word-break: break-word;
    /* 本体の背景画像は高さが足りず、背の高い行では下側に帯が出る。 */
    background: #f4f5f5;
}
.ecauth-config table.list td {
    word-break: break-word;
}
.ecauth-config input[type="text"],
.ecauth-config input[type="password"],
.ecauth-config input[type="url"] {
    width: 100%;
    max-width: 100%;
    box-sizing: border-box;
}
.ecauth-config .card {
    overflow-wrap: break-word;
}
</style>
<div class="ecauth-config">
    <h2>EcAuth Login プラグイン設定</h2>

    <!--{* ポップアップを開いてすぐ目に入るように、入力欄より前に出す *}-->
    <!--{if !$customer_confirm_mail_enabled}-->
    <div id="ecauth-customer-confirm-mail-notice" role="alert" style="margin: 0 0 1em; padding: 0.8em; background: #fff8e1; border: 1px solid #e0c36a; border-left-width: 6px; font-size: 0.9em; line-height: 1.6;">
        <p style="margin: 0 0 0.4em; font-size: 1.1em;"><strong>警告: 会員登録時の確認メール（仮会員）が無効です</strong></p>
        登録されたメールアドレスが本人のものか確かめられないため、お客様用のパスキーを使う場合は有効にしてください。無効のままでは、パスキーだけでの新規会員登録を使えません。<br />
        「システム設定 &gt; パラメーター設定」の CUSTOMER_CONFIRM_MAIL を true にすると有効になります。
    </div>
    <!--{/if}-->

    <!--{if $arrErr}-->
    <div class="message" style="color: #e60012; margin-bottom: 1em;">
        <ul>
        <!--{foreach key=field item=msg from=$arrErr}-->
            <li><!--{$msg|h}--></li>
        <!--{/foreach}-->
        </ul>
    </div>
    <!--{/if}-->

    <div class="card" style="margin-bottom: 1.5em; padding: 1em; background: #f8f9fa; border-radius: 4px;">
        <h3>Client ID / Client Secret の取得方法</h3>
        <p>本プラグインのご利用には、EcAuth が発行する Client ID と Client Secret が必要です。まだお持ちでない場合は、以下の手順で取得してください。管理者 5 ユーザーまで無料でご利用いただけます。</p>
        <p>申し込みからパスキーの登録までの手順は、導入ガイドで説明しています。 <a id="ecauth-guide-link" href="<!--{$guide_url|h}-->" target="_blank" rel="noopener noreferrer">導入ガイドを開く</a></p>

        <h4 style="margin-top: 1.2em;">はじめて EcAuth をご利用の場合</h4>
        <ol style="margin: 0.5em 0 1em 1.5em;">
            <li style="margin-bottom: 0.3em;">下の「EcAuth に申し込む」ボタンから申込フォームを開き、メールアドレスとサイトの情報を入力します。</li>
            <li style="margin-bottom: 0.3em;">入力したメールアドレス宛に確認メールが届きます。メール内のリンクを開くと、EcAuth のアカウントが作成されます。</li>
            <li>EcAuth のマイページに管理者用の Client ID と Client Secret が表示されます。これを下の設定欄に入力し、「登録」ボタンを押してください。</li>
        </ol>
        <p>
            <a class="btn-action" id="ecauth-signup-link" href="<!--{$signup_url|h}-->" target="_blank" rel="noopener noreferrer">EcAuth に申し込む</a>
        </p>

        <hr style="margin: 1.2em 0; border: none; border-top: 1px solid #ddd;" />

        <h4>すでにお申し込み済みの場合</h4>
        <p>申込は不要です。EcAuth のマイページを開くと、ご契約中のショップの Client ID と Client Secret を確認できます。Client Secret が分からなくなった場合は、マイページから再発行できます。</p>
        <p style="margin-bottom: 0;">
            <a class="btn-action" id="ecauth-mypage-link" href="<!--{$mypage_url|h}-->" target="_blank" rel="noopener noreferrer">EcAuth マイページを開く</a>
        </p>
    </div>

    <form name="form1" id="form1" method="post" action="">
        <input type="hidden" name="<!--{$smarty.const.TRANSACTION_ID_NAME}-->" value="<!--{$transactionid}-->" />
        <input type="hidden" name="mode" value="save" />
        <input type="hidden" name="shown_front_subject_client_id" value="<!--{$saved_front_subject_client_id|h}-->" />

        <table class="list">
            <tr>
                <th>管理者用<br />Client ID <span style="color: #e60012;">*</span></th>
                <td>
                    <!--{* client_id は "ec-{組織コード}-{UUID32桁}" で 50 文字を超えうる。
                           maxlength が短いとブラウザが静かに切り詰め、Base URL の自動解決に失敗する。 *}-->
                    <!--{* data-saved は「保存済みの値」。JS 側でこれと入力値を比べて
                           テナント変更の確認ダイアログを出す。値を JS リテラルに
                           直接埋めるとエスケープを誤りやすいので属性経由で渡す。 *}-->
                    <input type="text" name="client_id" id="ecauth-client-id" value="<!--{$arrForm.client_id.value|h}-->" data-saved="<!--{$saved_client_id|h}-->" size="60" maxlength="<!--{$smarty.const.MTEXT_LEN}-->" />
                    <p style="color: #666; font-size: 0.9em;">Client ID を別のテナントのものに変更すると、登録済みのパスキーは使えなくなります。</p>
                </td>
            </tr>
            <tr>
                <th>管理者用<br />Client Secret <!--{if !$has_client_secret}--><span style="color: #e60012;">*</span><!--{/if}--></th>
                <td>
                    <input type="password" name="client_secret" value="" size="60" maxlength="<!--{$smarty.const.MTEXT_LEN}-->"
                        placeholder="<!--{if $has_client_secret}-->●●●●●●●●●●●●●●●●（保存済み。変更時のみ入力）<!--{/if}-->" autocomplete="new-password" />
                </td>
            </tr>
            <tr>
                <th>お客様用<br />Client ID</th>
                <td>
                    <!--{* data-saved は、会員のパスキーが紐付いている Client ID。空にして保存した後も残る。 *}-->
                    <input type="text" name="front_client_id" id="ecauth-front-client-id" value="<!--{$arrForm.front_client_id.value|h}-->" data-saved="<!--{$saved_front_subject_client_id|h}-->" size="60" maxlength="<!--{$smarty.const.MTEXT_LEN}-->" />
                    <p style="color: #666; font-size: 0.9em;">ショップの会員がパスキーでログインできるようにする設定です。EcAuth のマイページで、お客様用の Client ID と Client Secret を確認して入力してください。使わない場合は空のままで構いません。</p>
                    <p style="color: #666; font-size: 0.9em;">設定の手順と、お客様に配るパスキーの設定方法の案内は、導入ガイドにあります。 <a id="ecauth-front-guide-link" href="<!--{$guide_url|h}-->" target="_blank" rel="noopener noreferrer">導入ガイドを開く</a></p>
                    <p style="color: #666; font-size: 0.9em;">別の Client ID に変更すると、会員が登録したパスキーは使えなくなり、登録し直しが必要になります。空にすると会員のパスキーは使えなくなりますが、同じ Client ID に戻せばまた使えます。</p>
                </td>
            </tr>
            <tr>
                <th>お客様用<br />Client Secret</th>
                <td>
                    <input type="password" name="front_client_secret" value="" size="60" maxlength="<!--{$smarty.const.MTEXT_LEN}-->"
                        placeholder="<!--{if $has_front_client_secret}-->●●●●●●●●●●●●●●●●（保存済み。変更時のみ入力）<!--{/if}-->" autocomplete="new-password" />
                </td>
            </tr>
            <!--{* アイコンは FIDO Alliance の商標で、利用規約に同意した人が入手するものなので同梱しない。
                   店舗が自分のテンプレートに置けるよう、手順だけを案内する。 *}-->
            <tr>
                <th>パスキーの<br />アイコン・バナー<br />（任意）</th>
                <td id="ecauth-front-icon-guide">
                    <p style="color: #666; font-size: 0.9em;">ログイン画面に、パスキーのアイコンや「パスキーでログインできます」といったバナーを表示できます。表示しなくても、パスキーは使えます。</p>
                    <ol style="margin: 8px 0 8px 1.5em; color: #666; font-size: 0.9em; list-style: decimal;">
                        <li>パスキーのアイコンは FIDO Alliance の商標です。FIDO Alliance のページから、利用規約に同意して入手します。アイコンの色は変えられません。明るい背景には黒、濃い背景には白のファイルを使ってください。<br /><a href="https://fidoalliance.org/get-the-passkey-icon/" target="_blank" rel="noopener noreferrer">パスキーのアイコンを入手する（FIDO Alliance）</a></li>
                        <li>「コンテンツ管理 &gt; ファイル管理」を開き、最初に表示されるフォルダー（user_data）に画像をアップロードします。別のフォルダーに置く場合は、次の例のファイル名の前にフォルダー名を足してください。</li>
                        <li>「デザイン管理 &gt; ページ詳細設定」の「MYページ/ログイン」で、表示したい場所に次のように書きます。ファイル名と大きさは、アップロードした画像に合わせてください。
<pre style="margin: 8px 0 0; padding: 8px; border: 1px solid #ccc; background: #f7f7f7; overflow-x: auto;">&lt;div data-ecauth-slot="login"&gt;
    &lt;img src="&lt;!--{$smarty.const.ROOT_URLPATH}--&gt;user_data/passkey.svg" alt="パスキーでログインできます" style="height: 40px;" /&gt;
&lt;/div&gt;</pre>
                        </li>
                    </ol>
                    <p style="color: #666; font-size: 0.9em;">「パスキーでログイン」のボタンは、この囲みの中の、画像の下に表示されます。囲みを書かない場合は、今までどおり「ログイン」ボタンの下に表示されます。バナーには、店舗で作った画像も使えます。</p>
                </td>
            </tr>
            <tr>
                <th>EcAuth Base URL</th>
                <td>
                    <input type="url" name="ecauth_base_url" value="<!--{$arrForm.ecauth_base_url.value|h}-->" size="60" maxlength="<!--{$smarty.const.URL_LEN}-->" placeholder="https://shop1.ec-auth.io" />
                    <p style="color: #666; font-size: 0.9em;">通常は未入力で構いません。管理者用 Client ID から自動解決されます。</p>
                </td>
            </tr>
            <tr>
                <th>RP ID</th>
                <td>
                    <input type="text" name="rp_id" value="<!--{$arrForm.rp_id.value|h}-->" size="60" maxlength="<!--{$smarty.const.MTEXT_LEN}-->" />
                    <p style="color: #666; font-size: 0.9em;">未設定の場合、サイトのホスト名が使用されます。</p>
                </td>
            </tr>
            <tr>
                <th>Provider Name<br /><small>(B2C 用)</small></th>
                <td>
                    <input type="text" name="provider_name" value="<!--{$arrForm.provider_name.value|h}-->" size="60" maxlength="<!--{$smarty.const.STEXT_LEN}-->" />
                    <p style="color: #666; font-size: 0.9em;">B2C ソーシャルログイン時のフェデレーション先プロバイダ名（federate-oauth2 等）。</p>
                </td>
            </tr>
        </table>

        <div class="btn_area" style="margin-top: 1em;">
            <button type="submit" class="btn-action">登録</button>
        </div>
    </form>

    <!--{*
     * 管理画面のパスワード認証の状態。読み取り専用。
     *
     * 切り替えを画面から行えるようにしない（＝ dtb_plugin に持たせない）のは、
     * 管理画面を奪われた攻撃者に無効化を解除させないため。ファイル
     * (data/config/config.php) を書ける権限がなければ戻せない、という
     * 性質そのものがこの機能の価値なので、ここでは状態の表示だけに留める。
     *
     * 表示する目的は、定数の書き方を誤って「無効化したつもりで有効のまま」に
     * なっていないかを運営者が目視で確認できるようにすること。
     *}-->
    <div class="card" style="margin-top: 2em; padding: 1em; background: #f8f9fa; border-radius: 4px;">
        <h3>管理画面のパスワード認証</h3>
        <p style="margin-bottom: 0.8em;">
            現在の状態:
            <!--{if $password_login_disabled}-->
            <strong id="ecauth-password-login-status" data-status="disabled" style="color: #e60012;">無効化中（パスキーのみ）</strong>
            <!--{else}-->
            <strong id="ecauth-password-login-status" data-status="enabled">有効（ID とパスワードでログインできます）</strong>
            <!--{/if}-->
        </p>

        <p style="margin-bottom: 0.5em;">この設定はこの画面からは変更できません。EC-CUBE の <strong style="font-weight: normal;">data/config/config.php</strong> に次の 1 行を追記すると、管理画面のパスワードログインを無効化できます。</p>
        <pre style="margin: 0 0 0.8em; padding: 0.6em; background: #fff; border: 1px solid #ddd; border-radius: 4px; overflow-x: auto; font-size: 0.85em;">defined('<!--{$password_login_const_name|h}-->') or define('<!--{$password_login_const_name|h}-->', true);</pre>
        <p style="color: #666; font-size: 0.9em; margin-bottom: 0.5em;">元に戻すときは、この行を削除するかコメントアウトしてください。データベースの変更は不要です。</p>
        <p style="color: #e60012; font-size: 0.9em; margin-bottom: 0;">無効化する前に、管理者全員がパスキーを登録済みであることを必ず確認してください。パスキーを登録していない管理者は、この設定を戻すまで管理画面にログインできなくなります。</p>
    </div>

    <!--{if $has_client_secret}-->
    <div class="card" style="margin-top: 2em; padding: 1em; background: #f8f9fa; border-radius: 4px;">
        <h3>次のステップ</h3>
        <p>接続設定が完了しました。続けて管理者用のパスキーを登録すると、管理画面にパスキーでログインできるようになります。</p>
        <a class="btn-action" href="<!--{$smarty.const.HTTPS_URL}--><!--{$smarty.const.ADMIN_DIR}-->ecauth/passkey.php" target="_blank" rel="noopener">
            パスキーを登録する
        </a>
    </div>
    <!--{/if}-->
</div>

<script>
(function () {
    // 接続先（Client ID）を変えると、サーバー側で登録済みパスキーの紐付けを解除する。
    // 取り返しのつく操作ではないので、送信前に確認を挟む。
    // なお確認はあくまで UI 上の保険で、実際の解除は保存処理側が
    // 新旧の Client ID の比較で判断する（JS を経由しない送信でも整合する）。
    var form = document.getElementById('form1');
    var admin = document.getElementById('ecauth-client-id');
    var front = document.getElementById('ecauth-front-client-id');
    if (!form || !admin || !front) { return; }

    // サーバー側の hasClientIdChanged() は新旧どちらも trim して比べるので、合わせる。
    // 初回登録（保存済みの値が空）と、値が変わっていない場合は確認しない。
    function isChanged(input) {
        var saved = (input.getAttribute('data-saved') || '').replace(/^\s+|\s+$/g, '');

        return saved !== '' && saved !== input.value.replace(/^\s+|\s+$/g, '');
    }

    form.addEventListener('submit', function (event) {
        if (isChanged(admin) && !window.confirm(
            '接続先のテナント (管理者用 Client ID) を変更しようとしています。\n\n'
            + '管理者の登録済みのパスキーはすべて使えなくなり、EcAuth との紐付けが解除されます。\n'
            + '各管理者は、パスワードでログインしてパスキーを登録し直す必要があります。\n\n'
            + '続行しますか？'
        )) {
            event.preventDefault();

            return;
        }
        // 空にするだけなら紐付けは残るので、確認しない。
        if (front.value.replace(/\s/g, '') !== '' && isChanged(front) && !window.confirm(
            'お客様用 Client ID を変更しようとしています。\n\n'
            + '会員が登録したパスキーはすべて使えなくなり、登録し直しが必要になります。\n\n'
            + '続行しますか？'
        )) {
            event.preventDefault();
        }
    });
})();
</script>

<!--{include file="`$smarty.const.TEMPLATE_ADMIN_REALDIR`admin_popup_footer.tpl"}-->
