<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Accounting\MonthLockService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\SubscriberAdmin;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\WorkingYear;
use App\Filament\Support\Records;
use App\Models\MonthLock;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Month-wise bill locking (T-227): months of the working year with Lock and Unlock (see MonthLockService::canUnlock). */
class MonthLocks extends Page
{
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLockClosed;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'Month lock';

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'Month lock';

    protected static ?string $slug = 'month-lock';

    protected string $view = 'filament.app.pages.month-locks';

    public static function roleNeeds(): string
    {
        return 'company.use';
    }

    public function getSubheading(): ?string
    {
        $year = WorkingYear::get();

        return $year !== null ? 'Financial year '.$year->label : null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $year = WorkingYear::get();
        $service = app(MonthLockService::class);

        return [
            'months' => $year !== null ? $service->months(Records::company(), $year) : [],
            'canUnlock' => $service->canUnlock(),
            'hint' => $service->unlockHint(),
        ];
    }

    public function lockAction(): Action
    {
        return Action::make('lock')->label('Lock')->icon(Heroicon::OutlinedLockClosed)->color('gray')->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Lock '.MonthLock::labelOf($arguments['month']).'?')
            ->modalDescription(fn (): string => 'No bill or voucher dated in this month can be added, edited, cancelled or deleted. '
                .(app(MonthLockService::class)->canUnlock() ? 'You can unlock it later.' : 'Only an admin can unlock it.'))
            ->modalSubmitActionLabel('Lock')
            ->action(fn (array $arguments) => $this->change($arguments['month'], true));
    }

    public function unlockAction(): Action
    {
        return Action::make('unlock')->label('Unlock')->icon(Heroicon::OutlinedLockOpen)->color('gray')->size('sm')
            ->visible(fn (): bool => app(MonthLockService::class)->canUnlock())
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Unlock '.MonthLock::labelOf($arguments['month']).'?')
            ->modalDescription('Bills and vouchers of this month can be changed again.')
            ->modalSubmitActionLabel('Unlock')
            ->action(fn (array $arguments) => $this->change($arguments['month'], false));
    }

    private function change(string $month, bool $lock): void
    {
        $service = app(MonthLockService::class);
        $user = Records::as(auth()->user(), User::class);
        try {
            $lock
                ? $service->lock(Records::company(), $month, SubscriberAdmin::currentImpersonator() ?? $user)
                : $service->unlock(Records::company(), $month, $user);
            Notification::make()->success()->title(MonthLock::labelOf($month).($lock ? ' locked' : ' unlocked'))->send();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
    }
}
