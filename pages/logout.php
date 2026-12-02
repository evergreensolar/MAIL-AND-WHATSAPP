<?php
defined('APP') or exit;

csrf_check();
unset($_SESSION['user'], $_SESSION['upass']);
session_regenerate_id(true);
redirect(['page' => 'login']);
