<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A person copies an example of the README into a file of the app, often with
 * a namespace. So each example names the classes that it uses.
 */
final class ReadmeTest extends TestCase
{
    public function test_each_example_imports_its_classes(): void
    {
        preg_match_all('/^ *```php\n(.*?)^ *```/ms', (string) file_get_contents(dirname(__DIR__, 2) . '/README.md'), $matches);

        self::assertNotSame([], $matches[1]);
        foreach ($matches[1] as $example) {
            preg_match_all('/(?<![\\\\\w$>:])([A-Z]\w+)(?=::|\(| \$)|(?<=instanceof |new )([A-Z]\w+)/', $example, $names);
            foreach (array_unique(array_filter([...$names[1], ...$names[2]])) as $name) {
                self::assertMatchesRegularExpression('/^use [\w\\\\]+\\\\' . $name . ';$/m', $example, $name . ' in this example: ' . $example);
            }
        }
    }
}
