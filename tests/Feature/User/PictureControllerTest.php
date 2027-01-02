<?php

namespace Tests\Feature\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Intervention\Image\ImageManager;
use Tests\TestCase;

class PictureControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('media_extensions', 'jpg,jpeg,png,gif,webp,mp4');

        $this->user = User::factory()->create(['timebonus' => now()]);
    }

    public function testAvatarIsTakenFromChosenArea(): void
    {
        // Красное фото с синим квадратом в правом верхнем углу
        $this->upload(['photo' => $this->photo(), 'crop' => ['x' => 200, 'y' => 0, 'size' => 100, 'rotate' => 0]]);

        // Фото осталось целым, аватар — из выбранной области
        $this->assertSame([300, 200], $this->imageSize($this->user->picture));
        // Область меньше 128 не растягивается
        $this->assertSame([100, 100], $this->imageSize($this->user->avatar));
        $this->assertSame('0000ff', $this->imageColor($this->user->avatar));

        $old = [public_path($this->user->picture), public_path($this->user->avatar)];

        // После поворота вправо верхний правый угол становится нижним правым: фото уже 200×300
        $this->upload(['photo' => $this->photo(), 'crop' => ['x' => 100, 'y' => 200, 'size' => 100, 'rotate' => 90]]);
        $this->assertSame('0000ff', $this->imageColor($this->user->avatar));
        $this->assertFileDoesNotExist($old[0]);
        $this->assertFileDoesNotExist($old[1]);

        // Область за краем сдвигается внутрь фото
        $this->upload(['photo' => $this->photo(), 'crop' => ['x' => 5000, 'y' => 0, 'size' => 100]]);
        $this->assertSame('0000ff', $this->imageColor($this->user->avatar));

        // Без области, в том числе с пустыми полями формы, берётся середина
        $this->upload(['photo' => $this->photo(), 'crop' => ['x' => '', 'y' => '', 'size' => '', 'rotate' => '']]);
        $this->assertSame([128, 128], $this->imageSize($this->user->avatar));
        $this->assertSame('ff0000', $this->imageColor($this->user->avatar));
    }

    public function testWrongAreaIsRejected(): void
    {
        $this->actingAs($this->user)
            ->post('/pictures', ['photo' => $this->photo(), 'crop' => ['x' => -1, 'size' => 0, 'rotate' => 45]])
            ->assertSessionHasErrors(['crop.x', 'crop.size', 'crop.rotate']);

        $this->assertNull($this->user->fresh()->picture);
    }

    public function testGifAvatarIsAnimatedOnlyWhenEnabled(): void
    {
        $this->upload(['photo' => $this->gif()]);
        $this->assertStringEndsWith('.png', $this->user->avatar);

        $this->overrideSetting('avatar_animated', 1);
        $this->upload(['photo' => $this->gif(), 'crop' => ['x' => 0, 'y' => 0, 'size' => 100]]);

        $avatar = app(ImageManager::class)->decode(public_path($this->user->avatar));
        $this->assertStringEndsWith('.gif', $this->user->avatar);
        $this->assertSame([3, 100, 100], [count($avatar), $avatar->width(), $avatar->height()]);

        // Обычное фото остаётся png
        $this->upload(['photo' => $this->photo()]);
        $this->assertStringEndsWith('.png', $this->user->avatar);
    }

    public function testAnimatedAvatarKeepsTransparency(): void
    {
        $this->overrideSetting('avatar_animated', 1);
        $this->upload(['photo' => $this->gif(transparent: true)]);

        $avatar = app(ImageManager::class)->decode(public_path($this->user->avatar));

        $this->assertCount(3, $avatar);
        $this->assertTrue($avatar->colorAt(5, 5)->isClear());
        $this->assertFalse($avatar->colorAt(64, 64)->isClear());
    }

    public function testHeavyGifAvatarSkipsFramesAndKeepsSpeed(): void
    {
        $this->overrideSetting('avatar_animated', 1);

        // Шум почти не сжимается: 60 кадров тяжелее лимита. Задержку 0,01 браузеры показывают как 0,1
        $this->upload(['photo' => $this->gif(60, true, delay: 0.01)]);

        $avatar = app(ImageManager::class)->decode(public_path($this->user->avatar));
        $duration = 0;

        foreach ($avatar as $frame) {
            $duration += $frame->delay();
        }

        $this->assertLessThan(60, count($avatar));
        $this->assertGreaterThan(1, count($avatar));
        $this->assertEqualsWithDelta(6, $duration, 0.01);
        $this->assertLessThan(550 * 1024, filesize(public_path($this->user->avatar)));
    }

    public function testVideoIsRejected(): void
    {
        // mp4 есть в медиа-расширениях, но аватар из видео не нарезать — раньше это был 500
        $this->actingAs($this->user)
            ->from('/pictures')
            ->post('/pictures', ['photo' => UploadedFile::fake()->create('me.mp4', 100, 'video/mp4')])
            ->assertRedirect('/pictures')
            ->assertSessionHasErrors(['photo' => __('validator.extension')]);

        $this->assertNull($this->user->fresh()->picture);
    }

    public function testImageWithForeignExtensionIsRejected(): void
    {
        // Настоящая картинка под именем .html прошла бы mimes и легла бы в uploads страницей
        $image = UploadedFile::fake()->image('me.jpg', 100, 100);
        $photo = new UploadedFile($image->getPathname(), 'me.html', null, null, true);

        $this->actingAs($this->user)
            ->post('/pictures', ['photo' => $photo])
            ->assertSessionHasErrors(['photo' => __('validator.extension')]);

        $this->assertNull($this->user->fresh()->picture);
    }

    public function testSmallPhotoIsRejected(): void
    {
        $this->actingAs($this->user)
            ->post('/pictures', ['photo' => UploadedFile::fake()->image('me.jpg', 50, 50)])
            ->assertSessionHasErrors(['photo' => __('validator.weight_min', ['weight' => 100])]);

        $this->assertNull($this->user->fresh()->picture);
    }

    public function testMissingPhotoIsRejected(): void
    {
        $this->actingAs($this->user)
            ->post('/pictures', [])
            ->assertSessionHasErrors(['photo' => __('validator.image_upload_failed')]);
    }

    public function testDeleteWithoutPhotoFails(): void
    {
        $this->actingAs($this->user)
            ->delete('/pictures/delete')
            ->assertRedirect('profile')
            ->assertSessionHasErrors();
    }

    private function upload(array $files): void
    {
        $this->actingAs($this->user)->post('/pictures', $files)->assertRedirect('profile')->assertSessionHasNoErrors();
        $this->user->refresh();
    }

    /**
     * Красное фото 300×200 с синим квадратом 100×100 в правом верхнем углу
     */
    private function photo(): UploadedFile
    {
        $image = imagecreatetruecolor(300, 200);
        imagefill($image, 0, 0, 0xFF0000);
        imagefilledrectangle($image, 200, 0, 299, 99, 0x0000FF);
        $path = tempnam(sys_get_temp_dir(), 'photo');
        imagepng($image, $path);

        return new UploadedFile($path, 'me.png', null, null, true);
    }

    private function gif(int $frames = 3, bool $noise = false, bool $transparent = false, float $delay = 0.1): UploadedFile
    {
        $gif = app(ImageManager::class)->createImage(128, 128, static function ($animation) use ($frames, $noise, $transparent, $delay): void {
            mt_srand(1);

            for ($i = 0; $i < $frames; $i++) {
                $frame = imagecreatetruecolor(128, 128);
                imagefill($frame, 0, 0, 0x102030 * ($i % 5 + 1));

                for ($p = 0; $noise && $p < 128 * 128; $p++) {
                    imagesetpixel($frame, $p % 128, intdiv($p, 128), mt_rand(0, 0xFFFFFF));
                }

                if ($transparent) {
                    imagealphablending($frame, false);
                    imagesavealpha($frame, true);
                    imagefilledrectangle($frame, 0, 0, 127, 30, 0x7FFFFFFF);
                }

                ob_start();
                imagepng($frame);
                $animation->add(ob_get_clean(), $delay);
            }
        });

        $path = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($path, (string) $gif->encodeUsingFileExtension('gif'));

        return new UploadedFile($path, 'me.gif', null, null, true);
    }

    /**
     * @return array<int, int>
     */
    private function imageSize(string $path): array
    {
        return array_slice((array) getimagesize(public_path($path)), 0, 2);
    }

    private function imageColor(string $path): string
    {
        return ltrim(app(ImageManager::class)->decode(public_path($path))->colorAt(50, 50)->toHex(), '#');
    }
}
