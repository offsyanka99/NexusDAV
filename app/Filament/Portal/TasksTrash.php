<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Portal\ItemTrashPage;

/**
 * The Tasks app's trash: deleted tasks (PR 87).
 */
class TasksTrash extends ItemTrashPage
{
    protected static ?string $slug = 'tasks/trash';

    protected function kind(): string
    {
        return ItemIndex::TASK;
    }

    protected function backPage(): string
    {
        return Tasks::class;
    }

    protected function backLabel(): string
    {
        return __('Back to Tasks');
    }

    protected function emptyDescription(): string
    {
        return __('Deleted tasks wait here until they are removed for good.');
    }
}
