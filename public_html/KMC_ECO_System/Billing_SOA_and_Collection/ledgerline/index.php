<?php
require_once dirname(__DIR__, 2) . '/shared/ecosystem_core.php';
kmc_require_system_login('billing');
$query = ['view' => 'ledgerline'];
foreach (['section', 'record'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key])) {
        $query[$key] = $_GET[$key];
    }
}
header('Location: ../index.php?' . http_build_query($query), true, 302);
exit;
