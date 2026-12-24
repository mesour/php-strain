--TEST--
Subject::triple(), the only test that reaches it in phpunit.fallback-phpt.xml
--FILE--
<?php
require __DIR__ . '/../../src-fallback/Subject.php';
echo (new Fixture\Fallback\Subject())->triple(2);
--EXPECT--
6
