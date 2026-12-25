<?php

/**
 * 会員の退会・削除とメールアドレスの変更を、EcAuth に伝える。
 *
 * 会員情報の更新を 1 か所で捕まえるフックは本体に無く、完了後にリダイレクトして終わる画面では
 * action_after も呼ばれない。そこで、変更し得る画面の処理の前に会員の値を控え、リクエストの
 * 終わりに読み直して比べる。変わっていれば plg_ecauth_customer_sync に記録し、応答を返した後に送る。
 *
 * 会員の更新と同じトランザクションでは記録できない（本体にフックが無い）。更新が確定してから記録するまでに
 * PHP が強制終了したり DB につながらなくなったりすると、記録は残らない。退会は recordMissedWithdrawals() が
 * 後で拾うが、メールアドレスの変更は拾えず、会員が次に変えるまで EcAuth には古いものが残る。
 *
 * EcAuth の API は何度呼んでも結果が同じなので、送った後に行を消せなくても、送り直せば済む。
 * 規則は EC-CUBE 4 系プラグインの CustomerSyncSender / CustomerSyncPolicy に揃える。
 */
class SC_Helper_EcAuthLogin2_CustomerSync
{
    /** 退会・削除 */
    public const ACTION_DELETE = 'delete';
    /** メールアドレスの変更 */
    public const ACTION_EMAIL = 'email';

    private const TABLE = 'plg_ecauth_customer_sync';

    /** 1 回のリクエストで送る件数。残りは次のアクセスで送る */
    private const LIMIT = 5;

    /** 送り直すものがあるかを調べる間隔 */
    private const CHECK_INTERVAL_SECONDS = 60;

    private const FIRST_RETRY_SECONDS = 60;
    private const MAX_RETRY_SECONDS = 86400;

    /** 次の 1 件を始めてよい時間。始めた 1 件は途中で止めない */
    private const TIME_BUDGET_SECONDS = 5;
    private const LOCK_WAIT_SECONDS = 2;

    /**
     * 通信を打ち切る時間。PHP の動かし方によっては、送り終わるまでブラウザの接続が閉じないので、
     * 他の API より短くする。
     */
    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const REQUEST_TIMEOUT_SECONDS = 5;

    /** @var SC_Helper_EcAuthLogin2 */
    private $objHelper;

    /** @var SC_Query */
    private $objQuery;

    /** @var array<int, array> 処理の前の会員の行（会員 ID => 行） */
    private $watched = array();

    /**
     * @param SC_Helper_EcAuthLogin2|null $objHelper テスト用の注入口
     * @param SC_Query|null $objQuery テスト用の注入口
     */
    public function __construct($objHelper = null, $objQuery = null)
    {
        $this->objHelper = $objHelper === null ? new SC_Helper_EcAuthLogin2() : $objHelper;
        $this->objHelper->setTimeouts(self::CONNECT_TIMEOUT_SECONDS, self::REQUEST_TIMEOUT_SECONDS);
        // getSingletonInstance() は複製を返すので、ここで変えても他の処理には影響しない。
        $this->objQuery = $objQuery === null ? SC_Query_Ex::getSingletonInstance() : $objQuery;
        // 会員の画面の処理や、応答を返した後の処理を、ここでの DB のエラーで止めない。
        $this->objQuery->force_run = true;
    }

    /**
     * ページの処理の前に呼ぶ。必要なときだけ、リクエストの終わりの処理を登録する。
     *
     * @param LC_Page $objPage
     * @return void
     */
    public static function start($objPage)
    {
        $customerId = self::resolveTarget($objPage);
        if ($customerId === null && !self::isTimeToCheck()) {
            return;
        }

        $objSync = new self();
        if ($customerId !== null) {
            $objSync->watch($customerId);
        }
        // 本体はセッションを閉じる処理を先に登録しているので、送っている間も、同じ会員の次の画面を待たせない。
        register_shutdown_function(array($objSync, 'finish'));
    }

    /**
     * 会員を退会・削除したり、メールアドレスを変えたりする要求なら、その会員 ID を返す。
     *
     * トークンや入力の検証より前に呼ばれるが、値を控えるだけなので、処理が拒否されても影響は無い。
     *
     * @param LC_Page $objPage
     * @return int|null
     */
    public static function resolveTarget($objPage)
    {
        // getMode() は mode が配列だと PHP 8 で例外になる。自分でも呼ぶ画面でだけ呼ぶ
        $customerId = null;
        if ($objPage instanceof LC_Page_Mypage_Refusal || $objPage instanceof LC_Page_Mypage_Change) {
            if ($objPage->getMode() === 'complete' && isset($_SESSION['customer']['customer_id'])) {
                $customerId = $_SESSION['customer']['customer_id'];
            }
        } elseif ($objPage instanceof LC_Page_Admin_Customer_Edit) {
            if ($objPage->getMode() === 'complete' && isset($_POST['customer_id'])) {
                $customerId = $_POST['customer_id'];
            }
        } elseif ($objPage instanceof LC_Page_Admin_Customer) {
            if ($objPage->getMode() === 'delete' && isset($_POST['edit_customer_id'])) {
                $customerId = $_POST['edit_customer_id'];
            }
        }

        return is_scalar($customerId) && preg_match('/\A[1-9]\d{0,9}\z/', (string) $customerId)
            ? (int) $customerId
            : null;
    }

    /**
     * @param int $customerId
     * @return void
     */
    public function watch($customerId)
    {
        $customer = $this->findCustomer($customerId);
        if (is_array($customer)) {
            $this->watched[$customerId] = $customer;
        }
    }

    /**
     * リクエストの終わりに呼ぶ。ここでの失敗は外に出さない。記録は残っていて、次の機会に送る。
     *
     * @return void
     */
    public function finish()
    {
        try {
            // 本体の処理が途中で終わり、変更が確定していない。この後に取り消される。
            if ($this->objQuery->inTransaction()) {
                return;
            }
            // 記録する間に設定が変わっても、読み取った会員を別の Client のものとして記録しない。
            if (!$this->objHelper->fixConfig($this->objQuery)) {
                $this->log('Could not read the plugin configuration');

                return;
            }
            // 記録は応答を返す前に済ませる
            $this->recordChanges();
            $this->recordMissedWithdrawals();
            if ($this->hasDue()) {
                $this->finishResponse();
                $this->send();
            }
        } catch (Throwable $e) {
            $this->log('Failed to process customer changes: ' . $e->getMessage());
        }
    }

    /**
     * 控えた値と比べ、変わっていれば記録する。
     *
     * @return void
     */
    public function recordChanges()
    {
        foreach ($this->watched as $customerId => $before) {
            $after = $this->findCustomer($customerId);
            if ($after === null) {
                // 読めなかった。退会は recordMissedWithdrawals() が拾う。
                continue;
            }
            $action = self::detectAction($before, $after);
            if ($action !== null) {
                $this->record($customerId, $action);
            }
        }
        $this->watched = array();
    }

    /**
     * @param array $before dtb_customer の行
     * @param array $after dtb_customer の行。削除されていれば空
     * @return string|null
     */
    public static function detectAction(array $before, array $after)
    {
        if (!self::isActive($after)) {
            return self::isActive($before) ? self::ACTION_DELETE : null;
        }

        // パスキーを使っていない会員のメールアドレスは EcAuth に送らない。
        return (string) $before['email'] !== (string) $after['email'] && (string) $after['ecauth_subject'] !== ''
            ? self::ACTION_EMAIL
            : null;
    }

    /**
     * 記録できなかった退会を補う。プラグインを無効にしている間の退会や、SQL で直接行った退会も拾う。
     *
     * 紐付け（ecauth_subject）は送り終えたときに外すので、同じ会員を繰り返し記録することはない。
     *
     * @return void
     */
    public function recordMissedWithdrawals()
    {
        $config = $this->objHelper->getConfig();
        $clientId = isset($config['front_client_id']) ? (string) $config['front_client_id'] : '';
        // 会員の紐付けは front_subject_client_id のもの。別の Client に送らない。
        if ($clientId === ''
            || !isset($config['front_subject_client_id'])
            || $clientId !== $config['front_subject_client_id']
        ) {
            return;
        }
        $rows = $this->objQuery->getAll(
            'SELECT customer_id FROM dtb_customer WHERE del_flg = 1 AND ecauth_subject IS NOT NULL'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' s WHERE s.customer_id = dtb_customer.customer_id'
            . ' AND s.front_client_id = ? AND s.action = ?)'
            . ' ORDER BY customer_id LIMIT ' . self::LIMIT,
            array($clientId, self::ACTION_DELETE)
        );
        foreach (is_array($rows) ? $rows : array() as $row) {
            $this->record((int) $row['customer_id'], self::ACTION_DELETE);
        }
    }

    /**
     * 時刻の来たものから順に送る。1 件でも失敗したら、残りは次の機会に回す。
     *
     * 失敗したものは次の時刻が後ろにずれるので、送れないものが 1 件あっても、次の機会には
     * 残りが先に送られる。
     *
     * @return void
     */
    public function send()
    {
        $clientId = $this->getFrontClientId();
        $startedAt = microtime(true);
        foreach ($this->findDue($clientId, self::LIMIT) as $row) {
            if (microtime(true) - $startedAt >= self::TIME_BUDGET_SECONDS) {
                return;
            }
            if (!$this->claim($row)) {
                continue;
            }
            $this->objQuery->begin();
            try {
                $sent = $this->sendLocked($row, $clientId);
            } catch (Throwable $e) {
                $this->objQuery->rollback();
                throw $e;
            }
            if (!$sent) {
                $this->objQuery->rollback();

                return;
            }
            $this->objQuery->commit();
        }
    }

    /**
     * 送る直前の会員の状態で、送る必要があるか。記録してから送るまでに変わることがある。
     *
     * 会員に ecauth_subject があるかは見ない。お客様用の Client を別のものに変えて戻すと、EcAuth には
     * 残っていても、会員がマイページを開くまで空になっているため。EcAuth は、知らない会員の変更には
     * 何もしない。
     *
     * @param string $action
     * @param bool $active 会員が残っていて、退会していない
     * @return bool
     */
    public static function shouldSend($action, $active)
    {
        if ($action === self::ACTION_DELETE) {
            // 退会を取り消された会員のパスキーを消さない
            return !$active;
        }

        return $action === self::ACTION_EMAIL && $active;
    }

    /**
     * @param int $attempts これまでに送った回数（今回を含む）
     * @return int 次に送るまでの秒数
     */
    public static function retryDelay($attempts)
    {
        // 1 分、4 分、16 分、約 1 時間、約 4 時間、約 17 時間、以降は 1 日
        return (int) min(self::FIRST_RETRY_SECONDS * pow(4, min(max($attempts, 1) - 1, 10)), self::MAX_RETRY_SECONDS);
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    /**
     * 送り直すものがあるかは、1 分に 1 回だけ調べる。
     *
     * @return bool
     */
    private static function isTimeToCheck()
    {
        $file = CACHE_REALDIR . 'ecauth_customer_sync_checked';
        $checkedAt = is_file($file) ? @filemtime($file) : false;
        if ($checkedAt !== false && time() - $checkedAt < self::CHECK_INTERVAL_SECONDS) {
            return false;
        }
        // 書き込めない環境では毎回調べる。送り残すよりはよい。
        @touch($file);

        return true;
    }

    /**
     * 応答を先に返す。fastcgi_finish_request() が無い環境では、画面の内容だけを先に送る。
     *
     * @return void
     */
    protected function finishResponse()
    {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();

            return;
        }
        for ($level = ob_get_level(); $level > 0; $level--) {
            @ob_end_flush();
        }
        flush();
    }

    /**
     * @param int $customerId
     * @return array|null 会員の行。無ければ空、読めなければ null
     */
    private function findCustomer($customerId)
    {
        return $this->readCustomer($customerId, '');
    }

    /**
     * @param int $customerId
     * @param string $option
     * @return array|null 会員の行。無ければ空、読めなければ null
     */
    private function readCustomer($customerId, $option)
    {
        $rows = $this->objQuery->getAll(
            'SELECT email, del_flg, ecauth_subject FROM dtb_customer WHERE customer_id = ?' . $option,
            array($customerId)
        );
        if (!is_array($rows)) {
            return null;
        }

        return $rows === array() ? array() : $rows[0];
    }

    /**
     * @param array $customer dtb_customer の行か空
     * @return bool
     */
    private static function isActive(array $customer)
    {
        return $customer !== array() && (int) $customer['del_flg'] === 0;
    }

    /**
     * @param int $customerId
     * @param string $action
     * @return void
     */
    private function record($customerId, $action)
    {
        $config = $this->objHelper->getConfig();
        // お客様用の設定を一時的に空にしている間の変更も記録し、同じ Client ID に戻したときに送る。
        // 一度も設定していない店舗では、どちらも空なので記録しない。
        $clientId = $this->getFrontClientId();
        if ($clientId === '' && isset($config['front_subject_client_id'])) {
            $clientId = (string) $config['front_subject_client_id'];
        }
        if ($clientId === '') {
            return;
        }
        $inserted = $this->objQuery->insert(self::TABLE, array(
            'sync_id' => bin2hex(random_bytes(16)),
            'front_client_id' => $clientId,
            'customer_id' => $customerId,
            'action' => $action,
        ));
        if (!is_int($inserted)) {
            $this->log('Could not record a customer change: customer_id=' . $customerId . ' action=' . $action);
        }
    }

    /**
     * @return bool
     */
    private function hasDue()
    {
        return $this->findDue($this->getFrontClientId(), 1) !== array();
    }

    /**
     * @param string $clientId
     * @param int $limit
     * @return array
     */
    private function findDue($clientId, $limit)
    {
        if ($clientId === '') {
            return array();
        }
        $rows = $this->objQuery->getAll(
            'SELECT sync_id, customer_id, action, attempts FROM ' . self::TABLE
            . ' WHERE front_client_id = ? AND next_attempt_at <= ?'
            . ' ORDER BY next_attempt_at, create_date, sync_id LIMIT ' . (int) $limit,
            array($clientId, time())
        );

        return is_array($rows) ? $rows : array();
    }

    /**
     * 送る前に次の時刻を書いておく。同時に動いた他の処理と二重に送らず、途中で止まっても送り直せる。
     *
     * @return bool
     */
    private function claim(array $row)
    {
        $attempts = (int) $row['attempts'];

        return $this->objQuery->update(
            self::TABLE,
            array('attempts' => $attempts + 1, 'next_attempt_at' => time() + self::retryDelay($attempts + 1)),
            'sync_id = ? AND attempts = ?',
            array($row['sync_id'], $attempts)
        ) === 1;
    }

    /**
     * 会員の行をロックして送り、記録を消す。呼び出し側が確定するまで、この会員の変更は待たされる。
     *
     * ロックしないと、状態を読んでから送り終えるまでの間に退会が取り消されて有効な会員のパスキーを
     * 消したり、続けて変えたメールアドレスが古いほうで上書きされたりする。
     *
     * @param string $clientId
     * @return bool 確定してよければ true
     */
    private function sendLocked(array $row, $clientId)
    {
        $this->limitLockWait();
        $customer = $this->readCustomer((int) $row['customer_id'], ' FOR UPDATE');
        if ($customer === null) {
            return false;
        }
        // お客様用の Client を変えると会員の紐付けが変わる。ロックを待つ間に変わっていたら、前の
        // Client に新しい情報を送らない。行は、元の Client に戻したときのために残す。
        // ここで読んだ設定のまま送る。
        if (!$this->objHelper->fixConfig($this->objQuery) || $this->getFrontClientId() !== $clientId) {
            return false;
        }

        if (self::shouldSend($row['action'], self::isActive($customer))) {
            $result = $row['action'] === self::ACTION_DELETE
                ? $this->objHelper->customerDelete($row['customer_id'])
                : $this->objHelper->customerChangeEmail($row['customer_id'], (string) $customer['email']);
            // 応答の途中で切れると、200 でも error が入る
            if ($result['status'] !== 200 || isset($result['data']['error'])) {
                $this->log(
                    'Failed to send a customer change. Will retry: customer_id=' . $row['customer_id']
                    . ' action=' . $row['action'] . ' status=' . $result['status']
                    . ' attempts=' . ((int) $row['attempts'] + 1)
                );

                return false;
            }
            if ($row['action'] === self::ACTION_DELETE && !$this->clearSubject((int) $row['customer_id'])) {
                return false;
            }
        }

        return is_int($this->objQuery->delete(self::TABLE, 'sync_id = ?', array($row['sync_id'])));
    }

    /**
     * EcAuth から消した会員の紐付けを外す。
     *
     * @param int $customerId
     * @return bool
     */
    private function clearSubject($customerId)
    {
        return is_int($this->objQuery->update(
            'dtb_customer',
            array(),
            'customer_id = ? AND del_flg = 1 AND ecauth_subject IS NOT NULL',
            array($customerId),
            array('ecauth_subject' => 'NULL')
        ));
    }

    /**
     * 管理画面などが会員の行を長くロックしていても、待ち続けない。超えると読めず、次の機会に送り直す。
     *
     * @return void
     */
    protected function limitLockWait()
    {
        if (DB_TYPE === 'pgsql') {
            // SET 文は PREPARE できない。第 3 引数の true は、このトランザクションの間だけの指定
            $this->objQuery->getOne("SELECT set_config('lock_timeout', ?, true)", array(self::LOCK_WAIT_SECONDS . 's'));
        } else {
            $this->objQuery->query('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);
        }
    }

    /**
     * @return string
     */
    private function getFrontClientId()
    {
        $config = $this->objHelper->getConfig();

        return isset($config['front_client_id']) ? (string) $config['front_client_id'] : '';
    }

    /**
     * @param string $message
     * @return void
     */
    protected function log($message)
    {
        GC_Utils_Ex::gfPrintLog('[EcAuthLogin2] ' . $message);
    }
}
