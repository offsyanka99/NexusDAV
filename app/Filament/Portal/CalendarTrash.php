<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Portal\ItemTrashPage;

/**
 * The Calendar app's trash: deleted events (PR 87).
 */
class CalendarTrash extends ItemTrashPage
{
    protected static ?string $slug = 'calendar/trash';

    protected function kind(): string
    {
        return ItemIndex::EVENT;
    }

    protected function backPage(): string
    {
        return Calendar::class;
    }

    protected function backLabel(): string
    {
        return __('Back to Calendar');
    }

    protected function emptyDescription(): string
    {
        return __('Deleted events wait here until they are removed for good.');
    }
}
