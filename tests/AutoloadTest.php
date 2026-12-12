<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every class in `src/` must be loadable BY ITSELF.
 *
 * The autoloader here is pure PSR-4 - no classmap - so a file holding two
 * classes only ever resolves the one it is named after. This package shipped
 * with `ErrorCode`, `VarnirException`, `Chain` and `SendResult` sharing files
 * with their neighbours, which meant a consumer whose first contact with the
 * SDK was `new \Varnir\VarnirException(...)` got "class not found" rather
 * than an exception. It passed every test we had, because something else
 * always happened to load the file first.
 *
 * A test rather than a convention: the failure only appears in code we do not
 * write.
 */
final class AutoloadTest extends TestCase
{
    public function testEveryClassResolvesFromItsOwnFileName(): void
    {
        $files = glob(dirname(__DIR__) . '/src/*.php') ?: [];
        $this->assertNotEmpty($files, 'no sources found to check');

        foreach ($files as $file) {
            $name = 'Varnir\\' . basename($file, '.php');
            $this->assertTrue(
                class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name),
                "{$name} does not autoload from " . basename($file)
                . " - PSR-4 resolves a name to a file, so a class sharing another's file is invisible until "
                . 'that other one is loaded'
            );
        }
    }
}
