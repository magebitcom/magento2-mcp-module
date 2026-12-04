<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Di;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * `setup:di:compile` writes every optional constructor argument's default into generated/metadata with
 * var_export(). An object default (`= new Foo()`) is exported as `Foo::__set_state()`, which the class does not
 * have, so the compiled configuration cannot be loaded. Defaults must be scalars, arrays or null.
 */
class ConstructorDefaultsTest extends TestCase
{
    public function testNoConstructorParameterDefaultsToAnObject(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];
        // Every top-level PHP directory the compiler scans; tests, docs, configuration and templates hold no classes.
        $skipped = ['Test', 'dev', 'docs', 'etc', 'view', 'i18n'];
        foreach (scandir($root) ?: [] as $dir) {
            if ($dir[0] === '.' || in_array($dir, $skipped, true) || !is_dir($root . '/' . $dir)) {
                continue;
            }
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $class = 'Magebit\\Mcp\\' . str_replace(
                    ['/', '.php'],
                    ['\\', ''],
                    substr($file->getPathname(), strlen($root) + 1)
                );
                if (!class_exists($class)) {
                    continue;
                }
                $constructor = (new ReflectionClass($class))->getConstructor();
                foreach ($constructor?->getParameters() ?? [] as $parameter) {
                    if ($parameter->isDefaultValueAvailable() && is_object($parameter->getDefaultValue())) {
                        $offenders[] = $class . '::$' . $parameter->getName();
                    }
                }
            }
        }

        self::assertSame([], $offenders);
    }
}
