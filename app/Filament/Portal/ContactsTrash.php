<?php

namespace App\Filament\Portal;

use App\Models\ItemIndex;
use App\Portal\ItemTrashPage;

/**
 * The Contacts app's trash: deleted contacts (PR 87).
 */
class ContactsTrash extends ItemTrashPage
{
    protected static ?string $slug = 'contacts/trash';

    protected function kind(): string
    {
        return ItemIndex::CONTACT;
    }

    protected function backPage(): string
    {
        return Contacts::class;
    }

    protected function backLabel(): string
    {
        return __('Back to Contacts');
    }

    protected function emptyDescription(): string
    {
        return __('Deleted contacts wait here until they are removed for good.');
    }
}
