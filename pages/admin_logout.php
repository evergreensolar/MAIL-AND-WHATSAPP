<?php
defined('APP') or exit;

csrf_check();
unset($_SESSION['admin_id']);
session_regenerate_id(true);
redirect(['page' => 'admin_login']);
