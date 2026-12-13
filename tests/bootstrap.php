<?php

require __DIR__.'/../vendor/autoload.php';

// Fail once, before PHPUnit starts any cases. Never clear a deployment's cache.
if ((require __DIR__.'/../bootstrap/app.php')->configurationIsCached()) {
    throw new RuntimeException('Refusing to run tests with cached Laravel configuration. Use a separate development checkout or CI.');
}
