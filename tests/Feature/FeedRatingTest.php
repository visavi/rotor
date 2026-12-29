<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\User;
use App\Services\FeedService;
use App\Services\RatingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeedRatingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Записи, как они лежат в кеше ленты: загружены до голоса
     */
    private function cachedComments(int $count): Collection
    {
        Comment::factory()->count($count)->create();

        return Comment::query()->with(['user', 'files'])->get()->toBase();
    }

    public function testVoteIsVisibleInCachedFeed(): void
    {
        $user = User::factory()->create();
        $items = $this->cachedComments(1);

        $this->assertTrue((new RatingService())->vote($user, 'comments', $items[0]->id, '+')['success']);
        $this->assertSame(0, (int) $items[0]->rating);

        $this->actingAs($user);
        (new FeedService())->applyVotes($items);

        $this->assertSame(1, $items[0]->rating);
        $this->assertSame('+', $items[0]->getAttribute('user_vote'));
        $this->assertFalse($items[0]->isDirty('rating'));
    }

    public function testRenderRefreshesRatingsWithOneQuery(): void
    {
        $items = $this->cachedComments(5);
        Comment::query()->toBase()->update(['rating' => 7]);

        $queries = 0;
        DB::listen(static function ($query) use (&$queries): void {
            $queries += (int) str_contains($query->sql, 'AS type, id, rating');
        });

        (new FeedService())->render($items);

        $this->assertSame([7], $items->pluck('rating')->unique()->all());
        $this->assertSame(1, $queries);
    }

    public function testDeletedRecordKeepsCachedRating(): void
    {
        $items = $this->cachedComments(1);
        Comment::query()->toBase()->delete();

        (new FeedService())->applyVotes($items);

        $this->assertSame(0, (int) $items[0]->rating);
    }
}
