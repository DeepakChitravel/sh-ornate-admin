<?php
// C:\xampp\htdocs\sh-ornate-admin\logout.php
session_name('SH_ORNATE_ADMIN_SESS');
session_start();
session_unset();
session_destroy();
header('Location: login.php');
exit;