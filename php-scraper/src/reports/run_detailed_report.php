<?php
require_once __DIR__ . '/../../vendor/autoload.php';
$config = require __DIR__ . '/../../config/config.php';
$reporter = new \GispScraper\reports\DetailedReporter($config);
$reporter->generate();
