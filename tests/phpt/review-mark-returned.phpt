--TEST--
tests/test-review-mark-returned.php
--FILE--
<?php
require __DIR__ . '/../../tests/test-review-mark-returned.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
