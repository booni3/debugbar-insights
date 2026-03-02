<?php

declare(strict_types=1);

namespace ProfileStudio\DebugbarInsights\Commands\Concerns;

use DebugBar\Storage\FileStorage;
use DebugBar\Storage\StorageInterface;

trait ResolvesStorage
{
    private function resolveStorage(): ?StorageInterface
    {
        $path = config('debugbar.storage.path', storage_path('debugbar'));

        if (! is_dir($path)) {
            return null;
        }

        return new FileStorage($path);
    }
}
