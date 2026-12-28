<?php

namespace App\Console\Commands;

use App\Models\Comment;
use App\Models\User;
use App\Support\Registry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class SearchImport extends Command
{
    protected $signature = 'search:import {--model= : Import only this model class (short name or FQCN)}';
    protected $description = 'Sync existing records to search index';

    /**
     * Handle
     */
    public function handle(): int
    {
        /** @var array<int, class-string<Model>> $allModels */
        $allModels = array_merge([
            User::class,
            Comment::class,
        ], array_column(Registry::$search, 'class'));

        /** @var string|null $filter */
        $filter = $this->option('model');

        if ($filter) {
            $models = array_values(array_filter($allModels, fn ($m) => $m === $filter || class_basename($m) === $filter));

            if (empty($models)) {
                $this->error("Model '{$filter}' not found in search registry.");

                return SymfonyCommand::FAILURE;
            }

            foreach ($models as $modelClass) {
                DB::table('search')
                    ->where('relate_type', (new $modelClass())->getMorphClass())
                    ->delete();
            }
        } else {
            $models = $allModels;
            DB::table('search')->truncate();
        }

        DB::disableQueryLog();
        DB::connection()->unsetEventDispatcher();

        foreach ($models as $modelClass) {
            $this->syncModelRecords($modelClass);
        }

        // Одного раздела это не касается: ради новостей не пересобирать индекс по всему форуму
        if (! $filter) {
            $this->rebuildFullText();
        }

        $this->info('Search index sync completed!');

        return SymfonyCommand::SUCCESS;
    }

    /**
     * Собирает полнотекстовый индекс заново
     *
     * Заливка пачками дописывает в него отдельный кусок каждого слова на каждую пачку:
     * на 700 тысячах записей он занимал 380 МБ вместо 88 и не помещался в память.
     * Именно после заливки: оборвётся она — старый индекс останется
     */
    protected function rebuildFullText(): void
    {
        $this->line(PHP_EOL . 'Rebuilding fulltext index');

        // Двумя запросами: замену индекса на такой же в одном ALTER MariaDB пропускает
        if (Schema::hasIndex('search', 'search_text_fulltext')) {
            Schema::table('search', static fn (Blueprint $table) => $table->dropFullText(['text']));
        }

        Schema::table('search', static fn (Blueprint $table) => $table->fullText(['text']));
    }

    /**
     * SyncModelRecords
     *
     * @param class-string<Model> $modelClass
     */
    protected function syncModelRecords(string $modelClass): void
    {
        $this->line(PHP_EOL . "Processing model: {$modelClass}");

        try {
            $searchableFields = (new $modelClass())->searchableFields();

            if (empty($searchableFields)) {
                $this->warn("Skipping {$modelClass} - no searchable fields defined");

                return;
            }

            $total = 0;
            $count = $modelClass::query()->count();

            $this->line("Found {$count} records to index");

            $progressBar = $this->output->createProgressBar($count);
            $progressBar->start();

            $modelClass::query()->chunkById(1000, function ($records) use ($progressBar, &$total) {
                $searchData = [];

                foreach ($records as $record) {
                    if (! $record->shouldBeSearchable()) {
                        $progressBar->advance();
                        continue;
                    }

                    $searchData[] = [
                        'text'        => $record->buildSearchText(),
                        'created_at'  => $record->created_at,
                        'relate_type' => $record->getMorphClass(),
                        'relate_id'   => $record->getKey(),
                    ];

                    $total++;
                    $progressBar->advance();
                }

                if ($searchData) {
                    DB::table('search')->insertOrIgnore($searchData);
                }
            });

            $progressBar->finish();
            $this->info(PHP_EOL . "Successfully indexed {$total} of {$count} records for {$modelClass}");
        } catch (\Exception $e) {
            $this->error("Error processing {$modelClass}: " . $e->getMessage());
        }
    }
}
