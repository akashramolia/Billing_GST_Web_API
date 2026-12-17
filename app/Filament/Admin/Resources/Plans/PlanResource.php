<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Plans;

use App\Filament\Support\Totals;
use App\Models\Plan;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Plans (module 02). Only Free exists today (D4: no limits); the structure is ready for paid plans. */
class PlanResource extends Resource
{
    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->required()->maxLength(30)->unique(ignoreRecord: true)->disabledOn('edit'),
            TextInput::make('name')->required()->maxLength(60),
            TextInput::make('price')->numeric()->minValue(0)->prefix('₹')->default('0'),
            Select::make('interval')->options(['month' => 'Monthly', 'year' => 'Yearly', 'none' => 'Free'])->default('none'),
            TextInput::make('sort')->numeric()->default(0),
            Toggle::make('is_active')->default(true),
            KeyValue::make('limits')->helperText('Empty value = unlimited, e.g. companies, users, vouchers_per_month.')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')
            ->columns([
                TextColumn::make('code'), TextColumn::make('name')->summarize(Totals::count('Plans')), TextColumn::make('price')->money('INR'),
                TextColumn::make('accounts_count')->counts('accounts')->label('Subscribers'),
                IconColumn::make('is_active')->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    /** Platform (super) admin only; group admins don't see it (T-04A). */
    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u instanceof User && $u->isSuperAdmin();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePlans::route('/')];
    }
}
