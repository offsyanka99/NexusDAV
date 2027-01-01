<?php

namespace App\Filament\Portal;

use App\Filament\Resources\Users\AppPasswordParts;
use App\Models\AppPassword;
use App\Portal\PortalPage;
use App\Services\AppPasswordService;
use App\Services\Portal\CurrentPassword;
use App\Services\Portal\PortalLog;
use App\Support\PanelErrorTranslator;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;

/**
 * The signed-in user's agent tokens: what an AI assistant (an MCP client)
 * signs in to /mcp with. Only while the AI agents setting is on. Like the
 * App passwords page: this user's rows only, the current password to create
 * one, and the token shown once in a dialog.
 */
class AgentAccess extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'ai-agents';

    public static function canAccess(): bool
    {
        return (bool) config('nexusdav.features.ai_agents');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function endpoint(): string
    {
        return rtrim((string) config('app.url'), '/').'/mcp';
    }

    public function getTitle(): string
    {
        return __('AI agents');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => AppPassword::query()->where('user_id', $this->user()->getKey())->where('kind', AppPassword::KIND_AGENT))
            ->description(__('An AI assistant that supports MCP (Model Context Protocol) can read and, if you allow it, change your calendars, tasks, notes, contacts and files. Give it the address :url and an agent token. The token works only there, not for calendar or contacts apps.', ['url' => self::endpoint()]))
            ->columns([
                TextColumn::make('name')->label(__('Name')),
                AppPasswordParts::scopesColumn(),
                AppPasswordParts::accessColumn(),
                TextColumn::make('created_at')
                    ->label(__('Created'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('last_used_at')
                    ->label(__('Last used'))
                    ->dateTime()
                    ->placeholder(__('Never')),
                TextColumn::make('expires_at')
                    ->label(__('Expires'))
                    ->dateTime()
                    ->placeholder(__('Never')),
                TextColumn::make('revoked_at')
                    ->label(__('Revoked'))
                    ->dateTime()
                    ->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('No agent tokens'))
            ->headerActions([
                Action::make('generate')
                    ->label(__('Create agent token'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema(function (): array {
                        $fields = AppPasswordParts::fields();
                        $fields[0]->helperText(__('A label for the assistant, such as "Claude Desktop".'));
                        $fields[2]->helperText(__('What the assistant can open. It cannot be changed later.'));

                        return [
                            TextInput::make('current_password')
                                ->label(__('Current password'))
                                ->password()
                                ->revealable()
                                ->required()
                                ->autocomplete('current-password')
                                ->dehydrated(false)
                                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (! app(CurrentPassword::class)->matches($this->user(), is_string($value) ? $value : '')) {
                                        $fail(__('The current password is not correct.'));
                                    }
                                }),
                            ...$fields,
                        ];
                    })
                    ->fillForm(['access' => 'read', 'scopes' => AppPassword::SCOPES])
                    ->action(function (array $data): void {
                        $user = $this->user();

                        try {
                            $issued = AppPasswordParts::issue($user, $data, AppPassword::KIND_AGENT);
                        } catch (InvalidArgumentException $exception) {
                            $this->notifyError(__('Could not create the agent token'), PanelErrorTranslator::translate($exception->getMessage()));

                            throw new Halt;
                        }

                        PortalLog::info('Portal agent token created', ['username' => $user->username, 'public_id' => $issued['app_password']->public_id]);

                        // The secret is in the page state only while that dialog is open.
                        $this->replaceMountedAction('showAgentToken', ['token' => $issued['token']]);
                    }),
            ])
            ->recordActions([
                AppPasswordParts::revokeAction()
                    ->action(function (AppPassword $record): void {
                        $user = $this->user();

                        abort_unless((int) $record->user_id === (int) $user->getKey() && $record->isAgent(), 404);

                        app(AppPasswordService::class)->revoke($record);

                        PortalLog::info('Portal agent token revoked', ['username' => $user->username, 'public_id' => $record->public_id]);

                        AppPasswordParts::revoked();
                    }),
            ]);
    }

    /**
     * The new token, once, with the address and a configuration for an MCP
     * client. Closing the dialog drops it from the page.
     */
    public function showAgentTokenAction(): Action
    {
        return Action::make('showAgentToken')
            ->modalHeading(__('Agent token created'))
            ->modalDescription(__('Copy this token now. It is shown once and is not stored.'))
            ->schema(function (array $arguments): array {
                $token = is_string($arguments['token'] ?? null) ? $arguments['token'] : '';

                return [
                    AppPasswordParts::tokenEntry($token)->label(__('Agent token')),
                    TextEntry::make('endpoint')
                        ->label(__('Address (MCP, Streamable HTTP)'))
                        ->state(self::endpoint())
                        ->copyable()
                        ->fontFamily(FontFamily::Mono),
                    TextEntry::make('configuration')
                        ->label(__('Configuration for an MCP client'))
                        ->helperText(__('The token is sent as a Bearer token in the Authorization header.'))
                        ->state(self::configuration($token))
                        ->copyable()
                        ->wrap()
                        ->fontFamily(FontFamily::Mono),
                ];
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Done'))
            ->closeModalByClickingAway(false);
    }

    public static function configuration(string $token): string
    {
        return (string) json_encode([
            'mcpServers' => [
                'nexusdav' => [
                    'type' => 'http',
                    'url' => self::endpoint(),
                    'headers' => ['Authorization' => 'Bearer '.$token],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
