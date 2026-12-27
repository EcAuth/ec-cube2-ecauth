<div id="ecauth-regist-passkey" class="ecauth-ui ecauth-ui-panel">
    <div id="ecauth-regist-passkey-create">
        <div class="ecauth-ui-title" role="heading" aria-level="3">パスキーの作成</div>
        <div class="ecauth-ui-text">パスキーを作成すると、指紋・顔認証や端末の画面ロックでログインできます。パスワードを決めずに登録した方は、ここで作成してください。</div>
        <button type="button" id="ecauth-regist-passkey-button" class="ecauth-ui-button ecauth-ui-button--block data-role-none" data-role="none" hidden>パスキーを作成</button>
        <div id="ecauth-regist-passkey-message" role="alert" hidden></div>
        <div id="ecauth-regist-passkey-forgot" class="ecauth-ui-hint">パスワードを決めずに登録し、パスキーを作成できなかった方は、パスワードの再発行をするとログインできます。<br /><a class="ecauth-ui-link" rel="external" data-role="none">パスワードを再発行する</a></div>
    </div>
    <div id="ecauth-regist-passkey-done" hidden>
        <div class="ecauth-ui-notice ecauth-ui-notice--success" role="status">パスキーを作成しました。</div>
        <a class="ecauth-ui-button ecauth-ui-button--block" rel="external" data-role="none">マイページへ進む</a>
    </div>
</div>
<script>
(function () {
    // 見た目は同梱した ecauth-auth.css の部品で組む。色や寸法をここに書かない。
    var SETTINGS = %%ECAUTH_FRONT_SETTINGS%%;
    var MESSAGES = {
        cancelled: '操作を中止しました。もう一度お試しください。',
        too_many_requests: '操作の回数が多すぎます。しばらく待ってからお試しください。',
        payment_required: '現在、新しいパスキーのご利用を受け付けていません。会員登録は完了しています。',
        already_registered: 'この端末のパスキーは、すでに登録されています。',
        registration_conflict: '登録の途中で会員情報が変わりました。もう一度「パスキーを作成」を押してください。',
        grant_expired: 'パスキーを作成できる時間が過ぎました。ログインした後に、マイページの「パスキー」から追加できます。',
        error: 'パスキーを作成できませんでした。会員登録は完了しています。'
    };
    var NOT_SUPPORTED = 'このブラウザではパスキーを作成できません。';
    var PROCESSING = '処理しています';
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

    var link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = SETTINGS.authCssUrl;
    document.head.appendChild(link);

    // 店舗が置いた目印が無ければ、完了の文のすぐ下に置く。PC は #complete_area、スマートフォンは .thankstext
    var slot = document.querySelector('[data-ecauth-slot="entry-complete"]');
    var heading = document.querySelector('#complete_area .message, #undercolumn .thankstext');
    if (slot) {
        slot.appendChild(container);
    } else if (heading) {
        heading.parentNode.insertBefore(container, heading.nextSibling);
    }

    var script = document.createElement('script');
    script.src = SETTINGS.authJsUrl;
    script.onload = start;
    script.onerror = function () {
        message.className = 'ecauth-ui-notice ecauth-ui-notice--error';
        message.textContent = MESSAGES.error;
        message.hidden = false;
    };
    document.head.appendChild(script);

    function start() {
        var ui = EcAuth.ui;
        ui.applyTone(container);

        if (!ui.isSupported()) {
            // 利用者の操作の失敗ではないので、エラーの色にしない
            ui.showNotice(message, 'info', NOT_SUPPORTED);

            return;
        }
        button.hidden = false;
        button.addEventListener('click', function () {
            ui.setBusy(button, true, PROCESSING);
            ui.hideNotice(message);

            EcAuth.webauthn.register({
                optionsUrl: SETTINGS.optionsUrl,
                verifyUrl: SETTINGS.verifyUrl,
                csrfToken: SETTINGS.csrfToken
            }).then(function () {
                document.getElementById('ecauth-regist-passkey-create').hidden = true;
                document.getElementById('ecauth-regist-passkey-done').hidden = false;
            }).catch(function (error) {
                ui.setBusy(button, false);
                ui.showNotice(message, 'error', ui.describeError(error, MESSAGES));
            });
        });
    }
})();
</script>
