<?php

namespace App\Filament\Pages;

use App\Filament\Auth\ManagesPasskeys;
use App\Filament\Auth\TwoFactorAuthentication;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

/**
 * The signed-in admin's own two-factor sign-in (PR 107) and passkeys, from
 * the user menu: the admin panel has no profile page. The same account and
 * the same settings as on the portal Account page.
 */
class TwoFactor extends Page
{
    use ManagesPasskeys;

    protected static ?string $slug = 'two-factor';

    protected static bool $shouldRegisterNavigation = false;

    public function getTitle(): string
    {
        return __('Sign-in security');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            TwoFactorAuthentication::section(),
            $this->passkeysSection(),
        ]);
    }
}
