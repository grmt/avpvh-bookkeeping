--TEST--
tests/test-fee-recalculation-log.php
--FILE--
<?php
require __DIR__ . '/../../tests/test-fee-recalculation-log.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
