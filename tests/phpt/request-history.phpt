--TEST--
tests/test-request-history.php
--FILE--
<?php
require __DIR__ . '/../../tests/test-request-history.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
