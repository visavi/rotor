<?php

namespace Tests\Unit\Support;

use App\Support\Locale;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * Зеркальные стили для языков с письмом справа налево
 */
class LocaleRtlTest extends TestCase
{
    private string $build;

    protected function setUp(): void
    {
        parent::setUp();

        // Своя сборка: public/build в репозитории нет
        $this->build = 'build_rtl_test';
        @mkdir(public_path($this->build));
        file_put_contents(public_path($this->build . '/manifest.json'), json_encode([
            'theme.js' => ['file' => 'assets/app-1.js', 'src' => 'theme.js', 'isEntry' => true, 'css' => ['assets/app-1.css']],
        ]));

        // TestCase подменяет Vite заглушкой, здесь нужен настоящий
        $this->withVite();
        Vite::useHotFile(storage_path('no-hot-file'));
    }

    protected function tearDown(): void
    {
        @unlink(public_path($this->build . '/manifest.json'));
        @rmdir(public_path($this->build));

        parent::tearDown();
    }

    public function testRtlLanguageGetsMirroredStylesOnly(): void
    {
        $this->app->setLocale('ar');
        $html = $this->tags();

        $this->assertSame('rtl', Locale::direction());
        $this->assertStringContainsString('assets/app-1.rtl.css', $html);
        $this->assertStringNotContainsString('assets/app-1.css', $html);
        $this->assertStringContainsString('assets/app-1.js', $html);
    }

    public function testOtherLanguagesKeepOrdinaryStyles(): void
    {
        $this->app->setLocale('ru');
        $html = $this->tags();

        $this->assertSame('ltr', Locale::direction());
        $this->assertStringContainsString('assets/app-1.css', $html);
        $this->assertStringNotContainsString('.rtl.css', $html);
    }

    public function testEveryThemeSetsDirection(): void
    {
        foreach (glob(resource_path('views/themes/*/layout.blade.php')) as $layout) {
            $this->assertStringContainsString('Locale::direction()', (string) file_get_contents($layout), $layout);
        }
    }

    private function tags(): string
    {
        return Vite::__invoke(['theme.js'], $this->build)->toHtml();
    }
}
