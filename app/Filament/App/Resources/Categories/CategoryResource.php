<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Categories;

use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Totals;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\Tenancy\CurrentCompany;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class CategoryResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = ProductCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?string $navigationLabel = 'Product categories';

    protected static ?int $navigationSort = 6;

    protected static ?string $modelLabel = 'product category';

    protected static ?string $slug = 'categories';

    public static function roleArea(): string
    {
        return 'products';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('company_id', app(CurrentCompany::class)->id())),
            Select::make('parent_id')->label('Parent category')->options(fn () => ProductCategory::query()->orderBy('name')->pluck('name', 'id'))->searchable(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('parent.name')->label('Parent')->summarize(Totals::count('Categories')),
                TextColumn::make('products_count')->counts('products')->label('Products'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->using(function (ProductCategory $record): void {
                    DB::transaction(function () use ($record): void {
                        Product::query()->where('category_id', $record->id)->update(['category_id' => null]);
                        $record->delete();
                    });
                }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCategories::route('/')];
    }
}
