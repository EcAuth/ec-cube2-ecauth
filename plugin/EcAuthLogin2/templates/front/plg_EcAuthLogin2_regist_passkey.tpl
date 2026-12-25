<style>
    #ecauth-regist-passkey { max-width: 480px; margin: 24px auto; padding: 0 10px; font-size: 14px; line-height: 1.6; text-align: center; }
    #ecauth-regist-passkey [hidden] { display: none !important; }
    #ecauth-regist-passkey h3 { margin: 0 0 8px; padding: 0; border: 0; background: none; color: inherit; font-size: 18px; font-weight: bold; }
    #ecauth-regist-passkey p { margin: 0 0 16px; }
    #ecauth-regist-passkey .ecauth-regist-passkey-action {
        display: block; box-sizing: border-box; width: 100%; margin: 0 0 16px; padding: 12px 16px; border: 1px solid #888; border-radius: 4px;
        background: #fff; color: #333; font-size: 16px; font-weight: bold; line-height: 1.4; text-decoration: none; cursor: pointer;
    }
    #ecauth-regist-passkey .ecauth-regist-passkey-action:hover { background: #f5f5f5; }
    #ecauth-regist-passkey .ecauth-regist-passkey-action:disabled { opacity: .6; cursor: default; }
    #ecauth-regist-passkey-message { color: #c0392b; }
    #ecauth-regist-passkey-forgot { font-size: 12px; }
</style>
<div id="ecauth-regist-passkey">
    <div id="ecauth-regist-passkey-create">
        <h3>パスキーの作成</h3>
        <p>パスキーを作成すると、指紋・顔認証や端末の画面ロックでログインできます。パスワードを決めずに登録した方は、ここで作成してください。</p>
        <button type="button" id="ecauth-regist-passkey-button" class="ecauth-regist-passkey-action data-role-none" data-role="none" hidden>パスキーを作成</button>
        <p id="ecauth-regist-passkey-message" role="alert" hidden></p>
        <p id="ecauth-regist-passkey-forgot">パスワードを決めずに登録し、パスキーを作成できなかった方は、パスワードの再発行をするとログインできます。<br /><a rel="external">パスワードを再発行する</a></p>
    </div>
    <div id="ecauth-regist-passkey-done" hidden>
        <p role="status" style="font-weight: bold;">パスキーを作成しました。</p>
        <a class="ecauth-regist-passkey-action" rel="external">マイページへ進む</a>
    </div>
</div>
<script>
(function () {
    var SETTINGS = %%ECAUTH_FRONT_SETTINGS%%;
    var MESSAGES = {
        not_supported: 'このブラウザではパスキーを作成できません。',
        cancelled: '操作を中止しました。もう一度お試しください。',
        too_many_requests: '操作の回数が多すぎます。しばらく待ってからお試しください。',
        payment_required: '現在、新しいパスキーのご利用を受け付けていません。会員登録は完了しています。',
        already_registered: 'この端末のパスキーは、すでに登録されています。',
        registration_conflict: '登録の途中で会員情報が変わりました。もう一度「パスキーを作成」を押してください。',
        grant_expired: 'パスキーを作成できる時間が過ぎました。ログインした後に、マイページの「パスキー」から追加できます。',
        error: 'パスキーを作成できませんでした。会員登録は完了しています。'
    };
    var container = document.getElementById('ecauth-regist-passkey');
    var button = document.getElementById('ecauth-regist-passkey-button');
    var message = document.getElementById('ecauth-regist-passkey-message');

    // スマートフォン用のテンプレートの jQuery Mobile が、スクリプトをもう一度実行することがある
    if (container.getAttribute('data-ready')) {
        return;
    }
    container.setAttribute('data-ready', '1');

    container.querySelector('#ecauth-regist-passkey-forgot a').href = SETTINGS.forgotUrl;
    container.querySelector('#ecauth-regist-passkey-done a').href = SETTINGS.mypageUrl;

    // 完了の文のすぐ下に置く。PC は #complete_area、スマートフォンは .thankstext
    var heading = document.querySelector('#complete_area .message, #undercolumn .thankstext');
    if (heading) {
        heading.parentNode.insertBefore(container, heading.nextSibling);
    }

    if (location.protocol !== 'https:' || typeof window.PublicKeyCredential === 'undefined') {
        show(MESSAGES.not_supported);

        return;
    }

    var script = document.createElement('script');
    script.src = SETTINGS.authJsUrl;
    script.onload = function () {
        button.hidden = false;
    };
    script.onerror = function () {
        show(MESSAGES.error);
    };
    document.head.appendChild(script);

    button.addEventListener('click', function () {
        button.disabled = true;
        message.hidden = true;

        EcAuth.webauthn.register({
            optionsUrl: SETTINGS.optionsUrl,
            verifyUrl: SETTINGS.verifyUrl,
            csrfToken: SETTINGS.csrfToken
        }).then(function () {
            document.getElementById('ecauth-regist-passkey-create').hidden = true;
            document.getElementById('ecauth-regist-passkey-done').hidden = false;
        }).catch(function (error) {
            button.disabled = false;
            show(describe(error));
        });
    });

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
        console.error('Passkey registration failed:', error);

        return MESSAGES.error;
    }

    function show(text) {
        message.textContent = text;
        message.hidden = false;
    }
})();
</script>
