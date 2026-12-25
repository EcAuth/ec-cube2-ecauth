<style>
    #ecauth-customer-login { margin: 16px 0 0; text-align: center; }
    #ecauth-customer-login[hidden], #ecauth-customer-login [hidden], #ecauth-customer-login-message[hidden] { display: none !important; }
    #ecauth-customer-login-button {
        box-sizing: border-box; width: 100%; max-width: 360px; padding: 12px 16px; border: 1px solid #888; border-radius: 4px;
        background: #fff; color: #333; font-size: 16px; font-weight: bold; line-height: 1.4; cursor: pointer;
    }
    #ecauth-customer-login-button:hover { background: #f5f5f5; }
    #ecauth-customer-login-button:disabled { opacity: .6; cursor: default; }
    #ecauth-customer-login p, #ecauth-customer-login-message { margin: 8px 0 0; font-size: 12px; line-height: 1.6; }
    #ecauth-customer-login-message { color: #c0392b; font-size: 14px; }
</style>
<div id="ecauth-customer-login" hidden>
    <button type="button" id="ecauth-customer-login-button" class="data-role-none" data-role="none">パスキーでログイン</button>
    <p>パスキーは、ログイン後にマイページの「パスキー」から登録できます。</p>
</div>
<p id="ecauth-customer-login-message" role="alert" hidden></p>
<script>
(function () {
    var SETTINGS = %%ECAUTH_FRONT_SETTINGS%%;
    var MESSAGES = {
        processing: '認証しています',
        error: 'パスキーでログインできませんでした。もう一度お試しいただくか、パスワードでログインしてください。',
        cancelled: 'パスキーでのログインを中止しました。パスキーをまだ登録していない場合は、パスワードでログインしてください。',
        unknown_credential: 'このパスキーは登録されていません。パスワードでログインしてから、マイページで登録し直してください。',
        b2b_credential: '選択したパスキーは、お客様のログインには使えません。会員のメールアドレスが表示されているパスキーを選んでください。',
        too_many_requests: '操作の回数が多すぎます。しばらく待ってからお試しください。',
        payment_required: '現在、新しいパスキーのご利用を受け付けていません。パスワードでログインしてください。'
    };
    var container = document.getElementById('ecauth-customer-login');
    var button = document.getElementById('ecauth-customer-login-button');
    var message = document.getElementById('ecauth-customer-login-message');

    // スマートフォン用のテンプレートの jQuery Mobile が、スクリプトをもう一度実行することがある
    if (container.getAttribute('data-ready')) {
        return;
    }
    container.setAttribute('data-ready', '1');

    // ヘッダーやブロックにも login_email を持つフォームがあるので、本文のフォームを先に探す
    var input = document.querySelector('input[name="login_email"]');
    var form = document.getElementById('login_mypage') || document.getElementById('member_form') || (input && input.form);
    var submit = form && form.querySelector('input[type="image"], input[type="submit"], button[type="submit"]');
    if (submit) {
        var area = submit.parentNode;
        for (var node = area; node && node !== form; node = node.parentNode) {
            if (/(^|\s)btn_area(\s|$)/.test(node.className)) {
                area = node;
                break;
            }
        }
        area.appendChild(container);
        area.appendChild(message);
    }

    if (SETTINGS.hasError) {
        show(MESSAGES.error);
    }
    if (location.protocol !== 'https:' || typeof window.PublicKeyCredential === 'undefined') {
        return;
    }

    var script = document.createElement('script');
    script.src = SETTINGS.authJsUrl;
    script.onload = function () {
        container.hidden = false;
    };
    document.head.appendChild(script);

    var label = button.textContent;

    // ブラウザの「戻る」で開き直したときに、押せないまま残さない
    window.addEventListener('pageshow', reset);

    button.addEventListener('click', function () {
        button.disabled = true;
        button.textContent = MESSAGES.processing;
        message.hidden = true;

        EcAuth.webauthn.authenticate({
            optionsUrl: SETTINGS.optionsUrl,
            verifyUrl: SETTINGS.verifyUrl,
            csrfToken: SETTINGS.csrfToken
        }).then(function (result) {
            window.location.href = result.redirect_url;
        }).catch(function (error) {
            reset();
            if (error.name === 'NotAllowedError') {
                show(MESSAGES.cancelled);
            } else if (error.code === 'unknown_credential') {
                // EcAuth に無いパスキーだけを、端末の候補から外してもらう
                EcAuth.webauthn.signalUnknownCredential({ rpId: error.rpId, credentialId: error.credentialId });
                show(MESSAGES.unknown_credential);
            } else if (error.code === 'b2b_credential') {
                show(MESSAGES.b2b_credential);
            } else if (error.status === 429) {
                show(MESSAGES.too_many_requests);
            } else if (error.status === 402) {
                show(MESSAGES.payment_required);
            } else {
                console.error('Passkey login failed:', error);
                show(MESSAGES.error);
            }
        });
    });

    function reset() {
        button.disabled = false;
        button.textContent = label;
    }

    function show(text) {
        message.textContent = text;
        message.hidden = false;
    }
})();
</script>
