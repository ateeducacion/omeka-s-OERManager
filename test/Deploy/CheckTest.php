<?php

declare(strict_types=1);

namespace OERManager\Test\Deploy;

use OERManager\Deploy\Check;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/deploy/check.php';

final class CheckTest extends TestCase
{
    #[DataProvider('sizes')]
    public function testBytes(string $value, int $expected): void
    {
        self::assertSame($expected, Check::bytes($value));
    }

    public static function sizes(): array
    {
        return [
            'megabytes' => ['512M', 536870912],
            'lower case' => ['1g', 1073741824],
            'plain bytes' => ['1024', 1024],
            'no limit' => ['-1', -1],
            'empty' => ['', 0],
        ];
    }

    public function testHuman(): void
    {
        self::assertSame('0 B', Check::human(0));
        self::assertSame('1,5 GB', Check::human(1610612736));
    }

    #[DataProvider('configurations')]
    public function testConfigValueReadsWithoutExecuting(string $body, string|false|null $expected): void
    {
        self::assertSame($expected, Check::configValue("<?php\nreturn [{$body}];", 'base_path'));
    }

    public static function configurations(): array
    {
        return [
            'absent' => ["'other' => 'x'", null],
            'null' => ["'base_path' => null,", null],
            'literal' => ["'base_path' => '/srv/files'", '/srv/files'],
            'expression' => ["'base_path' => OMEKA_PATH . '/files'", false],
            'literal and expression' => ["'base_path' => '/srv' . \$x", false],
            'commented out' => ["// 'base_path' => '/srv/files',\n", null],
            'would stop if executed' => ["'x' => exit(9), 'base_path' => '/srv/files'", '/srv/files'],
        ];
    }

    public function testConfigValueAcceptsBothWaysOfWritingAClassName(): void
    {
        foreach (['Omeka\File\Store', 'Omeka\\\\File\\\\Store'] as $written) {
            $source = "<?php return ['aliases' => ['{$written}' => 'Cloud\Store']];";
            self::assertSame('Cloud\Store', Check::configValue($source, 'Omeka\File\Store'));
        }
    }

    public function testVocabulary(): void
    {
        $uri = Check::VOCABULARIES['schema'];
        self::assertSame(Check::INFO, Check::vocabulary('schema', [])[0]);
        self::assertSame(Check::OK, Check::vocabulary('schema', ['schema' => $uri])[0]);
        self::assertSame(Check::BLOCK, Check::vocabulary('schema', ['schema' => 'http://schema.org/'])[0]);
        self::assertSame(Check::BLOCK, Check::vocabulary('schema', ['sdo' => $uri])[0]);
    }

    public function testModule(): void
    {
        $installed = ['active' => true, 'version' => '1.0.5'];
        self::assertSame([Check::INFO, 'activo · 1.0.5'], Check::module($installed, '1.0.5'));
        self::assertSame(Check::WARN, Check::module($installed, '1.0.9')[0]);
        self::assertSame(Check::WARN, Check::module($installed, null)[0]);
        self::assertSame(Check::WARN, Check::module($installed, '')[0]);
        self::assertSame(Check::INFO, Check::module(null, '1.0.9')[0]);
    }
}
