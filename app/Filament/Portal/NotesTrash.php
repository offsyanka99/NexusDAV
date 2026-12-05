<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Portal\ItemTrashPage;

/**
 * The Notes app's trash: deleted notes (PR 87).
 */
class NotesTrash extends ItemTrashPage
{
    protected static ?string $slug = 'notes/trash';

    protected function kind(): string
    {
        return ItemIndex::NOTE;
    }

    protected function backPage(): string
    {
        return Notes::class;
    }

    protected function backLabel(): string
    {
        return __('Back to Notes');
    }

    protected function emptyDescription(): string
    {
        return __('Deleted notes wait here until they are removed for good.');
    }
}
