<div id="ecauth-customer-login" class="ecauth-ui ecauth-ui-narrow ecauth-ui-narrow--center" hidden>
    <div class="ecauth-ui-divider">または</div>
    <button type="button" id="ecauth-customer-login-button" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none">パスキーでログイン</button>
    <div id="ecauth-customer-login-hint" class="ecauth-ui-hint">パスキーは、ログイン後にマイページの「パスキー」から登録できます。</div>
</div>
<div id="ecauth-customer-login-status" class="ecauth-ui ecauth-ui-narrow ecauth-ui-narrow--center">
    <div id="ecauth-customer-login-message" class="ecauth-ui-notice ecauth-ui-notice--error" role="alert" hidden></div>
</div>
<script>
(function () {
    // 見た目は同梱した ecauth-auth.css の部品で組む。色や寸法をここに書かない。
    var SETTINGS = %%ECAUTH_FRONT_SETTINGS%%;
    var MESSAGES = {
        error: 'パスキーでログインできませんでした。もう一度お試しいただくか、パスワードでログインしてください。',
        cancelled: 'パスキーでのログインを中止しました。パスキーをまだ登録していない場合は、パスワードでログインしてください。',
        unknown_credential: 'このパスキーは登録されていません。パスワードでログインしてから、マイページで登録し直してください。',
        b2b_credential: '選択したパスキーは、お客様のログインには使えません。会員のメールアドレスが表示されているパスキーを選んでください。',
        too_many_requests: '操作の回数が多すぎます。しばらく待ってからお試しください。',
        payment_required: '現在、新しいパスキーのご利用を受け付けていません。パスワードでログインしてください。'
    };
    var PROCESSING = '認証しています';
    var container = document.getElementById('ecauth-customer-login');
    var status = document.getElementById('ecauth-customer-login-status');
    var button = document.getElementById('ecauth-customer-login-button');
    var message = document.getElementById('ecauth-customer-login-message');

    // スマートフォン用のテンプレートの jQuery Mobile が、スクリプトをもう一度実行することがある
    if (container.getAttribute('data-ready')) {
        return;
    }
    container.setAttribute('data-ready', '1');

    var link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = SETTINGS.authCssUrl;
    document.head.appendChild(link);

    // auth-js を読み込めなくても、ログインに失敗したことは伝える
    if (SETTINGS.hasError) {
        message.textContent = MESSAGES.error;
        message.hidden = false;
    }

    var script = document.createElement('script');
    script.src = SETTINGS.authJsUrl;
    script.onload = start;
    document.head.appendChild(script);

    function start() {
        var ui = EcAuth.ui;

        // 店舗がテンプレートに置いた目印があればそこへ、無ければログインボタンの下へ移す。
        // ヘッダーやブロックにも login_email を持つフォームがあるので、本文のフォームを先に探す
        var input = document.querySelector('input[name="login_email"]');
        var form = document.getElementById('login_mypage') || document.getElementById('member_form') || (input && input.form);
        var submit = form && form.querySelector('input[type="image"], input[type="submit"], button[type="submit"]');
        var area = submit ? submit.parentNode : null;
        for (var node = area; node && node !== form; node = node.parentNode) {
            if (/(^|\s)btn_area(\s|$)/.test(node.className)) {
                area = node;
                break;
            }
        }
        ui.place(container, { slot: 'login', anchors: [{ target: area, position: 'append' }] });
        ui.place(status, { anchors: [{ target: container }] });
        ui.applyTone(status);

        if (!ui.isSupported()) {
            return;
        }
        ui.applyTone(container);
        container.hidden = false;

        // パスワードでログインした後に、パスキーの設定を勧めてよいブラウザだと知らせる。
        // スマートフォン用のテンプレートは決まった項目だけを送るので、フォームではなく Cookie に書く。
        // 勧めるかどうかは、ログインの後の移動先を見てサーバーが決める。
        document.cookie = 'ecauth_passkey_supported=1; path=' + SETTINGS.cookiePath + '; max-age=1800; SameSite=Lax; Secure';

        // ブラウザの「戻る」で開き直したときに、押せないまま残さない
        window.addEventListener('pageshow', function () {
            ui.setBusy(button, false);
        });

        button.addEventListener('click', function () {
            ui.setBusy(button, true, PROCESSING);
            ui.hideNotice(message);

            EcAuth.webauthn.authenticate({
                optionsUrl: SETTINGS.optionsUrl,
                verifyUrl: SETTINGS.verifyUrl,
                csrfToken: SETTINGS.csrfToken
            }).then(function (result) {
                window.location.href = result.redirect_url;
            }).catch(function (error) {
                ui.setBusy(button, false);
                if (error.code === 'unknown_credential') {
                    // EcAuth に無いパスキーだけを、端末の候補から外してもらう
                    EcAuth.webauthn.signalUnknownCredential({ rpId: error.rpId, credentialId: error.credentialId });
                }
                ui.showNotice(message, 'error', ui.describeError(error, MESSAGES));
            });
        });
    }
})();
</script>
