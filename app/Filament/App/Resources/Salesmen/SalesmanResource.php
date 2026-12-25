<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Salesmen;

use App\Actions\Masters\SalesmanActions;
use App\Domain\Exceptions\DomainException;
use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Totals;
use App\Models\Salesman;
use App\Support\Tenancy\CurrentCompany;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/** Salesman master for the salesman-wise sales report (T-239). */
class SalesmanResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = Salesman::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?string $navigationLabel = 'Salesmen';

    protected static ?int $navigationSort = 8;

    protected static ?string $modelLabel = 'salesman';

    protected static ?string $pluralModelLabel = 'salesmen';

    protected static ?string $slug = 'salesmen';

    public static function roleArea(): string
    {
        return 'other_masters';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('company_id', app(CurrentCompany::class)->id())),
            TextInput::make('mobile')->tel()->maxLength(20),
            Toggle::make('is_active')->label('Active')->default(true)->helperText('Inactive salesmen are not offered on new bills.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->summarize(Totals::count('Salesmen')),
                TextColumn::make('mobile')->placeholder('—'),
                TextColumn::make('vouchers_count')->counts('vouchers')->label('Bills'),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->using(fn (Salesman $record, array $data) => app(SalesmanActions::class)->save($data, $record)),
                DeleteAction::make()->action(function (Salesman $record): void {
                    try {
                        app(SalesmanActions::class)->delete($record);
                        Notification::make()->success()->title('Salesman deleted')->send();
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                    }
                }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSalesmen::route('/')];
    }
}
