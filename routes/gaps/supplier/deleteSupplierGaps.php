<?php

declare(strict_types=1);
require 'vendor/autoload.php';
require_once 'includes/connection.php';
require_once 'includes/authMiddleware.php';
require_once 'includes/gapsScheduleCorrectionService.php';
header('Content-Type: application/json');
date_default_timezone_set('Africa/Lagos');
gapsCorrectionHandle($conn, 'supplier', false);
