<!--{*
 * EcAuthLogin2 マイページのパスキー（PC・スマートフォン共用）
 * Copyright (C) 2026 EcAuth
 *
 * 見出しとナビの囲み方だけが端末で違う。本体の mypage/refusal.tpl に合わせている。
 *}-->
<!--{* 見た目は同梱した ecauth-auth.css の部品で組む。色や寸法をここに書かない。 *}-->
<link rel="stylesheet" href="<!--{$ecauth_auth_css_url|h}-->" />

<!--{if $is_smartphone}-->
<section id="mypagecolumn">
    <h2 class="title"><!--{$tpl_title|h}--></h2>
    <!--{include file=$tpl_navi}-->
    <h3 class="title_mypage"><!--{$tpl_subtitle|h}--></h3>
    <div id="ecauth-passkey" class="ecauth-passkey ecauth-ui ecauth-ui-inset">
<!--{else}-->
<div id="mypagecolumn">
    <h2 class="title"><!--{$tpl_title|h}--></h2>
    <!--{include file=$tpl_navi}-->
    <div id="mycontents_area">
        <h3><!--{$tpl_subtitle|h}--></h3>
        <div id="ecauth-passkey" class="ecauth-passkey ecauth-ui">
<!--{/if}-->

<!--{if $passkey_notice == 'added'}-->
    <div id="ecauth-passkey-success" class="ecauth-ui-notice ecauth-ui-notice--success" role="status">パスキーを追加しました。</div>
<!--{elseif $passkey_notice == 'deleted'}-->
    <div id="ecauth-passkey-success" class="ecauth-ui-notice ecauth-ui-notice--success" role="status">パスキーを削除しました。</div>
<!--{elseif $passkey_notice == 'delete_failed'}-->
    <div class="ecauth-ui-notice ecauth-ui-notice--error" role="alert">パスキーを削除できませんでした。時間をおいてお試しください。</div>
<!--{/if}-->

    <div class="ecauth-ui-text">パスキーを登録すると、指紋・顔認証や端末の画面ロックでログインできます。パスワードの入力は要りません。</div>

<!--{if $passkeys === null}-->
    <div class="ecauth-ui-notice ecauth-ui-notice--error">パスキーの一覧を取得できませんでした。時間をおいて開き直してください。</div>
<!--{elseif !$passkeys}-->
    <div class="ecauth-ui-text">登録済みのパスキーはありません。</div>
<!--{else}-->
    <ul class="ecauth-passkey-list ecauth-ui-list" data-role="none">
    <!--{foreach from=$passkeys item=passkey}-->
        <li class="ecauth-ui-item">
            <div class="ecauth-ui-item-body">
                <div class="ecauth-ui-item-name"><!--{$passkey.device_name|default:'名前のないパスキー'|h}--></div>
                <div class="ecauth-ui-item-meta">登録: <!--{$passkey.created_at|h}--></div>
                <div class="ecauth-ui-item-meta"><!--{if $passkey.last_used_at}-->最後に使った日時: <!--{$passkey.last_used_at|h}--><!--{else}-->まだ使っていません<!--{/if}--></div>
            </div>
            <form method="post" class="ecauth-passkey-delete" action="<!--{$smarty.const.ROOT_URLPATH}-->mypage/ecauth_passkey.php" data-ajax="false">
                <input type="hidden" name="<!--{$smarty.const.TRANSACTION_ID_NAME}-->" value="<!--{$transactionid|h}-->" />
                <input type="hidden" name="mode" value="delete" />
                <input type="hidden" name="credential_id" value="<!--{$passkey.credential_id|h}-->" />
                <button type="submit" class="ecauth-ui-button data-role-none" data-role="none">削除</button>
            </form>
            <div class="ecauth-ui-confirm" role="group" aria-label="削除" hidden>
                <div>このパスキーを削除しますか？削除すると、このパスキーではログインできなくなります。</div>
                <div class="ecauth-ui-actions">
                    <button type="button" class="ecauth-ui-button data-role-none" data-role="none" data-ecauth-confirm>削除する</button>
                    <button type="button" class="ecauth-ui-button data-role-none" data-role="none" data-ecauth-cancel>やめる</button>
                </div>
            </div>
        </li>
    <!--{/foreach}-->
    </ul>
<!--{/if}-->

    <div class="ecauth-ui-narrow">
    <button type="button" id="ecauth-passkey-add" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none" hidden>パスキーを追加</button>

    <ol id="ecauth-passkey-steps" class="ecauth-ui-steps" data-role="none" hidden>
        <li class="ecauth-ui-step">ご本人の確認</li>
        <li class="ecauth-ui-step">パスキーの作成</li>
    </ol>

    <div id="ecauth-passkey-reauth" hidden>
        <div class="ecauth-ui-text">パスキーを追加する前に、ご本人であることを確認します。</div>
        <!--{if $passkeys}-->
        <button type="button" id="ecauth-passkey-reauth-button" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none">登録済みのパスキーで確認</button>
        <div class="ecauth-ui-divider">または</div>
        <!--{/if}-->
        <form id="ecauth-passkey-password-form" data-ajax="false">
            <input type="hidden" value="<!--{$login_email|h}-->" autocomplete="username" />
            <label class="ecauth-ui-label" for="ecauth-passkey-password">パスワード</label>
            <input type="password" id="ecauth-passkey-password" autocomplete="current-password" required="required" class="ecauth-ui-input data-role-none" data-role="none" />
            <button type="submit" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none">パスワードで確認</button>
        </form>
    </div>

    <div id="ecauth-passkey-create" hidden>
        <div class="ecauth-ui-text">ご本人の確認ができました。この端末の案内に沿って、パスキーを作成してください。</div>
        <button type="button" id="ecauth-passkey-create-button" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none">パスキーを作成</button>
    </div>

    <div id="ecauth-passkey-message" role="alert" hidden></div>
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
    var NOT_SUPPORTED = 'このブラウザではパスキーを追加できません。パスキーに対応したブラウザで開いてください。';
    var PROCESSING = '処理しています';
    var MESSAGES = {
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

    var root = document.getElementById('ecauth-passkey');
    var steps = document.getElementById('ecauth-passkey-steps');
    var reauthStep = document.getElementById('ecauth-passkey-reauth');
    var createStep = document.getElementById('ecauth-passkey-create');
    var passwordForm = document.getElementById('ecauth-passkey-password-form');
    var passwordInput = document.getElementById('ecauth-passkey-password');
    var reauthButton = document.getElementById('ecauth-passkey-reauth-button');
    var createButton = document.getElementById('ecauth-passkey-create-button');
    var message = document.getElementById('ecauth-passkey-message');

    // 同梱した auth-js を読み込めなかったときは、一覧だけを見せる
    if (!window.EcAuth) {
        message.className = 'ecauth-ui-notice ecauth-ui-notice--error';
        message.textContent = MESSAGES.error;
        message.hidden = false;

        return;
    }
    var ui = EcAuth.ui;
    ui.applyTone(root);

    // 削除は、その行の中で確かめてから送る
    Array.prototype.forEach.call(document.querySelectorAll('.ecauth-passkey-delete'), function (form) {
        var confirmed = false;
        form.addEventListener('submit', function (event) {
            if (confirmed) {
                return;
            }
            event.preventDefault();
            ui.confirm(form.parentNode.querySelector('.ecauth-ui-confirm')).then(function (answer) {
                if (answer) {
                    confirmed = true;
                    form.submit();
                }
            });
        });
    });

    if (!ui.isSupported()) {
        // 利用者の操作の失敗ではないので、エラーの色にしない
        ui.showNotice(message, 'info', NOT_SUPPORTED);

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
        ui.setBusy(button, true, PROCESSING);
        ui.hideNotice(message);
        action().catch(function (error) {
            if (error.code === 'reauthentication_required') {
                showStep(reauthStep);
            }
            ui.showNotice(message, 'error', ui.describeError(error, MESSAGES));
        }).then(function () {
            ui.setBusy(button, false);
        });
    }

    function showStep(step) {
        addButton.hidden = true;
        steps.hidden = false;
        reauthStep.hidden = step !== reauthStep;
        createStep.hidden = step !== createStep;
        [reauthStep, createStep].forEach(function (element, index) {
            if (element === step) {
                steps.children[index].setAttribute('aria-current', 'step');
            } else {
                steps.children[index].removeAttribute('aria-current');
            }
        });
        ui.hideNotice(message);
    }
})();
</script>
