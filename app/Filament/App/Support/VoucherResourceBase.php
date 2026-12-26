<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Permissions;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\WhatsApp\Phone;
use App\Domain\WhatsApp\Reminders;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Models\SharedLink;
use App\Models\User;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/** Shared list/form/actions for every voucher type. Writes go through VoucherService only. */
abstract class VoucherResourceBase extends Resource
{
    use LimitedResource;

    protected static ?string $model = Voucher::class;

    protected static ?string $recordTitleAttribute = 'voucher_number';

    public static function roleArea(): string
    {
        return Permissions::voucherArea(static::type());
    }

    abstract public static function type(): VoucherType;

    /** Credit/debit notes have one menu item with stock ('item') and one without ('financial'); null for other vouchers. */
    public static function noteType(): ?string
    {
        return null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('voucher_type', static::type()->value)
            ->when(static::noteType() !== null, fn (Builder $q) => $q->where('note_type', static::noteType()))
            ->with(['party', 'cashBankLedger', 'tallyLink', 'billedIn']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(VoucherForm::components(static::type(), static::noteType() === 'financial'));
    }

    public static function table(Table $table): Table
    {
        $type = static::type();

        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->date('d-m-Y')->sortable(),
                TextColumn::make('voucher_number')->label('No.')->searchable()->sortable()->summarize(Totals::count('Vouchers')),
                TextColumn::make('party_display')->label(match (true) {
                    $type === VoucherType::StockJournal => 'Reason', ! $type->hasItems() => 'Account', $type->isSalesSide() => 'Customer', default => 'Supplier'
                })
                    ->state(fn (Voucher $r) => $type === VoucherType::StockJournal ? $r->reason : $r->party->name ?? $r->billing_name ?? $r->cashBankLedger->name ?? '—'),
                TextColumn::make('reference_no')->label('Ref.')->toggleable(isToggledHiddenByDefault: $type !== VoucherType::Purchase),
                TextColumn::make('taxable_total')->label('Taxable')->alignEnd()->visible($type->hasItems())
                    // Challans have a "Billed in" column instead, so the row fits at 1366 px.
                    ->toggleable(isToggledHiddenByDefault: $type->billedAs() !== null)->formatStateUsing(fn ($state) => Money::format($state))
                    ->summarize(Totals::money('Total (posted)')->query(fn ($query) => $query->where('status', 'posted'))),
                TextColumn::make('gst')->label('GST')->alignEnd()->visible($type->hasItems())
                    ->state(fn (Voucher $r) => Money::format(Money::sum([$r->cgst_total, $r->sgst_total, $r->igst_total])))
                    ->summarize(Totals::moneyOf(['cgst_total', 'sgst_total', 'igst_total'], 'Total (posted)')->query(fn ($query) => $query->where('status', 'posted'))),
                TextColumn::make('grand_total')->label('Amount')->alignEnd()->weight('bold')->formatStateUsing(fn ($state) => Money::format($state))
                    ->summarize(Totals::money('Total (posted)')->query(fn ($query) => $query->where('status', 'posted'))),
                TextColumn::make('billedIn.voucher_number')->label('Billed in')->placeholder('Not billed')->visible($type->billedAs() !== null)
                    ->url(fn (Voucher $r): ?string => $r->billedIn !== null ? VoucherLinks::edit($r->billedIn) : null),
                TextColumn::make('status')->badge()
                    ->icon(fn (Voucher $r): ?string => $r->isMonthLocked() ? 'heroicon-o-lock-closed' : null)
                    ->tooltip(fn (Voucher $r): ?string => $r->isMonthLocked() ? 'Month locked' : null)
                    ->formatStateUsing(fn ($state) => ucfirst($state->value))
                    ->color(fn ($state) => $state === VoucherStatus::Cancelled ? 'danger' : 'success'),
            ])
            ->filters([
                SelectFilter::make('financial_year_id')->label('Financial year')
                    ->options(fn (): array => WorkingYear::options())
                    ->default(fn (): ?int => WorkingYear::id()),
                SelectFilter::make('status')->options(['posted' => 'Posted', 'cancelled' => 'Cancelled']),
                TernaryFilter::make('billed_in_id')->label('Billed')->nullable()->visible($type->billedAs() !== null),
                Filter::make('period')->schema([
                    DateInput::make('from'),
                    DateInput::make('to'),
                ])->query(fn (Builder $q, array $data) => $q
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
                    ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d))),
            ])
            ->recordActions([
                EditAction::make()->label(fn (Voucher $r) => $r->isReadOnly() || ! static::may('edit') ? 'View' : 'Edit')->authorize(fn (): bool => static::may('view')),
                ActionGroup::make(static::recordMenu()),
            ])
            ->toolbarActions($type->billedAs() === null ? [] : [static::billSelected()]);
    }

    /**
     * PDF, share, history, duplicate and cancel actions, used in the table and on the edit page.
     *
     * @return array<int, Action>
     */
    public static function recordMenu(): array
    {
        return [
            Action::make('bill')->label(fn () => static::type()->billedAs() === VoucherType::Sales ? 'Make sales invoice' : 'Make purchase bill')->icon('heroicon-o-document-plus')
                ->visible(fn (Voucher $record) => static::mayBill() && ! $record->isCancelled() && $record->billed_in_id === null)
                ->url(fn (Voucher $record) => static::billUrl([$record->id])),
            Action::make('pdf')->label('Open PDF / print')->icon('heroicon-o-printer')
                ->url(fn (Voucher $record) => self::pdfUrl($record))->openUrlInNewTab(),
            Action::make('pdfDesign')->label('PDF in another design')->icon('heroicon-o-swatch')->visible(static::type()->hasItems())
                ->schema([Select::make('format')->options(InvoiceDesigns::options())->required(),
                    Select::make('copy')->options(['original' => 'Original', 'duplicate' => 'Duplicate', 'triplicate' => 'Triplicate'])->default('original')])
                ->action(fn (Voucher $record, array $data, $livewire) => $livewire->js('window.open('.json_encode(self::pdfUrl($record, $data)).', "_blank")')),
            Action::make('share')->label('Share on WhatsApp')->icon('heroicon-o-share')
                ->visible(fn (Voucher $record) => ! $record->isCancelled() && static::type() !== VoucherType::StockJournal && ! static::type()->hasLedgerLines())
                ->action(function (Voucher $record, $livewire): void {
                    $link = SharedLink::query()->create([
                        'voucher_id' => $record->id, 'token' => Str::random(48),
                        'expires_at' => now()->addDays((int) config('billing.share_link_days')),
                    ]);
                    $company = Records::company();
                    $url = route('share.show', ['token' => $link->token]);
                    $text = strtr((string) $company->setting('whatsapp_message'), [
                        '{party}' => (string) ($record->billing_name ?? $record->party->name ?? 'Customer'), '{type}' => $record->voucher_type->label(),
                        '{number}' => $record->voucher_number, '{date}' => $record->date->format('d-m-Y'),
                        '{total}' => Money::format($record->grand_total), '{link}' => $url,
                    ]);
                    $mobile = preg_replace('/\D/', '', (string) ($record->billing_mobile ?? $record->party->mobile ?? ''));
                    $mobile = strlen((string) $mobile) === 10 ? '91'.$mobile : $mobile;
                    $livewire->js('window.open('.json_encode('https://wa.me/'.$mobile.'?text='.rawurlencode($text)).', "_blank")');
                }),
            static::whatsAppReminder(),
            HistoryAction::make(),
            Action::make('duplicate')->label('Duplicate')->icon('heroicon-o-document-duplicate')
                ->visible(fn (): bool => static::may('create'))
                ->url(fn (Voucher $record) => static::getUrl('create', ['from' => $record->id])),
            Action::make('delete')->label('Delete voucher')->icon('heroicon-o-trash')->color('danger')
                ->visible(fn (Voucher $record) => static::may('delete') && $record->billed_in_id === null && ! $record->isMonthLocked() && ! $record->isManagedInTally())
                ->requiresConfirmation()->modalHeading(fn (Voucher $record) => 'Delete '.$record->voucher_number.'?')
                ->modalDescription('The voucher and its accounting and stock entries are removed from books and reports. Its number is not reused. A copy stays in the audit log. This cannot be undone.')
                ->action(function (Voucher $record, $livewire): void {
                    try {
                        app(VoucherService::class)->delete($record, auth()->user());
                        Notification::make()->success()->title('Voucher '.$record->voucher_number.' deleted')->send();
                        if ($livewire instanceof EditRecord) {
                            $livewire->redirect(static::getUrl('index'));
                        }
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                    }
                }),
            Action::make('cancel')->label('Cancel voucher')->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (Voucher $record) => static::may('delete') && ! $record->isReadOnly())
                ->requiresConfirmation()->modalDescription('The voucher keeps its number but its accounting and stock effect is removed. This cannot be undone.')
                ->schema([TextInput::make('reason')->required()->maxLength(255)])
                ->action(function (Voucher $record, array $data): void {
                    try {
                        app(VoucherService::class)->cancel($record, $data['reason'], auth()->user());
                        Notification::make()->success()->title('Voucher cancelled')->send();
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }

    /** Sales bills: payment reminder on WhatsApp now, with the bill PDF and a "Pay now" button (module 33). */
    protected static function whatsAppReminder(): Action
    {
        return Action::make('whatsappReminder')->label('Send WhatsApp reminder')->icon('heroicon-o-bell-alert')
            ->visible(fn (Voucher $record): bool => static::type() === VoucherType::Sales && ! $record->isCancelled())
            ->requiresConfirmation()->modalIcon('heroicon-o-bell-alert')
            ->modalHeading(fn (Voucher $record): string => 'Send a payment reminder for '.$record->voucher_number.'?')
            ->modalDescription(function (Voucher $record): string {
                $reminders = app(Reminders::class);
                $refusal = $reminders->refusal(Records::company(), $record);
                if ($refusal !== null) {
                    return $refusal;
                }
                $party = $record->party;
                $mobile = (string) Phone::local((string) Phone::wa($party?->mobile));

                return ($record->billing_name ?: $party?->name).' gets a WhatsApp message on '.$mobile.' with the bill PDF and ₹ '
                    .Money::format($reminders->pending($record)).' due, and a button to pay by UPI.';
            })
            ->modalSubmitActionLabel('Send reminder')
            ->action(function (Voucher $record): void {
                try {
                    $row = app(Reminders::class)->send(Records::company(), $record, Records::as(auth()->user(), User::class));
                } catch (DomainException $e) {
                    Notification::make()->danger()->title('Reminder not sent')->body($e->getMessage())->persistent()->send();

                    return;
                }
                $row->status === 'sent'
                    ? Notification::make()->success()->title('Reminder sent')->body('Its delivery shows under Other → WhatsApp.')->send()
                    : Notification::make()->danger()->title('Reminder not sent')->body((string) $row->error)->persistent()->send();
            });
    }

    /** Challans and proformas: may this role make the bill from them? */
    protected static function mayBill(): bool
    {
        $bill = static::type()->billedAs();

        return $bill !== null && VoucherLinks::resource($bill)::may('create');
    }

    /** One bill for several challans of the same party. */
    protected static function billSelected(): BulkAction
    {
        return BulkAction::make('billSelected')->label('Make one bill')->icon('heroicon-o-document-plus')->visible(fn (): bool => static::mayBill())
            ->action(function (Collection $records, $livewire): void {
                try {
                    app(VoucherService::class)->billPayload(array_values($records->whereInstanceOf(Voucher::class)->sortBy('date')->all()));
                    $livewire->redirect(static::billUrl($records->modelKeys()));
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                }
            });
    }

    /** @param array<int, int> $ids */
    protected static function billUrl(array $ids): string
    {
        return VoucherLinks::resource(static::type()->billedAs() ?? VoucherType::Sales)::getUrl('create', ['bill' => implode(',', $ids)]);
    }

    /** @param array<string, string> $query */
    public static function pdfUrl(Voucher $record, array $query = []): string
    {
        return route('filament.app.voucher.pdf', array_merge(['tenant' => Filament::getTenant(), 'voucher' => $record->id], $query));
    }
}
