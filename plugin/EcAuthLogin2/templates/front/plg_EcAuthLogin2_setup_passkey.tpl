<!--{*
 * EcAuthLogin2 パスワードでログインした直後の、パスキーの設定の案内（PC・スマートフォン共用）
 * Copyright (C) 2026 EcAuth
 *
 * 見た目は同梱した ecauth-auth.css の部品で組む。色や寸法をここに書かない。
 *}-->
<link rel="stylesheet" href="<!--{$ecauth_auth_css_url|h}-->" />

<!--{if $is_smartphone}-->
<section id="mypagecolumn">
<!--{else}-->
<div id="mypagecolumn">
<!--{/if}-->
    <h2 class="title"><!--{$tpl_title|h}--></h2>
    <div class="ecauth-ui-inset">
        <div id="ecauth-passkey-setup" class="ecauth-ui ecauth-ui-panel">
            <div id="ecauth-passkey-setup-create">
                <div class="ecauth-ui-title" role="heading" aria-level="3">パスキーを設定して、次からのログインを簡単にしましょう</div>
                <div class="ecauth-ui-account"><!--{$login_email|h}--></div>
                <div class="ecauth-ui-text">パスキーを設定すると、指紋・顔認証や端末の画面ロックでログインできます。パスワードの入力は要りません。</div>
                <div class="ecauth-ui-stack">
                    <!--{* この画面ですることは 1 つなので、このボタンだけは塗りつぶす *}-->
                    <button type="button" id="ecauth-passkey-setup-button" class="ecauth-ui-button ecauth-ui-button--block ecauth-ui-button--primary data-role-none" data-role="none">パスキーを設定する</button>
                    <div id="ecauth-passkey-setup-message" role="alert" hidden></div>
                    <form method="post" action="<!--{$smarty.const.ROOT_URLPATH}-->mypage/ecauth_passkey_setup.php" data-ajax="false">
                        <input type="hidden" name="<!--{$smarty.const.TRANSACTION_ID_NAME}-->" value="<!--{$transactionid|h}-->" />
                        <input type="hidden" name="mode" value="later" />
                        <button type="submit" id="ecauth-passkey-setup-later" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none">今はしない</button>
                    </form>
                </div>
                <div class="ecauth-ui-hint">後からでも、マイページの「パスキー」から設定できます。</div>
            </div>
            <div id="ecauth-passkey-setup-done" hidden>
                <div class="ecauth-ui-notice ecauth-ui-notice--success" role="status">パスキーを設定しました。次回から、パスキーでログインできます。</div>
                <a id="ecauth-passkey-setup-continue" class="ecauth-ui-button ecauth-ui-button--block ecauth-ui-button--primary" href="<!--{$smarty.const.ROOT_URLPATH}-->mypage/ecauth_passkey_setup.php?mode=done" rel="external" data-role="none">続ける</a>
            </div>
        </div>
    </div>
<!--{if $is_smartphone}-->
</section>
<!--{else}-->
</div>
<!--{/if}-->

<script src="<!--{$ecauth_auth_js_url|h}-->"></script>
<script>
(function () {
    var API_URL = '<!--{$smarty.const.ROOT_URLPATH}-->ecauth/customer/';
    var CSRF_TOKEN = '<!--{$transactionid|h}-->';
    var NOT_SUPPORTED = 'このブラウザではパスキーを設定できません。';
    var PROCESSING = '処理しています';
    var MESSAGES = {
        cancelled: '操作を中止しました。もう一度お試しください。',
        too_many_requests: '操作の回数が多すぎます。しばらく待ってからお試しください。',
        payment_required: '現在、新しいパスキーのご利用を受け付けていません。',
        already_registered: 'この端末のパスキーは、すでに登録されています。',
        registration_conflict: '登録の途中で会員情報が変わりました。もう一度「パスキーを設定する」を押してください。',
        reauthentication_required: 'パスキーを設定できる時間が過ぎました。マイページの「パスキー」から設定できます。',
        error: 'パスキーを設定できませんでした。時間をおいて、マイページの「パスキー」からお試しください。'
    };
    var root = document.getElementById('ecauth-passkey-setup');
    var button = document.getElementById('ecauth-passkey-setup-button');
    var message = document.getElementById('ecauth-passkey-setup-message');

    // スマートフォン用のテンプレートの jQuery Mobile が、スクリプトをもう一度実行することがある
    if (root.getAttribute('data-ready')) {
        return;
    }
    root.setAttribute('data-ready', '1');

    // 同梱した auth-js を読み込めなかったときも、「今はしない」で先へ進める
    if (!window.EcAuth) {
        button.hidden = true;
        message.className = 'ecauth-ui-notice ecauth-ui-notice--error';
        message.textContent = MESSAGES.error;
        message.hidden = false;

        return;
    }
    var ui = EcAuth.ui;
    ui.applyTone(root);

    if (!ui.isSupported()) {
        // 利用者の操作の失敗ではないので、エラーの色にしない
        button.hidden = true;
        ui.showNotice(message, 'info', NOT_SUPPORTED);

        return;
    }
    button.addEventListener('click', function () {
        ui.setBusy(button, true, PROCESSING);
        ui.hideNotice(message);
        EcAuth.webauthn.register({
            optionsUrl: API_URL + 'register-options.php',
            verifyUrl: API_URL + 'register-verify.php',
            csrfToken: CSRF_TOKEN
        }).then(function () {
            document.getElementById('ecauth-passkey-setup-create').hidden = true;
            document.getElementById('ecauth-passkey-setup-done').hidden = false;
        }).catch(function (error) {
            ui.setBusy(button, false);
            ui.showNotice(message, 'error', ui.describeError(error, MESSAGES));
        });
    });
})();
</script>
