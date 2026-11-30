<?php

require __DIR__ . '/config.php';

header(isset($_SESSION['user_id']) ? 'Location: dashboard.php' : 'Location: login.php');
exit;
