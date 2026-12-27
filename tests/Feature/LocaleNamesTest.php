<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Locale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Порядок и названия языков в списках выбора
 */
class LocaleNamesTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    /** @var array<string, string> */
    private array $paths;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paths = (new ReflectionProperty(Locale::class, 'paths'))->getValue();

        // Модуль-язык: коды идут не в том порядке, что названия, у xc названия нет
        $this->path = storage_path('framework/testing/locale_names');
        foreach (['xa' => 'العربية', 'xb' => 'Deutsch', 'xd' => 'Беларуская', 'xc' => null] as $code => $name) {
            File::ensureDirectoryExists($this->path . '/' . $code);
            File::put($this->path . '/' . $code . '/main.php', '<?php return ' . var_export($name ? ['lang' => $name] : [], true) . ';');
        }

        Locale::addPath($this->path);

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('language', 'ru');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);
        (new ReflectionProperty(Locale::class, 'paths'))->setValue(null, $this->paths);
        (new ReflectionProperty(Locale::class, 'languages'))->setValue(null, null);

        parent::tearDown();
    }

    public function testSiteLanguageIsFirstOthersAreSortedByName(): void
    {
        $names = array_intersect_key(Locale::names(), array_flip(['ru', 'en', 'ua', 'xa', 'xb', 'xc', 'xd']));

        $this->assertSame([
            'ru' => 'Русский',
            'xb' => 'Deutsch',
            'en' => 'English',
            'xc' => 'XC',
            'xd' => 'Беларуская',
            'ua' => 'Українська',
            'xa' => 'العربية',
        ], $names);
    }

    public function testListsShowNamesInSameOrder(): void
    {
        $boss = User::factory()->boss()->create();

        foreach (['/settings', '/admin/settings?act=mains'] as $url) {
            $this->actingAs($boss)->get($url)
                ->assertOk()
                ->assertSeeInOrder(['id="language"', '>Русский</option>', '>Deutsch</option>', '>English</option>', '>العربية</option>'], false);
        }
    }

    public function testDialogShowsNamesInSameOrder(): void
    {
        $html = view('app/_language_dialog')->render();

        $this->assertMatchesRegularExpression('/data-lang="ru".*data-lang="xb".*data-lang="en".*data-lang="xa"/s', $html);
    }

    public function testFallbackLanguageIsCoreOnly(): void
    {
        $html = (string) $this->actingAs(User::factory()->boss()->create())
            ->get('/admin/settings?act=mains')->getContent();

        [$language, $fallback] = explode('id="language_fallback"', $html, 2);
        $fallback = strstr($fallback, '</select>', true);

        $this->assertStringContainsString('value="xb"', $language);
        $this->assertStringContainsString('value="en"', $fallback);
        $this->assertStringNotContainsString('value="xb"', $fallback);
    }

    public function testLanguageChoiceSurvivesValidationError(): void
    {
        $this->actingAs(User::factory()->boss()->create())
            ->withSession(['_old_input' => ['sets' => ['language' => 'xb', 'language_fallback' => 'en']]])
            ->get('/admin/settings?act=mains')
            ->assertSee('value="xb" selected', false)
            ->assertSee('value="en" selected', false);
    }
}
