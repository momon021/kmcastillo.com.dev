<?php
require_once __DIR__ . '/../shared/ecosystem_core.php';
unset($_SESSION['kmc_auth_scheduling']);
header('Location: login.php');
exit;
