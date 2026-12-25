<!--{*
 * EcAuthLogin2 マイページのパスキー（PC・スマートフォン共用）
 * Copyright (C) 2026 EcAuth
 *
 * 見出しとナビの囲み方だけが端末で違う。本体の mypage/refusal.tpl に合わせている。
 *}-->
<style>
    .ecauth-passkey [hidden] { display: none !important; }
    .ecauth-passkey { font-size: 14px; line-height: 1.6; }
    .ecauth-passkey p { margin: 0 0 16px; }
    .ecauth-passkey h4 { margin: 0 0 8px; font-size: 16px; font-weight: bold; }
    .ecauth-passkey-error { color: #c0392b; }
    .ecauth-passkey-list { margin: 24px 0; padding: 0; border-top: 1px solid #ccc; list-style: none; }
    .ecauth-passkey-list li { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 16px 0; border-bottom: 1px solid #ccc; }
    .ecauth-passkey-name { font-weight: bold; }
    .ecauth-passkey-date { font-size: 12px; }
    .ecauth-passkey-form { max-width: 420px; margin-top: 24px; }
    .ecauth-passkey button { box-sizing: border-box; padding: 8px 16px; border: 1px solid #888; border-radius: 4px; background: #fff; color: #333; font-size: 14px; line-height: 1.4; cursor: pointer; }
    .ecauth-passkey button:hover { background: #f5f5f5; }
    .ecauth-passkey button:disabled { opacity: .6; cursor: default; }
    .ecauth-passkey .ecauth-passkey-wide { display: block; width: 100%; margin-bottom: 24px; padding: 12px 16px; font-size: 16px; font-weight: bold; }
    .ecauth-passkey-form label { display: block; }
    .ecauth-passkey-form input[type="password"] { box-sizing: border-box; width: 100%; margin: 4px 0 12px; padding: 10px; border: 1px solid #888; border-radius: 4px; font-size: 16px; }
</style>

<!--{if $is_smartphone}-->
<section id="mypagecolumn">
    <h2 class="title"><!--{$tpl_title|h}--></h2>
    <!--{include file=$tpl_navi}-->
    <h3 class="title_mypage"><!--{$tpl_subtitle|h}--></h3>
    <div class="ecauth-passkey" style="padding: 0 10px;">
<!--{else}-->
<div id="mypagecolumn">
    <h2 class="title"><!--{$tpl_title|h}--></h2>
    <!--{include file=$tpl_navi}-->
    <div id="mycontents_area">
        <h3><!--{$tpl_subtitle|h}--></h3>
        <div class="ecauth-passkey">
<!--{/if}-->

<!--{if $passkey_notice == 'added'}-->
    <p id="ecauth-passkey-success" role="status" style="font-weight: bold;">パスキーを追加しました。</p>
<!--{elseif $passkey_notice == 'deleted'}-->
    <p id="ecauth-passkey-success" role="status" style="font-weight: bold;">パスキーを削除しました。</p>
<!--{elseif $passkey_notice == 'delete_failed'}-->
    <p class="ecauth-passkey-error" role="alert">パスキーを削除できませんでした。時間をおいてお試しください。</p>
<!--{/if}-->

    <p>パスキーを登録すると、指紋・顔認証や端末の画面ロックでログインできます。パスワードの入力は要りません。</p>

<!--{if $passkeys === null}-->
    <p class="ecauth-passkey-error">パスキーの一覧を取得できませんでした。時間をおいて開き直してください。</p>
<!--{elseif !$passkeys}-->
    <p>登録済みのパスキーはありません。</p>
<!--{else}-->
    <ul class="ecauth-passkey-list">
    <!--{foreach from=$passkeys item=passkey}-->
        <li>
            <div>
                <div class="ecauth-passkey-name"><!--{$passkey.device_name|default:'名前のないパスキー'|h}--></div>
                <div class="ecauth-passkey-date">登録: <!--{$passkey.created_at|h}--></div>
                <div class="ecauth-passkey-date"><!--{if $passkey.last_used_at}-->最後に使った日時: <!--{$passkey.last_used_at|h}--><!--{else}-->まだ使っていません<!--{/if}--></div>
            </div>
            <form method="post" class="ecauth-passkey-delete" action="<!--{$smarty.const.ROOT_URLPATH}-->mypage/ecauth_passkey.php" data-ajax="false">
                <input type="hidden" name="<!--{$smarty.const.TRANSACTION_ID_NAME}-->" value="<!--{$transactionid|h}-->" />
                <input type="hidden" name="mode" value="delete" />
                <input type="hidden" name="credential_id" value="<!--{$passkey.credential_id|h}-->" />
                <button type="submit" class="data-role-none" data-role="none">削除</button>
            </form>
        </li>
    <!--{/foreach}-->
    </ul>
<!--{/if}-->

    <div class="ecauth-passkey-form">
        <button type="button" id="ecauth-passkey-add" class="ecauth-passkey-wide data-role-none" data-role="none" hidden>パスキーを追加</button>

        <div id="ecauth-passkey-reauth" hidden>
            <h4>ご本人の確認</h4>
            <p>パスキーを追加する前に、ご本人であることを確認します。</p>
            <!--{if $passkeys}-->
            <button type="button" id="ecauth-passkey-reauth-button" class="ecauth-passkey-wide data-role-none" data-role="none">登録済みのパスキーで確認</button>
            <!--{/if}-->
            <form id="ecauth-passkey-password-form" data-ajax="false">
                <input type="text" value="<!--{$login_email|h}-->" autocomplete="username" readonly="readonly" class="data-role-none" data-role="none" style="display: none;" />
                <label for="ecauth-passkey-password">パスワード</label>
                <input type="password" id="ecauth-passkey-password" autocomplete="current-password" required="required" class="data-role-none" data-role="none" />
                <button type="submit" class="data-role-none" data-role="none">パスワードで確認</button>
            </form>
        </div>

        <div id="ecauth-passkey-create" hidden>
            <h4>パスキーの作成</h4>
            <p>ご本人の確認ができました。この端末の案内に沿って、パスキーを作成してください。</p>
            <button type="button" id="ecauth-passkey-create-button" class="ecauth-passkey-wide data-role-none" data-role="none">パスキーを作成</button>
        </div>

        <p id="ecauth-passkey-message" class="ecauth-passkey-error" role="alert" style="margin-top: 16px;" hidden></p>
    </div>

<!--{if $is_smartphone}-->
    </div>
</section>

<!--{include file='frontparts/search_area.tpl'}-->
<!--{else}-->
        </div>
    </div>
</div>
<!--{/if}-->

<script src="<!--{$ecauth_auth_js_url|h}-->"></script>
<script>
(function () {
    var API_URL = '<!--{$smarty.const.ROOT_URLPATH}-->ecauth/customer/';
    var CSRF_TOKEN = '<!--{$transactionid|h}-->';
    var NOT_YOURS = 'ログイン中の会員のパスキーではないため、確認できませんでした。';
    var MESSAGES = {
        not_supported: 'このブラウザではパスキーを追加できません。パスキーに対応したブラウザで開いてください。',
        cancelled: '操作を中止しました。もう一度お試しください。',
        too_many_requests: '操作の回数が多すぎます。しばらく待ってからお試しください。',
        payment_required: '現在、新しいパスキーのご利用を受け付けていません。パスワードでログインしてください。',
        invalid_password: 'パスワードが正しくありません。',
        reauthentication_failed: NOT_YOURS,
        unknown_credential: NOT_YOURS,
        b2b_credential: NOT_YOURS,
        already_registered: 'この端末のパスキーは、すでに登録されています。',
        registration_conflict: '登録の途中で会員情報が変わりました。もう一度「パスキーを作成」を押してください。',
        reauthentication_required: 'ご本人の確認の有効期限が切れました。もう一度確認してください。',
        error: 'パスキーを追加できませんでした。時間をおいてお試しください。'
    };

    var addButton = document.getElementById('ecauth-passkey-add');
    // スマートフォン用のテンプレートの jQuery Mobile が、スクリプトをもう一度実行することがある
    if (addButton.getAttribute('data-ready')) {
        return;
    }
    addButton.setAttribute('data-ready', '1');

    var reauthStep = document.getElementById('ecauth-passkey-reauth');
    var createStep = document.getElementById('ecauth-passkey-create');
    var passwordForm = document.getElementById('ecauth-passkey-password-form');
    var passwordInput = document.getElementById('ecauth-passkey-password');
    var reauthButton = document.getElementById('ecauth-passkey-reauth-button');
    var createButton = document.getElementById('ecauth-passkey-create-button');
    var message = document.getElementById('ecauth-passkey-message');

    Array.prototype.forEach.call(document.querySelectorAll('.ecauth-passkey-delete'), function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm('このパスキーを削除しますか？削除すると、このパスキーではログインできなくなります。')) {
                event.preventDefault();
            }
        });
    });

    if (location.protocol !== 'https:' || typeof window.PublicKeyCredential === 'undefined' || !window.EcAuth) {
        show(MESSAGES.not_supported);

        return;
    }
    addButton.hidden = false;
    addButton.addEventListener('click', function () {
        showStep(reauthStep);
        passwordInput.focus();
    });

    passwordForm.addEventListener('submit', function (event) {
        event.preventDefault();
        run(passwordForm.querySelector('button'), function () {
            return fetch(API_URL + 'verify-password.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN },
                body: JSON.stringify({ password: passwordInput.value })
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (body) {
                    if (body.success !== true) {
                        throw { status: response.status, code: body.error };
                    }
                    passwordInput.value = '';
                    showStep(createStep);
                });
            });
        });
    });

    if (reauthButton) {
        reauthButton.addEventListener('click', function () {
            run(reauthButton, function () {
                return EcAuth.webauthn.authenticate({
                    optionsUrl: API_URL + 'reauth-options.php',
                    verifyUrl: API_URL + 'reauth-verify.php',
                    csrfToken: CSRF_TOKEN
                }).then(function () {
                    showStep(createStep);
                });
            });
        });
    }

    // 本人確認の直後に自動で作成を始めない。ブラウザによっては、ボタンを押した操作の中で
    // 呼ばないと作成のダイアログが出ないため。
    createButton.addEventListener('click', function () {
        run(createButton, function () {
            return EcAuth.webauthn.register({
                optionsUrl: API_URL + 'register-options.php',
                verifyUrl: API_URL + 'register-verify.php',
                csrfToken: CSRF_TOKEN
            }).then(function () {
                // reload() だと、削除の直後に開いた画面でフォームの再送信になり得る
                window.location.href = '<!--{$smarty.const.ROOT_URLPATH}-->mypage/ecauth_passkey.php';
            });
        });
    });

    function run(button, action) {
        button.disabled = true;
        message.hidden = true;
        action().catch(function (error) {
            if (error.code === 'reauthentication_required') {
                showStep(reauthStep);
            }
            show(describe(error));
        }).then(function () {
            button.disabled = false;
        });
    }

    function describe(error) {
        if (error.name === 'NotAllowedError') {
            return MESSAGES.cancelled;
        }
        if (error.name === 'InvalidStateError') {
            return MESSAGES.already_registered;
        }
        if (error.status === 429) {
            return MESSAGES.too_many_requests;
        }
        if (error.status === 402) {
            return MESSAGES.payment_required;
        }
        if (error.code && Object.prototype.hasOwnProperty.call(MESSAGES, error.code)) {
            return MESSAGES[error.code];
        }
        console.error('Passkey operation failed:', error);

        return MESSAGES.error;
    }

    function showStep(step) {
        addButton.hidden = true;
        reauthStep.hidden = step !== reauthStep;
        createStep.hidden = step !== createStep;
        message.hidden = true;
    }

    function show(text) {
        message.textContent = text;
        message.hidden = false;
    }
})();
</script>
