--TEST--
tests/test-balance-received-notice.php
--FILE--
<?php
require __DIR__ . '/../../tests/test-balance-received-notice.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
