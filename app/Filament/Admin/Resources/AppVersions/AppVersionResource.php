<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\AppVersions;

use App\Filament\Support\Totals;
use App\Models\AppVersion;
use App\Models\User;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rules\Unique;

/** App versions + force update (T-123). */
class AppVersionResource extends Resource
{
    protected static ?string $model = AppVersion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static ?string $navigationLabel = 'App versions';

    protected static ?string $slug = 'app-versions';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('platform')->options(AppVersion::PLATFORMS)->required()->default('android'),
            TextInput::make('version')->required()->maxLength(20)->placeholder('1.2.0')
                ->regex('/^\d+(\.\d+){0,3}$/')
                ->helperText('Version name as shown in the app, without the +build number.')
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, callable $get) => $rule->where('platform', $get('platform'))),
            Toggle::make('update_required')->label('Update required')
                ->helperText('Users on this version see only the "Update app" page until they update.')->columnSpanFull(),
            TextInput::make('store_url')->label('Store link')->url()->maxLength(500)->columnSpanFull()
                ->placeholder(fn (callable $get) => config('billing.app.store_urls.'.($get('platform') ?? 'android')) ?? 'App Store link')
                ->helperText('Leave empty to use the default store link.'),
            Textarea::make('message')->maxLength(500)->columnSpanFull()->placeholder(AppVersion::DEFAULT_MESSAGE),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('platform')->formatStateUsing(fn (string $state) => AppVersion::PLATFORMS[$state] ?? $state)->badge(),
                TextColumn::make('version')->searchable()->weight('bold')->summarize(Totals::count('Versions')),
                ToggleColumn::make('update_required')->label('Update required'),
                TextColumn::make('message')->limit(50)->placeholder('Default message')->toggleable(),
                TextColumn::make('created_at')->label('Added')->date('d-m-Y')->sortable(),
            ])
            ->filters([SelectFilter::make('platform')->options(AppVersion::PLATFORMS)])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([
                BulkAction::make('requireUpdate')->label('Mark update required')->icon('heroicon-o-arrow-path')->color('warning')
                    ->requiresConfirmation()
                    ->action(fn (Collection $records) => AppVersion::query()->whereKey($records->modelKeys())->update(['update_required' => true])),
                BulkAction::make('allow')->label('Allow (no update needed)')->icon('heroicon-o-check')
                    ->action(fn (Collection $records) => AppVersion::query()->whereKey($records->modelKeys())->update(['update_required' => false])),
            ]);
    }

    /** Platform (super) admin only; group admins don't see it (T-04A). */
    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u instanceof User && $u->isSuperAdmin();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageAppVersions::route('/')];
    }
}
