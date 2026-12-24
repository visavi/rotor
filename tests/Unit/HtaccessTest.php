<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Запреты по имени файла в корневом .htaccess.
 * Когда корень сайта — каталог движка, а не public, они действуют и на файлы в public
 */
class HtaccessTest extends TestCase
{
    public static function deniedProvider(): array
    {
        return [
            ['.env'],
            ['.git'],
            ['artisan'],
            ['cron.php'],
        ];
    }

    public static function allowedProvider(): array
    {
        return [
            ['index.php'],
            ['test_cron.php'],
            ['cron.php.bak.jpg'],
            ['artisan.png'],
            ['greenville.jpg'],
            ['dotenv.js'],
        ];
    }

    #[DataProvider('deniedProvider')]
    public function testFileIsDenied(string $name): void
    {
        $this->assertTrue($this->isDenied($name));
    }

    #[DataProvider('allowedProvider')]
    public function testFileIsAllowed(string $name): void
    {
        $this->assertFalse($this->isDenied($name));
    }

    /**
     * Совпадает ли имя с одним из запретов <FilesMatch> или <Files ~>
     */
    private function isDenied(string $name): bool
    {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/.htaccess');

        preg_match_all('/<(?:FilesMatch|Files\s+~)\s+"([^"]+)">\s*(.*?)<\/Files(?:Match)?>/s', $content, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches);

        foreach ($matches as [, $pattern, $body]) {
            if (str_contains($body, 'Deny from all') && preg_match('#' . str_replace('#', '\#', $pattern) . '#', $name)) {
                return true;
            }
        }

        return false;
    }

    public static function uploadProvider(): array
    {
        return [
            ['uploads/files/shell.php', true],
            ['uploads/files/shell.PHP', true],
            ['uploads/files/shell.php/x', true],
            ['uploads/avatars/shell.phtml', true],
            ['uploads/shell.phar', true],
            ['assets/modules/shell.php', true],
            ['uploads/files/photo.jpg', false],
            ['uploads/files/script.py', false],
            ['uploads/files/my.php.jpg', false],
            ['uploads/files/note.phpx', false],
            ['index.php', false],
            ['forums/uploads/index.php', false],
        ];
    }

    /**
     * Скрипт в каталоге загрузок не выполняется
     */
    #[DataProvider('uploadProvider')]
    public function testScriptInUploadsIsForbidden(string $path, bool $isForbidden): void
    {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/public/.htaccess');

        $this->assertSame(1, preg_match('/^\s*RewriteRule (\S*uploads\S*) - \[F,L,NC\]$/m', $content, $rule));
        $this->assertSame($isForbidden, preg_match('~' . $rule[1] . '~i', $path) === 1);
    }
}
