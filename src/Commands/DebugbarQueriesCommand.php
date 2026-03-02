<?php

declare(strict_types=1);

namespace ProfileStudio\DebugbarInsights\Commands;

use Illuminate\Console\Command;
use ProfileStudio\DebugbarInsights\Commands\Concerns\ResolvesStorage;

class DebugbarQueriesCommand extends Command
{
    use ResolvesStorage;

    protected $signature = 'debugbar:queries
        {--last=1 : Show Nth most recent request}
        {--duplicates : Only show duplicate queries}
        {--slow=0 : Only show queries slower than N milliseconds}
        {--uri= : Filter to specific request URI (supports wildcards)}
        {--method= : Filter by HTTP method}';

    protected $description = 'Detailed query analysis for recent debugbar requests';

    public function handle(): int
    {
        $storage = $this->resolveStorage();

        if (! $storage) {
            $this->error('Debugbar storage directory not found. Is debugbar enabled with file storage?');

            return self::FAILURE;
        }

        $offset = max(0, (int) $this->option('last') - 1);
        $filters = $this->buildFilters();

        $requests = $storage->find($filters, 1, $offset);

        if (empty($requests) || $requests[0] === null) {
            $this->warn('No debugbar requests found.');

            return self::SUCCESS;
        }

        $data = $storage->get($requests[0]['id']);

        return $this->renderQueryAnalysis($data);
    }

    private function renderQueryAnalysis(array $data): int
    {
        $meta = $data['__meta'] ?? [];
        $queries = $data['queries'] ?? [];
        $statements = $queries['statements'] ?? [];

        $method = $meta['method'] ?? '?';
        $uri = $meta['uri'] ?? '?';
        $queryCount = $queries['nb_statements'] ?? 0;
        $totalDuration = $queries['accumulated_duration_str'] ?? '?';

        $this->newLine();
        $this->line("  <fg=cyan;options=bold>{$method} {$uri}</>  |  {$queryCount} queries  |  {$totalDuration} total");
        $this->newLine();

        $actualQueries = array_filter($statements, fn ($s) => ($s['type'] ?? '') === 'query');

        if (empty($actualQueries)) {
            $this->info('  No SQL queries recorded.');

            return self::SUCCESS;
        }

        $onlyDuplicates = $this->option('duplicates');
        $slowThreshold = (float) $this->option('slow');

        $grouped = $this->groupByNormalisedSql($actualQueries);
        $duplicates = array_filter($grouped, fn ($group) => count($group) > 1);

        if (! $onlyDuplicates || ! empty($duplicates)) {
            $this->renderDuplicates($duplicates);
        }

        if (! $onlyDuplicates) {
            $this->renderSlowest($actualQueries, $slowThreshold);
            $this->renderByConnection($actualQueries);
        }

        return self::SUCCESS;
    }

    private function renderDuplicates(array $duplicates): void
    {
        if (empty($duplicates)) {
            $this->line('  <fg=green>No duplicate queries</>');
            $this->newLine();

            return;
        }

        $this->line('  <fg=red;options=bold>Duplicates ('.count($duplicates).'):</>');

        foreach ($duplicates as $sql => $group) {
            $count = count($group);
            $sources = array_unique(array_map(fn ($s) => $s['filename'] ?? '?', $group));
            $sourceStr = implode(', ', array_slice($sources, 0, 3));
            $truncatedSql = mb_strlen($sql) > 80 ? mb_substr($sql, 0, 80).'...' : $sql;

            $this->line("  <fg=yellow>x {$count}</>  {$truncatedSql}");
            $this->line("        <fg=gray>{$sourceStr}</>");
        }

        $this->newLine();
    }

    private function renderSlowest(array $queries, float $thresholdMs): void
    {
        usort($queries, fn ($a, $b) => ($b['duration'] ?? 0) <=> ($a['duration'] ?? 0));

        if ($thresholdMs > 0) {
            $thresholdSec = $thresholdMs / 1000;
            $queries = array_filter($queries, fn ($s) => ($s['duration'] ?? 0) >= $thresholdSec);
        }

        $top = array_slice($queries, 0, 5);

        if (empty($top)) {
            if ($thresholdMs > 0) {
                $this->line("  <fg=green>No queries slower than {$thresholdMs}ms</>");
                $this->newLine();
            }

            return;
        }

        $label = $thresholdMs > 0 ? "Slow (>{$thresholdMs}ms)" : 'Slowest';
        $this->line("  <fg=white;options=bold>{$label}:</>");

        foreach ($top as $stmt) {
            $durationStr = $stmt['duration_str'] ?? '?';
            $sql = $stmt['sql'] ?? '?';
            $filename = $stmt['filename'] ?? '?';
            $truncatedSql = mb_strlen($sql) > 70 ? mb_substr($sql, 0, 70).'...' : $sql;

            $this->line("  <fg=yellow>{$durationStr}</>  {$truncatedSql}");
            $this->line("        <fg=gray>{$filename}</>");
        }

        $this->newLine();
    }

    private function renderByConnection(array $queries): void
    {
        $connections = [];

        foreach ($queries as $stmt) {
            $conn = $stmt['connection'] ?? 'unknown';
            if (! isset($connections[$conn])) {
                $connections[$conn] = ['count' => 0, 'duration' => 0];
            }
            $connections[$conn]['count']++;
            $connections[$conn]['duration'] += ($stmt['duration'] ?? 0);
        }

        if (count($connections) === 1) {
            $conn = array_key_first($connections);
            $stats = $connections[$conn];
            $durationMs = round($stats['duration'] * 1000, 2);
            $this->line("  <fg=white;options=bold>Connection:</>  {$conn}: {$stats['count']} queries ({$durationMs}ms)");
        } else {
            $this->line('  <fg=white;options=bold>By connection:</>');
            foreach ($connections as $conn => $stats) {
                $durationMs = round($stats['duration'] * 1000, 2);
                $this->line("    {$conn}: {$stats['count']} queries ({$durationMs}ms)");
            }
        }

        $this->newLine();
    }

    /**
     * @return array<string, array<int, array>>
     */
    private function groupByNormalisedSql(array $queries): array
    {
        $groups = [];

        foreach ($queries as $stmt) {
            $sql = $stmt['sql'] ?? '';
            $normalised = preg_replace('/\s+/', ' ', trim($sql));
            $groups[$normalised][] = $stmt;
        }

        return $groups;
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
