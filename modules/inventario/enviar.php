<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/php/auth-bootstrap.php';
require_once dirname(__DIR__,2).'/php/document-email-controller.php';
renderDocumentEmail(($_GET['type']??'')==='receipt'?'receipt':'delivery');
