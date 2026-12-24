<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\File;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AjaxFileUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);

        Relation::morphMap([Comment::$morphName => Comment::class]);
    }

    public function testFilesFollowEditRulesOfRecord(): void
    {
        $user = User::factory()->create();
        $comment = Comment::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDay()]);
        $file = File::factory()->create(['relate_type' => Comment::$morphName, 'relate_id' => $comment->id, 'user_id' => $user->id]);
        $payload = ['type' => Comment::$morphName, 'id' => $file->id];

        // Время на правку комментария вышло
        $this->actingAs($user)
            ->postJson('/ajax/file/upload', ['id' => $comment->id, 'file' => UploadedFile::fake()->create('a.txt', 1)] + $payload)
            ->assertForbidden();
        $this->postJson('/ajax/file/sort', ['sort' => (string) $file->id] + $payload)->assertForbidden();
        $this->postJson('/ajax/file/delete', $payload)->assertForbidden();
        $this->assertModelExists($file);

        $comment->forceFill(['created_at' => now()])->save();
        $this->postJson('/ajax/file/delete', $payload)->assertOk();
        $this->assertModelMissing($file);
    }

    public function testFileArrayIsRejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/ajax/file/upload', [
                'type' => Comment::$morphName,
                'id'   => 0,
                'file' => [UploadedFile::fake()->create('a.txt', 1), UploadedFile::fake()->create('b.txt', 1)],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
