<?php

namespace App\Filament\Widgets\Diagnostics;

use App\Filament\Widgets\SchemaWidget;
use App\Support\HealthEntries;
use Filament\Schemas\Components\Section;

/**
 * Database, disk and queue, in the same words as the Dashboard (PR 94).
 */
class HealthCard extends SchemaWidget
{
    protected static bool $isDiscovered = false;

    protected function heading(): string
    {
        return __('Health');
    }

    protected function section(Section $section): Section
    {
        return $section->columns(['default' => 1, 'md' => 3]);
    }

    protected function entries(): array
    {
        return HealthEntries::make();
    }
}
