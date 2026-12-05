<?php

namespace App\Filament\Pages;

use App\Filament\Auth\TwoFactorAuthentication;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

/**
 * The signed-in admin's own two-factor sign-in (PR 107), from the user menu:
 * the admin panel has no profile page. The same account and the same
 * setting as on the portal Account page.
 */
class TwoFactor extends Page
{
    protected static ?string $slug = 'two-factor';

    protected static bool $shouldRegisterNavigation = false;

    public function getTitle(): string
    {
        return __('Two-factor sign-in');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            TwoFactorAuthentication::section(),
        ]);
    }
}
