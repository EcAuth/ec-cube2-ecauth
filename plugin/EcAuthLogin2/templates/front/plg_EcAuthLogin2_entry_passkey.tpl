<div id="ecauth-entry-passkey" class="ecauth-ui" hidden>
    <label class="ecauth-ui-choice">
        <input type="checkbox" id="ecauth-entry-passkey-signup" name="ecauth_passkey_signup" value="1" class="data-role-none" data-role="none" />
        <span>パスワードを決めずに、パスキーで登録する</span>
    </label>
    <div class="ecauth-ui-hint">指紋・顔認証や端末の画面ロックでログインします。お送りする確認メールのリンクを開いた後に、パスキーを作成します。</div>
    <div id="ecauth-entry-passkey-note" class="ecauth-ui-notice" role="status" hidden>パスワードは設定しません。ログインにはパスキーを使います。</div>
</div>
<script>
(function () {
    // 見た目は同梱した ecauth-auth.css の部品で組む。色や寸法をここに書かない。
    var SETTINGS = %%ECAUTH_FRONT_SETTINGS%%;
    var container = document.getElementById('ecauth-entry-passkey');
    var checkbox = document.getElementById('ecauth-entry-passkey-signup');
    var note = document.getElementById('ecauth-entry-passkey-note');

    // スマートフォン用のテンプレートの jQuery Mobile が、スクリプトをもう一度実行することがある
    if (container.getAttribute('data-ready')) {
        return;
    }
    container.setAttribute('data-ready', '1');

    if (location.protocol !== 'https:' || typeof window.PublicKeyCredential === 'undefined') {
        return;
    }

    // 確認の欄も同じ行にあるが、行を分けた店舗でも両方を隠す
    var form = document.getElementById('form1') || document;
    var inputs = form.querySelectorAll('input[type="password"][name="password"], input[type="password"][name="password02"]');
    var rows = [];
    for (var i = 0; i < inputs.length; i++) {
        var row = inputs[i].closest('tr, dd');
        if (!row) {
            return;
        }
        if (rows.indexOf(row) === -1) {
            rows.push(row);
            var heading = row.previousElementSibling;
            if (row.tagName === 'DD' && heading && heading.tagName === 'DT') {
                rows.push(heading);
            }
        }
    }
    if (!rows.length) {
        return;
    }

    var link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = SETTINGS.authCssUrl;
    document.head.appendChild(link);

    // 選んでからパスワードを入力するかが決まるので、パスワード欄の前に置く
    var isTable = rows[0].tagName === 'TR';
    var title = document.createElement(isTable ? 'th' : 'dt');
    var body = document.createElement(isTable ? 'td' : 'dd');
    title.textContent = 'パスキー';
    body.appendChild(container);
    var before = !isTable && rows[1] && rows[1].tagName === 'DT' ? rows[1] : rows[0];
    if (isTable) {
        var tr = document.createElement('tr');
        tr.appendChild(title);
        tr.appendChild(body);
        before.parentNode.insertBefore(tr, before);
    } else {
        before.parentNode.insertBefore(title, before);
        before.parentNode.insertBefore(body, before);
    }
    container.hidden = false;

    // 文字色が背景に対して読めない店舗では、読める色に替える。読み込めなくても欄は使える
    var script = document.createElement('script');
    script.src = SETTINGS.authJsUrl;
    script.onload = function () {
        EcAuth.ui.applyTone(container);
    };
    document.head.appendChild(script);

    checkbox.checked = SETTINGS.checked;
    checkbox.addEventListener('change', toggle);
    // ブラウザの「戻る」で開き直すと、チェックの状態だけが後から戻る
    window.addEventListener('pageshow', toggle);
    toggle();

    function toggle() {
        rows.forEach(function (row) {
            row.hidden = checkbox.checked;
            // 店舗のテーマの display 指定に負けないように隠す。この行は .ecauth-ui の外にある
            if (checkbox.checked) {
                row.style.setProperty('display', 'none', 'important');
            } else {
                row.style.removeProperty('display');
            }
        });
        for (var i = 0; i < inputs.length; i++) {
            inputs[i].disabled = checkbox.checked;
        }
        // パスワード欄が消えた理由を、消えた場所の近くで伝える
        note.hidden = !checkbox.checked;
    }
})();
</script>
