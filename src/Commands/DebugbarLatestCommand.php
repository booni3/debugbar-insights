<?php

declare(strict_types=1);

namespace ProfileStudio\DebugbarInsights\Commands;

use Illuminate\Console\Command;
use ProfileStudio\DebugbarInsights\Commands\Concerns\ResolvesStorage;

class DebugbarLatestCommand extends Command
{
    use ResolvesStorage;

    protected $signature = 'debugbar:latest
        {--last=1 : Number of recent requests to show}
        {--method= : Filter by HTTP method (GET, POST, etc.)}
        {--uri= : Filter by URI pattern (supports wildcards)}';

    protected $description = 'Show a performance summary of recent debugbar requests';

    public function handle(): int
    {
        $storage = $this->resolveStorage();

        if (! $storage) {
            $this->error('Debugbar storage directory not found. Is debugbar enabled with file storage?');

            return self::FAILURE;
        }

        $max = max(1, (int) $this->option('last'));
        $filters = $this->buildFilters();

        $requests = $storage->find($filters, $max);

        if (empty($requests)) {
            $this->warn('No debugbar requests found.');

            return self::SUCCESS;
        }

        foreach ($requests as $meta) {
            if ($meta === null) {
                continue;
            }

            $data = $storage->get($meta['id']);
            $this->renderRequestSummary($data);
        }

        return self::SUCCESS;
    }

    private function renderRequestSummary(array $data): void
    {
        $meta = $data['__meta'] ?? [];
        $method = $meta['method'] ?? '?';
        $uri = $meta['uri'] ?? '?';
        $datetime = $meta['datetime'] ?? '?';

        $time = $data['time'] ?? [];
        $duration = $time['duration_str'] ?? '?';

        $queries = $data['queries'] ?? [];
        $queryCount = $queries['nb_statements'] ?? 0;
        $queryDuration = $queries['accumulated_duration_str'] ?? '?';
        $duplicateCount = $this->countDuplicateQueries($queries);

        $models = $data['models'] ?? [];
        $modelCount = $models['count'] ?? 0;
        $modelTypes = is_array($models['data'] ?? null) ? count($models['data']) : 0;

        $memory = $data['memory'] ?? [];
        $memoryPeak = $memory['peak_usage_str'] ?? '?';

        $views = $data['views'] ?? [];
        $viewCount = $views['nb_templates'] ?? $views['count'] ?? 0;

        $cacheStats = $this->parseCacheStats($data['cache'] ?? []);

        $header = "{$method} {$uri}  |  {$datetime}  |  {$duration}";

        $duplicateLabel = $duplicateCount > 0 ? "  ({$duplicateCount} duplicates)" : '';

        $rows = [];
        $rows[] = ['Queries', "{$queryCount}{$duplicateLabel}", $queryDuration];
        $rows[] = ['Models', (string) $modelCount, "{$modelTypes} types"];
        $rows[] = ['Memory', $memoryPeak, 'peak'];
        $rows[] = ['Views', (string) $viewCount, ''];

        if ($cacheStats) {
            $rows[] = ['Cache', $cacheStats, ''];
        }

        $this->newLine();
        $this->line("  <fg=cyan;options=bold>{$header}</>");
        $this->line('  '.str_repeat('-', mb_strlen(strip_tags($header))));

        foreach ($rows as [$label, $value, $extra]) {
            $extraStr = $extra ? "  <fg=gray>{$extra}</>" : '';
            $this->line(sprintf('  <fg=white>%-10s</> <fg=yellow>%s</>%s', $label, $value, $extraStr));
        }

        $this->newLine();
    }

    private function countDuplicateQueries(array $queries): int
    {
        $statements = $queries['statements'] ?? [];
        $seen = [];

        foreach ($statements as $stmt) {
            if (($stmt['type'] ?? '') !== 'query') {
                continue;
            }

            $sql = preg_replace('/\s+/', ' ', trim($stmt['sql'] ?? ''));
            $seen[$sql] = ($seen[$sql] ?? 0) + 1;
        }

        $duplicates = 0;
        foreach ($seen as $count) {
            if ($count > 1) {
                $duplicates++;
            }
        }

        return $duplicates;
    }

    private function parseCacheStats(array $cache): string
    {
        $measures = $cache['measures'] ?? [];

        if (empty($measures)) {
            return '';
        }

        $hits = 0;
        $misses = 0;
        $writes = 0;

        foreach ($measures as $measure) {
            $label = $measure['label'] ?? '';
            if (str_starts_with($label, 'hit')) {
                $hits++;
            } elseif (str_starts_with($label, 'missed')) {
                $misses++;
            } elseif (str_starts_with($label, 'set') || str_starts_with($label, 'write') || str_starts_with($label, 'put')) {
                $writes++;
            }
        }

        $parts = [];
        if ($hits > 0) {
            $parts[] = "{$hits} hits";
        }
        if ($misses > 0) {
            $parts[] = "{$misses} misses";
        }
        if ($writes > 0) {
            $parts[] = "{$writes} writes";
        }

        return implode(', ', $parts) ?: "{$cache['nb_measures']} ops";
    }

    private function buildFilters(): array
    {
        $filters = [];

        if ($method = $this->option('method')) {
            $filters['method'] = strtoupper($method);
        }

        if ($uri = $this->option('uri')) {
            $filters['uri'] = $uri;
        }

        return $filters;
    }
}
