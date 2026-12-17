<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 5b 申請種別の初期6種別と、初期登録で足りない分の判定（05 §2.1。ApprovalTypeCatalog）
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalTypeCatalog.php';
use IMS\Module\Approval\ApprovalTypeCatalog as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$d = C::defaults();
t('初期は6種別', count($d), 6);
t('type_code は要件定義書 §2.1 の順', array_column($d, 'type_code'), ['paid_leave', 'late_early', 'expense', 'overtime', 'business_trip', 'trip_allowance']);
t('種別名', array_column($d, 'type_name'), ['有給休暇申請', '遅刻・早退申請', '経費精算申請', '残業申請', '出張申請', '出張手当申請']);
t('並び順は1から', array_column($d, 'sort_order'), [1, 2, 3, 4, 5, 6]);

t('何も無ければ6種別すべて', count(C::missing([])), 6);
t('すべてあれば何も入れない', C::missing(array_column($d, 'type_code')), []);
t('一部だけ無ければその分だけ', array_column(C::missing(['paid_leave', 'overtime']), 'type_code'), ['late_early', 'expense', 'business_trip', 'trip_allowance']);
t('足りない分も元の並び順を保つ', array_column(C::missing(['paid_leave']), 'sort_order'), [2, 3, 4, 5, 6]);
t('人事が追加した独自の種別があっても影響しない', count(C::missing(array_merge(array_column($d, 'type_code'), ['custom_x']))), 0);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
