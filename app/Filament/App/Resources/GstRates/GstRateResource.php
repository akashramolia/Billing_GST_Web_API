<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\GstRates;

use App\Actions\Masters\GstRateActions;
use App\Domain\Exceptions\DomainException;
use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Totals;
use App\Models\GstRate;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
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
use UnitEnum;

/** GST tax masters: the rates offered on products and bills (T-246). */
class GstRateResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = GstRate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?string $navigationLabel = 'GST tax masters';

    protected static ?int $navigationSort = 7;

    protected static ?string $modelLabel = 'GST rate';

    protected static ?string $pluralModelLabel = 'GST tax masters';

    protected static ?string $slug = 'gst-rates';

    public static function roleArea(): string
    {
        return 'other_masters';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('rate')->label('GST %')->required()->numeric()->minValue(0)->maxValue(100)->step('0.01')->suffix('%')
                ->helperText('Half goes to CGST and half to SGST inside the state; IGST takes the whole rate.'),
            TextInput::make('name')->label('Description')->maxLength(100)->placeholder('For example: Luxury goods'),
            Toggle::make('is_active')->label('Active')->default(true)->helperText('Inactive rates are not offered on new products and bills.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $half = fn (GstRate $r): string => rtrim(rtrim((string) Money::of($r->rate)->dividedBy(2, 3), '0'), '.').'%';

        return $table->defaultSort('rate')->paginated(false)
            ->columns([
                TextColumn::make('rate')->label('GST %')->formatStateUsing(fn (string $state): string => GstRate::short($state).'%')->sortable(),
                TextColumn::make('cgst')->label('CGST')->state($half),
                TextColumn::make('sgst')->label('SGST')->state($half),
                TextColumn::make('igst')->label('IGST')->state(fn (GstRate $r): string => GstRate::short((string) $r->rate).'%'),
                TextColumn::make('name')->label('Description')->placeholder('—')->summarize(Totals::count('Rates')),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->mutateRecordDataUsing(fn (array $data): array => ['rate' => GstRate::short((string) $data['rate'])] + $data)
                    ->action(function (GstRate $record, array $data, EditAction $action): void {
                        self::attempt(fn () => app(GstRateActions::class)->save($data, $record), 'GST rate saved', $action);
                    }),
                DeleteAction::make()->action(function (GstRate $record): void {
                    self::attempt(fn () => app(GstRateActions::class)->delete($record), 'GST rate deleted');
                }),
            ]);
    }

    /** Runs a change and shows its result; on a refusal the form stays open. */
    public static function attempt(\Closure $change, string $done, ?Action $action = null): void
    {
        try {
            $change();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            $action?->halt();

            return;
        }
        Notification::make()->success()->title($done)->send();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageGstRates::route('/')];
    }
}
