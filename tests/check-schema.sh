#!/usr/bin/env bash
# プラグインが追加する列・索引・表・フックが揃っていることを、DB の中身で確かめる。
# 新規インストールとアップデートの両方の後に実行し、どちらも同じ形になることを保証する。
# PostgreSQL と MySQL のどちらも、同じ想定と比べる。
#
#   tests/check-schema.sh pgsql docker compose exec -T postgres psql -U eccube_db_user -d eccube_db
#   tests/check-schema.sh mysql docker compose exec -T -e MYSQL_PWD=password mysql mysql -ueccube_db_user eccube_db
set -euo pipefail

db="${1:?使い方: tests/check-schema.sh <pgsql|mysql> <DB クライアントのコマンド...>}"
shift

case "$db" in
    pgsql)
        actual="$("$@" -v ON_ERROR_STOP=1 -At <<'SQL'
SELECT line FROM (
    SELECT 'column ' || table_name || '.' || column_name AS line FROM information_schema.columns
     WHERE table_schema = CURRENT_SCHEMA()
       AND (table_name LIKE 'plg\_ecauth\_%' OR (table_name IN ('dtb_customer', 'dtb_member') AND column_name LIKE 'ecauth\_%'))
    UNION ALL
    SELECT 'index ' || indexname || CASE WHEN indexdef LIKE 'CREATE UNIQUE %' THEN ' unique' ELSE '' END FROM pg_indexes
     WHERE schemaname = CURRENT_SCHEMA() AND indexname LIKE '%ecauth%'
    UNION ALL
    SELECT 'hook ' || h.hook_point FROM dtb_plugin_hookpoint h JOIN dtb_plugin p ON p.plugin_id = h.plugin_id
     WHERE p.plugin_code = 'EcAuthLogin2'
) t ORDER BY line COLLATE "C";
SQL
        )"
        ;;
    mysql)
        # 文を分けて実行する。UNION でつなぐと、information_schema の列と EC-CUBE の表の列で
        # 照合順序が違い、エラーになることがある。
        # 主キーの索引は MySQL では PRIMARY という名前になるので、PostgreSQL の名前（<表>_pkey）に
        # 読み替えて、想定を 1 つにする。複数列の索引が 1 行になるように DISTINCT を付ける。
        actual="$("$@" -N -B <<'SQL'
SELECT CONCAT('column ', table_name, '.', column_name) FROM information_schema.columns
 WHERE table_schema = DATABASE()
   AND (table_name LIKE 'plg\_ecauth\_%' OR (table_name IN ('dtb_customer', 'dtb_member') AND column_name LIKE 'ecauth\_%'));
SELECT DISTINCT CONCAT(
           'index ',
           IF(index_name = 'PRIMARY', CONCAT(table_name, '_pkey'), index_name),
           IF(non_unique = 0, ' unique', '')
       )
  FROM information_schema.statistics
 WHERE table_schema = DATABASE()
   AND (index_name LIKE '%ecauth%' OR (index_name = 'PRIMARY' AND table_name LIKE 'plg\_ecauth\_%'));
SELECT CONCAT('hook ', h.hook_point) FROM dtb_plugin_hookpoint h JOIN dtb_plugin p ON p.plugin_id = h.plugin_id
 WHERE p.plugin_code = 'EcAuthLogin2';
SQL
        )"
        ;;
    *)
        echo "::error::DB の種類は pgsql か mysql を指定してください（指定: ${db}）" >&2
        exit 2
        ;;
esac

# 並び順は DB に任せず、ここでそろえる
actual="$(printf '%s\n' "$actual" | LC_ALL=C sort)"

expected="$(LC_ALL=C sort <<'EOS'
column dtb_customer.ecauth_subject
column dtb_customer.ecauth_verified_email_hash
column dtb_member.ecauth_subject
column plg_ecauth_customer_sync.action
column plg_ecauth_customer_sync.attempts
column plg_ecauth_customer_sync.create_date
column plg_ecauth_customer_sync.customer_id
column plg_ecauth_customer_sync.front_client_id
column plg_ecauth_customer_sync.next_attempt_at
column plg_ecauth_customer_sync.sync_id
column plg_ecauth_rate_limit.expires_at
column plg_ecauth_rate_limit.hits
column plg_ecauth_rate_limit.rate_key
hook LC_Page_Admin_Index_action_before
hook outputfilterTransform
hook prefilterTransform
index idx_dtb_member_ecauth_subject unique
index idx_plg_ecauth_customer_sync_next
index idx_plg_ecauth_rate_limit_expires
index plg_ecauth_customer_sync_pkey unique
index plg_ecauth_rate_limit_pkey unique
index uk_dtb_customer_ecauth_subject unique
EOS
)"

diff <(echo "$expected") <(echo "$actual") || { echo "::error::DB の形が想定と違います（< 想定 / > 実際）" >&2; exit 1; }
echo "列・索引・表・フックが揃っています（${db}）"
