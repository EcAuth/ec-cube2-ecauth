<div id="ecauth-entry-passkey" hidden>
    <label><input type="checkbox" id="ecauth-entry-passkey-signup" name="ecauth_passkey_signup" value="1" class="data-role-none" data-role="none" /> パスワードを決めずに、パスキーで登録する</label>
    <p style="margin: 8px 0 0; font-size: 12px; line-height: 1.6;">指紋・顔認証や端末の画面ロックでログインします。お送りする確認メールのリンクを開いた後に、パスキーを作成します。</p>
</div>
<script>
(function () {
    var SETTINGS = %%ECAUTH_FRONT_SETTINGS%%;
    var container = document.getElementById('ecauth-entry-passkey');
    var checkbox = document.getElementById('ecauth-entry-passkey-signup');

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

    checkbox.checked = SETTINGS.checked;
    checkbox.addEventListener('change', toggle);
    // ブラウザの「戻る」で開き直すと、チェックの状態だけが後から戻る
    window.addEventListener('pageshow', toggle);
    toggle();

    function toggle() {
        rows.forEach(function (row) {
            row.style.display = checkbox.checked ? 'none' : '';
        });
        for (var i = 0; i < inputs.length; i++) {
            inputs[i].disabled = checkbox.checked;
        }
    }
})();
</script>
