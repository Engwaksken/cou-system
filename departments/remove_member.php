<?php
// Members are removed from a department with the button on the departments page, which checks the request first.
require_once '../config/config.php';
requireLogin();
redirect(BASE_URL . 'departments/index.php');
