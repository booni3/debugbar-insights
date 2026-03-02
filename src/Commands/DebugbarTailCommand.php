<?php

declare(strict_types=1);

namespace ProfileStudio\DebugbarInsights\Commands;

use DebugBar\Storage\StorageInterface;
use Illuminate\Console\Command;
use ProfileStudio\DebugbarInsights\Commands\Concerns\ResolvesStorage;

class DebugbarTailCommand extends Command
{
    use ResolvesStorage;

    protected $signature = 'debugbar:tail
        {--interval=2 : Poll interval in seconds}
        {--method= : Filter by HTTP method}
        {--uri= : Filter by URI pattern (supports wildcards)}';

    protected $description = 'Live-watch incoming debugbar requests';

    public function handle(): int
    {
        $storage = $this->resolveStorage();

        if (! $storage) {
            $this->error('Debugbar storage directory not found. Is debugbar enabled with file storage?');

            return self::FAILURE;
        }

        $interval = max(1, (int) $this->option('interval'));
        $methodFilter = $this->option('method') ? strtoupper($this->option('method')) : null;
        $uriFilter = $this->option('uri');

        $lastUtime = $this->getLatestUtime($storage);

        $this->newLine();
        $this->line('  <fg=cyan;options=bold>Watching debugbar storage...</> (Ctrl+C to stop)');
        $this->newLine();
        $this->line(sprintf(
            '  <fg=gray>%-10s %-6s %-40s %6s %6s %6s %8s</>',
            'Time', 'Method', 'URI', 'Qry', 'Mdl', 'Mem', 'Duration'
        ));
        $this->line('  '.str_repeat('-', 84));

        while (true) {
            $filters = [];
            if ($lastUtime > 0) {
                $filters['utime'] = $lastUtime;
            }

            $requests = $storage->find($filters, 50);

            foreach (array_reverse($requests) as $meta) {
                if ($meta === null) {
                    continue;
                }

                $method = $meta['method'] ?? '?';
                $uri = $meta['uri'] ?? '?';

                if ($methodFilter && strtoupper($method) !== $methodFilter) {
                    $utime = (float) ($meta['utime'] ?? 0);
                    if ($utime > $lastUtime) {
                        $lastUtime = $utime;
                    }

                    continue;
                }

                if ($uriFilter && ! fnmatch($uriFilter, $uri)) {
                    $utime = (float) ($meta['utime'] ?? 0);
                    if ($utime > $lastUtime) {
                        $lastUtime = $utime;
                    }

                    continue;
                }

                $data = $storage->get($meta['id']);
                $this->renderRequestLine($data);

                $utime = (float) ($meta['utime'] ?? 0);
                if ($utime > $lastUtime) {
                    $lastUtime = $utime;
                }
            }

            sleep($interval);
        }

        return self::SUCCESS; // @phpstan-ignore deadCode.unreachable
    }

    private function renderRequestLine(array $data): void
    {
        $meta = $data['__meta'] ?? [];
        $time = date('H:i:s', (int) ($meta['utime'] ?? time()));
        $method = $meta['method'] ?? '?';
        $uri = $meta['uri'] ?? '?';

        if (mb_strlen($uri) > 40) {
            $uri = mb_substr($uri, 0, 37).'...';
        }

        $queries = $data['queries'] ?? [];
        $queryCount = $queries['nb_statements'] ?? 0;

        $models = $data['models'] ?? [];
        $modelCount = $models['count'] ?? 0;

        $memory = $data['memory'] ?? [];
        $memoryStr = $memory['peak_usage_str'] ?? '?';

        $timeData = $data['time'] ?? [];
        $duration = $timeData['duration_str'] ?? '?';

        $methodColor = match (strtoupper($method)) {
            'GET' => 'green',
            'POST' => 'yellow',
            'PUT', 'PATCH' => 'blue',
            'DELETE' => 'red',
            default => 'white',
        };

        $this->line(sprintf(
            '  %-10s <fg=%s>%-6s</> %-40s <fg=yellow>%4sq</> %4sm %6s %8s',
            $time,
            $methodColor,
            $method,
            $uri,
            $queryCount,
            $modelCount,
            $memoryStr,
            $duration
        ));
    }

    private function getLatestUtime(StorageInterface $storage): float
    {
        $recent = $storage->find([], 1);

        if (empty($recent) || $recent[0] === null) {
            return 0;
        }

        return (float) ($recent[0]['utime'] ?? 0);
    }
}
