--TEST--
tests/test-payment-request-mail.php
--FILE--
<?php
require __DIR__ . '/../../tests/test-payment-request-mail.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
